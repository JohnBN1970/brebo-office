<?php
declare(strict_types=1);

require_once __DIR__.'/OfficeMailFreshSchemaContractTest.php';
require_once __DIR__.'/../src/Mail/OfficeMaildirNormalizer.php';
require_once __DIR__.'/../src/Mail/OfficeNativeMailboxRepository.php';
require_once __DIR__.'/../src/Mail/OfficeFunctionalMailIngest.php';
require_once __DIR__.'/../src/Documents/OfficePrivateFileStorage.php';
use Brebo\Office\Mail\OfficeMaildirNormalizer;
use Brebo\Office\Mail\OfficeNativeMailboxRepository;
use Brebo\Office\Mail\OfficeFunctionalMailIngest;
use Brebo\Office\Documents\OfficePrivateFileStorage;

$checks=0;
$must=static function(bool $ok,string $why)use(&$checks):void {
    if (!$ok) throw new RuntimeException($why);
    ++$checks;
};
$reject=static function(callable $fn,string $why)use($must):void {
    $rejected=false;
    try {$fn();} catch (InvalidArgumentException|RuntimeException $expected) {$rejected=true;}
    $must($rejected,$why);
};
$parser=new OfficeMaildirNormalizer();
$address='inbox@example.invalid';
$head="From: Test <supplier@example.invalid>\r\nTo: info@example.invalid\r\nSubject: Factuur proef\r\nMessage-ID: <native-mail-fixture@example.invalid>\r\n";
$pdf="%PDF-1.4\n% synthetic binary fixture \x00\xff\n%%EOF\n";
$attachmentText="Niet de berichttekst.\r\nBijlage.";
$binary="a--outer-b\r\n\x00\xff";
$raw=$head."Content-Type: multipart/mixed; boundary=outer\r\n\r\nPreamble must not appear.\r\n"
    ."--outer\r\nContent-Type: multipart/alternative; boundary=inner\r\n\r\n"
    ."--inner\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nFactuurtekst & controle.\r\n"
    ."--inner\r\nContent-Type: text/html\r\n\r\n<p>Andere tekst</p>\r\n--inner--\r\n"
    ."--outer\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment; filename*=UTF-8''Factuur%20%C3%A9.pdf\r\n"
    ."Content-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($pdf),60,"\r\n")
    ."--outer\r\nContent-Type: text/plain; name=bijlage.txt\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
    .quoted_printable_encode($attachmentText)."\r\n"
    ."--outer\r\nContent-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=\"../binary.dat\"\r\n"
    ."Content-Transfer-Encoding: binary\r\n\r\n".$binary."\r\n--outer--\r\nEpilogue must not appear.";
