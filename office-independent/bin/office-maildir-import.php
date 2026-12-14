<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (getenv('OFFICE_BASE_PATH') !== '/office-test' || getenv('OFFICE_TEST_MAIL_DELIVERY_ENABLED') !== 'enabled') exit(2);
require_once __DIR__.'/../src/Mail/OfficeNativeMailboxRepository.php';
require_once __DIR__.'/../src/Mail/OfficeFunctionalMailIngest.php';
require_once __DIR__.'/../src/Mail/OfficeMaildirNormalizer.php';
require_once __DIR__.'/../src/Documents/OfficePrivateFileStorage.php';
try {
  $db = new PDO(getenv('OFFICE_INTAKE_PDO_DSN') ?: '', getenv('OFFICE_INTAKE_DB_USER') ?: '', getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
  if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_test') exit(2);
} catch (PDOException) {
  fwrite(STDERR,"MAIL_IMPORT_PREFLIGHT=DATABASE_UNAVAILABLE\n");exit(2);
}
// Optional, explicitly installed collector runtime. Do not silently drop other
// active functional mailboxes; the old runtime stays compatible until migrated.
$collector=getenv('OFFICE_MAIL_IMPORT_COLLECTOR');
$sharedStorage=getenv('OFFICE_MAIL_IMPORT_SHARED_STORAGE')==='enabled';

// Only the non-root collector in the explicit split-identity layout may use
// this callback. No credential forwarding and no shell interpolation.
function verifySharedMailOriginal(?string $key):void {
  if (!function_exists('proc_open')||($key!==null&&!preg_match('#^originals/([a-f0-9]{2})/[a-f0-9]{64}$#D',$key)))
    throw new RuntimeException('mail_attachment_storage_acl_blocked');
  $command=['/usr/bin/python3',__DIR__.'/../deployment/vps/office-test-mail-import-runtime.py',
    $key===null?'--shared-storage-check':'--shared-storage-original'];
  if($key!==null)$command[]=$key;
  $process=proc_open($command,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],
    $pipes,'/',['PATH'=>'/usr/bin:/bin','LANG'=>'C.UTF-8','OFFICE_BASE_PATH'=>'/office-test','OFFICE_MAIL_IMPORT_SHARED_STORAGE'=>'enabled']);
  if(!is_resource($process))throw new RuntimeException('mail_attachment_storage_acl_blocked');
  $result=stream_get_contents($pipes[1],256);
  fclose($pipes[1]);
  if(proc_close($process)!==0||trim((string)$result)!=='MAIL_SHARED_STORAGE=PASS')
    throw new RuntimeException('mail_attachment_storage_acl_blocked');
}
if($sharedStorage&&$collector===false){
  fwrite(STDERR,"MAIL_IMPORT_PREFLIGHT=BLOCKED\n");exit(2);
}
try {
  $boxes=$db->query("SELECT id,address FROM office_mail_mailboxes WHERE active=1 AND mailbox_type='functional' AND gateway_ref IS NOT NULL AND address LIKE '%@testmail.brebobv.nl'")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException) {
  fwrite(STDERR,"MAIL_IMPORT_PREFLIGHT=MAILBOX_SCHEMA_UNAVAILABLE\n");exit(2);
}
if ($collector!==false) {
  $identity=function_exists('posix_getpwnam')?posix_getpwnam('brebo-deploy'):false;
  $storageRoot=getenv('OFFICE_MAIL_ATTACHMENT_STORAGE_ROOT');
  if ($collector!=='beheer@testmail.brebobv.nl'||count($boxes)!==1||$boxes[0]['address']!==$collector
      ||!is_array($identity)||!function_exists('posix_geteuid')||posix_geteuid()===0||posix_geteuid()!==$identity['uid']
      ||!is_string($storageRoot)||$storageRoot===''||realpath($storageRoot)!==$storageRoot
      ||!is_dir($storageRoot)||fileowner($storageRoot)!==posix_geteuid()||!is_writable($storageRoot)) {
    fwrite(STDERR,"MAIL_IMPORT_PREFLIGHT=BLOCKED\n");exit(2);
  }
  try {
    new \Brebo\Office\Documents\OfficePrivateFileStorage($storageRoot);
    if($sharedStorage){
      if($storageRoot!=='/srv/brebo/private/office-test-mail')throw new RuntimeException('mail_attachment_storage_acl_blocked');
      verifySharedMailOriginal(null);
    }
  } catch(Throwable) {
    fwrite(STDERR,"MAIL_IMPORT_PREFLIGHT=SHARED_STORAGE_BLOCKED\n");exit(2);
  }
}
if (($argv[1]??'')==='--verify-collector') {
  if ($collector===false)exit(2);
  echo "MAIL_IMPORT_PREFLIGHT=OK\n";exit(0);
}
$lock = fopen(sys_get_temp_dir().'/brebo-office-maildir-import.lock','c');
if (!$lock || !flock($lock, LOCK_EX|LOCK_NB)) exit(0);
$ingest = new \Brebo\Office\Mail\OfficeFunctionalMailIngest($db,new \Brebo\Office\Mail\OfficeNativeMailboxRepository($db));
$parser = new \Brebo\Office\Mail\OfficeMaildirNormalizer();
$root = '/var/vmail/testmail.brebobv.nl';
$failures = $processed = 0;
foreach ($boxes as $box) {
  if (!preg_match('/^([a-z0-9][a-z0-9._+-]*)@testmail\.brebobv\.nl$/D',$box['address'],$m)) { ++$failures; continue; }
  $home = $root.'/'.$m[1];
  foreach (['new','cur'] as $folder) {
    $dir = $home.'/'.$folder;
    if (realpath($dir) !== $dir || !is_readable($dir)) { ++$failures; continue; }
    foreach (new DirectoryIterator($dir) as $file) {
      if ($file->isDot() || $file->isLink() || !$file->isFile()) continue;
      try {
        if ($file->getSize() > 26214400) throw new RuntimeException('Message exceeds import limit');
        $raw = file_get_contents($file->getPathname(),false,null,0,26214401);
        if ($raw === false || strlen($raw)>26214400) throw new RuntimeException('Read failed');
        $msg = $parser->normalize($raw,$box['address']);
        $storage = null;
        if ($msg['attachments'] !== []) {
          $storageRoot = getenv('OFFICE_MAIL_ATTACHMENT_STORAGE_ROOT');
          if (!is_string($storageRoot) || $storageRoot === '') throw new RuntimeException('mail_attachment_storage_not_configured');
          $storage = new \Brebo\Office\Documents\OfficePrivateFileStorage($storageRoot,
            $sharedStorage ? static fn(string $key)=>verifySharedMailOriginal($key) : null);
        }
        $ingest->storeWithAttachments((int)$box['id'],[
          'source_id'=>'maildir:'.hash('sha256',$raw),
          'sender'=>mb_strcut($msg['from'],0,320,'UTF-8'),
          'recipient'=>$box['address'],
          'subject'=>mb_strcut($msg['subject'],0,512,'UTF-8'),
          'received_at'=>gmdate('Y-m-d H:i:s',$file->getMTime()),
          'body_text'=>mb_strcut($msg['text'],0,2097152,'UTF-8'),
        ], $msg['attachments'], $storage);
        ++$processed;
      } catch (Throwable $e) {
        ++$failures;
        // Only fixed codes; never log raw provider/database errors, mail text or filenames.
        $known=['mail_attachment_storage_not_configured','private_storage_root_unavailable','storage_must_be_outside_webroot',
          'storage_directory_creation_failed','unsafe_storage_directory','temporary_file_failed','open_failed','copy_failed',
          'storage_commit_failed','stored_original_integrity_failed','mail_attachment_storage_acl_blocked','mail_attachment_metadata_conflict','mail_attachment_write_failed',
          'mail_attachment_integrity_failed','invalid_mail_attachment','mail_attachment_bytes_limit'];
        $reason=$e instanceof PDOException?'database_error':(in_array($e->getMessage(),$known,true)?$e->getMessage():'unclassified');
        error_log('maildir_import_failed mailbox='.(int)$box['id'].' type='.$e::class.' reason='.$reason);
      }
    }
  }
  $ingest->reconcileCrmReceipts((int)$box['id']);
}
$crm=$ingest->crmReceiptMetrics();
echo "MAIL_CRM_RECEIPT_STATUS={$crm['status']}\nMAIL_CRM_RECEIPT_RECORDED={$crm['recorded']}\nMAIL_CRM_RECEIPT_EXISTING={$crm['existing']}\nMAIL_CRM_RECEIPT_DEFERRED={$crm['failures']}\n";
echo "MAILDIR_PROCESSED=$processed\nMAILDIR_FAILURES=$failures\n";
exit($failures ? 1 : 0);
