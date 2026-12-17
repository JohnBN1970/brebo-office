<?php
declare(strict_types=1);
// Trusted CLI only: actual active Office-test administrator must still own the upload.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!function_exists('posix_geteuid') || posix_geteuid() === 0) { fwrite(STDERR,"OFFICE_UPLOAD_INVENTORY_BLOCKED nonroot_required\n"); exit(2); }

use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Approval\OfficeTestSiteAdministratorAccess;
use Brebo\Office\Documents\OfficeArchiveUpload;

try {
    // Source checkout and exact immutable release are the only layouts.
    // __DIR__ resolves the deployed current symlink to its actual release.
    $base=dirname(__DIR__,2);
    if (basename(__DIR__)==='archive-worker' && basename(dirname(__DIR__))==='runtime') {
        $marker=$base.'/.office-source-sha';
        if (!preg_match('/^[a-f0-9]{40}$/D',basename($base))
            || !is_file($marker) || is_link($marker)
            || trim((string)file_get_contents($marker))!==basename($base))
            throw new RuntimeException('worker_release_identity_invalid');
        $src=$base.'/src/';
    } elseif (basename(__DIR__)==='calc' && basename(dirname(__DIR__))==='scripts') {
        $src=$base.'/office-independent/src/';
    } else throw new RuntimeException('worker_layout_invalid');
    foreach (['Intake/OfficeMount.php','Approval/OfficeTestSiteAdministratorAccess.php','Documents/OfficeArchiveUpload.php'] as $file) {
        if (!is_file($src.$file) || is_link($src.$file)) throw new RuntimeException('worker_source_missing');
        require_once $src.$file;
    }
    if (PHP_INT_SIZE<8 || !extension_loaded('pdo_mysql') || !extension_loaded('mbstring')
        || !extension_loaded('fileinfo') || !function_exists('proc_open')
        || !is_executable('/usr/bin/timeout') || !is_executable('/usr/bin/python3'))
        throw new RuntimeException('worker_dependencies_unavailable');
    $run=static function(array $arguments):int {
        // Fixed executable/entry point, no shell and no database/provider credentials in child env.
        // Ignore injected Python settings/user site packages; never write bytecode into the release.
        $process=proc_open(['/usr/bin/timeout','--signal=TERM','--kill-after=10s','3610s',
            '/usr/bin/python3','-B','-E','-s',__DIR__.'/process_uploaded_archive.py',...$arguments],
            [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR],$pipes,__DIR__,
            ['PATH'=>'/usr/bin:/bin','LANG'=>'C.UTF-8']);
        if (!is_resource($process)) throw new RuntimeException('worker_unavailable');
        return proc_close($process);
    };
    // Read-only probe; intentionally independent of feature flags and DB.
    if ($argc===2 && $argv[1]==='--check-runtime') {
        $code=$run(['--check-runtime']);
        if ($code===0) {
            echo "OFFICE_ARCHIVE_CLI_RUNTIME=PASS\n";
            echo "OFFICE_CALC_PREVIEW_BCMATH=".(extension_loaded('bcmath')?'AVAILABLE':'NOT_AVAILABLE')."\n";
        }
        exit($code);
    }
    if (!OfficeMount::isTest() || getenv('OFFICE_TEST_ARCHIVE_UPLOAD_ENABLED') !== 'enabled')
        throw new RuntimeException('worker_not_enabled');
    $automatic=$argc===2 && $argv[1]==='--next';
    $owner=null; $job=null; $calcOnly=false;
    if (!$automatic) {
        $options=getopt('', ['owner:','job:','calc-preview'], $rest);
        $owner=$options['owner']??null; $job=$options['job']??null;
        $calcOnly=array_key_exists('calc-preview',$options);
        if ($rest !== $argc || count($options)!==($calcOnly?3:2) || !is_string($owner) || !preg_match('/^[1-9][0-9]{0,18}$/D',$owner)
            || !is_string($job) || !preg_match('/^[a-f0-9]{32}$/D',$job))
            throw new RuntimeException('worker_scope_invalid');
    }
    $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',
        getenv('OFFICE_INTAKE_DB_PASSWORD')?:'', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_test')
        throw new RuntimeException('worker_forbidden');
    $access=new OfficeTestSiteAdministratorAccess($db);
    $root=getenv('OFFICE_ARCHIVE_UPLOAD_ROOT')?:'';
    $store=new OfficeArchiveUpload($root);
    $calcEnabled=getenv('OFFICE_TEST_CALC_EXTERNAL_PREVIEW_ENABLED')==='enabled';
    $calcPath=getenv('OFFICE_CALC_PREVIEW_UPLOAD_ROOT')?:'';
    $archiveResolved=realpath($root);
    $calcResolved=$calcPath!==''?realpath($calcPath):false;
    $separateCalcRoot=$calcEnabled && is_string($archiveResolved) && is_string($calcResolved)
        && $archiveResolved!=='/' && $calcResolved!=='/' && $calcResolved!==$archiveResolved
        && !str_starts_with($calcResolved,$archiveResolved.'/') && !str_starts_with($archiveResolved,$calcResolved.'/');
    if ($calcOnly) {
        if (!$separateCalcRoot) throw new RuntimeException('worker_calc_root_invalid');
        $root=$calcPath; $store=new OfficeArchiveUpload($root);
    }
    if ($automatic) {
        $candidate=$store->nextPendingInventory(static fn(string $id):bool=>$access->isAuthorized($id,true));
        if ($candidate===null && $separateCalcRoot) {
            $root=$calcPath; $store=new OfficeArchiveUpload($root);
            $candidate=$store->nextPendingInventory(static fn(string $id):bool=>$access->isAuthorized($id,true));
            $calcOnly=true;
        }
        if ($candidate===null) { echo "OFFICE_UPLOAD_INVENTORY no_pending_job\n"; exit(0); }
        $owner=$candidate['owner']; $job=$candidate['id'];
    }
    if (!$access->isAuthorized($owner,true)) throw new RuntimeException('worker_forbidden');
    $status=$store->status($owner,$job);
    if ($calcOnly !== (($status['kind']??null)==='calc_preview'))
        throw new RuntimeException('worker_scope_invalid');
    if ($status['state'] !== 'received_unverified') throw new RuntimeException('upload_not_received');
    unset($access,$db,$store,$status,$candidate);
    $arguments=['--root',$root,'--owner',$owner,'--job',$job];
    if ($automatic) $arguments[]='--pending-only';
    if ($calcOnly) $arguments[]='--calc-preview';
    exit($run($arguments));
} catch (Throwable $e) {
    fwrite(STDERR,"OFFICE_UPLOAD_INVENTORY_BLOCKED authorization_or_worker_unavailable\n");
    exit(2);
}