$msg=$parser->normalize($raw,$address);
$must($msg['from']==='supplier@example.invalid'&&$msg['to']===$address,'Technical recipient changed');
$must($msg['source_id']==='smtp:native-mail-fixture@example.invalid','Original source ID lost');
$must($msg['text']==='Factuurtekst & controle.','Plain body selection or attachment exclusion failed');
$must(count($msg['attachments'])===3,'Missing MIME attachments');
$must($msg['attachments'][0]===['filename'=>'Factuur é.pdf','content_type'=>'application/pdf','bytes'=>$pdf],'PDF bytes or encoded name changed');
$must($msg['attachments'][1]['bytes']===$attachmentText&&$msg['attachments'][1]['filename']==='bijlage.txt','Text attachment lost or merged into body');
$must($msg['attachments'][2]['bytes']===$binary&&!str_contains($msg['attachments'][2]['filename'],'/'),'Boundary substring or unsafe filename');
$html=$parser->normalize($head."Content-Type: text/html; charset=UTF-8\r\n\r\n<p>Hallo &amp; test</p><script>hidden</script>",$address);
$must($html['text']==='Hallo & test'&&$html['attachments']===[],'HTML-only safe text fallback');
$reject(fn()=> $parser->normalize($head."Content-Type: application/pdf\r\nContent-Transfer-Encoding: base64\r\n\r\n@@@",$address),'Malformed transfer accepted');
$reject(fn()=> $parser->normalize($head."Content-Type: multipart/mixed; boundary=x\r\n\r\n--x\r\nContent-Type: text/plain\r\n\r\nUnclosed",$address),'Unclosed multipart accepted');
$many=$head."Content-Type: multipart/mixed; boundary=x\r\n\r\n";
for($i=0;$i<101;$i++)$many.="--x\r\nContent-Type: application/pdf\r\n\r\nx\r\n";
$many.="--x--\r\n";
$reject(fn()=> $parser->normalize($many,$address),'Too many attachments accepted');
$deep="Content-Type: text/plain\r\n\r\nx";
for($i=0;$i<22;$i++)$deep="Content-Type: multipart/mixed; boundary=b$i\r\n\r\n--b$i\r\n".$deep."\r\n--b$i--\r\n";
$reject(fn()=> $parser->normalize($head.$deep,$address),'MIME nesting limit absent');
// Real Zoho-style RFC 2231 continued parameters, including a split UTF-8
// character, out-of-order sections and a literal semicolon inside a quote.
$continued=$parser->normalize($head."Content-Type: application/pdf\r\nContent-Disposition: attachment; filename*1*=%A9%20December.pdf;\r\n filename*0*=UTF-8''Factuur%20%C3\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode($pdf),$address);
$must($continued['attachments'][0]===['filename'=>'Factuur é December.pdf','content_type'=>'application/pdf','bytes'=>$pdf],'RFC2231 split UTF8 filename lost');
$inline=$parser->normalize($head."Content-Type: text/plain; name*0=\"werk;\"; name*1=\"bon.txt\"\r\nContent-Disposition: inline\r\n\r\n".$attachmentText,$address);
$must($inline['text']===''&&$inline['attachments'][0]['filename']==='werk;bon.txt'&&$inline['attachments'][0]['bytes']===$attachmentText,'Continued inline name leaked attachment into message body');
$mixed=$parser->normalize($head."Content-Type: text/plain\r\nContent-Disposition: inline; filename*0*=ISO-8859-1''caf%E9; filename*1=.txt\r\n\r\nx",$address);
$must($mixed['text']===''&&$mixed['attachments'][0]['filename']==='café.txt','Mixed encoded and unencoded filename sections');
$quoted=$parser->normalize($head."Content-Type: text/plain; name=\"x; filename*1=not-a-parameter.txt\"\r\n\r\nx",$address);
$must($quoted['text']===''&&$quoted['attachments'][0]['filename']==='x; filename*1=not-a-parameter.txt','Quoted semicolon interpreted as parameter');
foreach ([
  "filename*0=first; filename*2=last.txt",
  "filename*0=first; filename*0*=UTF-8''second",
  "filename*0=first; filename*0=second",
  "filename*0*=UTF-8''bad%ZZ; filename*1=.txt",
  "filename*0*=UTF-8''bad%C3; filename*1=.txt",
  "filename*1=last.txt",
  "filename*00=first",
  "filename*=UTF-8''valid.txt; filename*0=ambiguous.txt",
  "filename*0=\"unterminated; filename*1=.txt",
] as $malformed) {
  $reject(fn()=> $parser->normalize($head."Content-Type: text/plain\r\nContent-Disposition: inline; ".$malformed."\r\n\r\nprivate fixture attachment",$address),'Malformed continued filename did not fail closed');
}
echo "OFFICE_MAILDIR_MIME_PASS checks=$checks\n";

// Only an explicitly provisioned disposable CI database; all fixtures are
// connection-local temporary tables. Never create or alter persistent tables.
$dsn=getenv('MAIL_TEST_DSN');
if (!is_string($dsn)||$dsn==='') {
    echo "OFFICE_MAILDIR_MARIADB=NOT_RUN\n";
    exit(0);
}
$db=new PDO($dsn,(string)getenv('MAIL_TEST_USER'),(string)getenv('MAIL_TEST_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$must($db->query('SELECT DATABASE()')->fetchColumn()==='brebo_office_test','Wrong database');
$db->exec("CREATE TEMPORARY TABLE office_mail_mailboxes(id BIGINT UNSIGNED PRIMARY KEY,mailbox_type VARCHAR(20),active TINYINT);
CREATE TEMPORARY TABLE office_mail_messages(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,mailbox_id BIGINT UNSIGNED NOT NULL,
  source_id VARCHAR(512) NOT NULL,source_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  sender VARCHAR(320),recipient VARCHAR(1000),subject VARCHAR(512),received_at DATETIME,body_text MEDIUMTEXT,
  UNIQUE KEY uq_message(mailbox_id,source_hash));
CREATE TEMPORARY TABLE office_mail_board_routes(message_id BIGINT UNSIGNED PRIMARY KEY,module_key VARCHAR(32),suggested_module VARCHAR(32),suggestion_reason VARCHAR(1000),updated_at DATETIME);
CREATE TEMPORARY TABLE office_mail_attachments(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,message_id BIGINT UNSIGNED,
 filename VARCHAR(512),content_type VARCHAR(190),byte_size BIGINT UNSIGNED,private_storage_key VARCHAR(512),
 sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin,KEY ix_message(message_id));
INSERT INTO office_mail_mailboxes VALUES(1,'functional',1),(2,'personal',1),(3,'functional',0)");
putenv('OFFICE_MAIL_BOARD_SCHEMA_VERIFIED=enabled');
$repo=new OfficeNativeMailboxRepository($db);
$ingest=new OfficeFunctionalMailIngest($db,$repo);
$root=sys_get_temp_dir().'/office-mail-originals-'.bin2hex(random_bytes(12));
if(!mkdir($root,0700))throw new RuntimeException('Fixture private root failed');
$clean=static function(string $dir)use(&$clean):void {
    foreach(new DirectoryIterator($dir) as $entry){
        if($entry->isDot())continue;
        if($entry->isDir()&&!$entry->isLink())$clean($entry->getPathname());
        else unlink($entry->getPathname());
    }
    rmdir($dir);
};
$storage=new OfficePrivateFileStorage($root);
$input=['source_id'=>'maildir:'.hash('sha256',$raw),'sender'=>$msg['from'],'recipient'=>$msg['to'],'subject'=>$msg['subject'],
    'body_text'=>$msg['text'],'received_at'=>'2026-12-12 10:00:00'];
$count=static fn(string $table):int=>(int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
try {
    $reject(fn()=> $ingest->storeWithAttachments(1,$input,$msg['attachments'],null),'No storage must block attachment message');
    $must($count('office_mail_messages')===0,'Failed storage wrote a message');
    $reject(fn()=> $ingest->storeWithAttachments(2,$input,$msg['attachments'],$storage),'Personal mailbox imported automatically');
    $reject(fn()=> $ingest->storeWithAttachments(3,$input,$msg['attachments'],$storage),'Inactive mailbox imported');
    $must($count('office_mail_messages')===0,'Unauthorized message written');
    // Simulate an existing text-only import. Replaying the same raw source adds
    // missing attachments without replacing the message or its manual route.
    $id=$ingest->store(1,$input);
    $db->exec("UPDATE office_mail_board_routes SET module_key='projecten' WHERE message_id=$id");
    $must($ingest->storeWithAttachments(1,$input,$msg['attachments'],$storage)===$id,'Backfill created duplicate message');
    $must($ingest->storeWithAttachments(1,$input,$msg['attachments'],$storage)===$id,'Replay changed message ID');
    $must($count('office_mail_messages')===1&&$count('office_mail_attachments')===3,'Replay duplicated records');
    $route=$db->query("SELECT module_key,suggested_module FROM office_mail_board_routes")->fetch(PDO::FETCH_ASSOC);
    $must($route===['module_key'=>'projecten','suggested_module'=>'finance'],'Manual routing or original suggestion changed');
    $rows=$db->query("SELECT filename,content_type,byte_size,private_storage_key,sha256 FROM office_mail_attachments ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as $i=>$row){
        $a=$msg['attachments'][$i];
        $must($row['filename']===$a['filename']&&$row['content_type']===$a['content_type'],'Stored metadata differs');
        $must((int)$row['byte_size']===strlen($a['bytes'])&&hash_equals(hash('sha256',$a['bytes']),$row['sha256']),'Stored hash or size differs');
        $must(file_get_contents($storage->authorizedPath($row['private_storage_key']))===$a['bytes'],'Private original not identical');
    }
    $new=$input;$new['source_id']='maildir:rollback-fixture';
    $badBytes='corrupt-target-fixture';
    $badHash=hash('sha256',$badBytes);
    $badDir=$root.'/originals/'.substr($badHash,0,2);
    if(!is_dir($badDir))mkdir($badDir,0700);
    file_put_contents($badDir.'/'.$badHash,'wrong existing original');
    $rollbackParts=[$msg['attachments'][0],['filename'=>'bad.pdf','content_type'=>'application/pdf','bytes'=>$badBytes]];
    $reject(fn()=> $ingest->storeWithAttachments(1,$new,$rollbackParts,$storage),'Corrupt original accepted');
    $must($count('office_mail_messages')===1&&$count('office_mail_attachments')===3&&$count('office_mail_board_routes')===1,'Attachment failure did not roll back SQL');
    $unsafe=[['filename'=>'../bad.pdf','content_type'=>'application/pdf','bytes'=>$pdf]];
    $reject(fn()=> $ingest->storeWithAttachments(1,$new,$unsafe,$storage),'Unsafe metadata accepted');
    $must(!$db->inTransaction(),'Transaction left open');
} finally { $clean($root); }
echo "OFFICE_MAILDIR_ATTACHMENT_PERSISTENCE_PASS checks=$checks\n";
