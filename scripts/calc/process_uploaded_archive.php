<?php
declare(strict_types=1);
// Trusted CLI only: actual active Office-test administrator must still own the upload.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!function_exists('posix_geteuid') || posix_geteuid() === 0) { fwrite(STDERR,"OFFICE_UPLOAD_INVENTORY_BLOCKED nonroot_required\n"); exit(2); }
$src=dirname(__DIR__,2).'/office-independent/src/';
require_once $src.'Intake/OfficeMount.php';
require_once $src.'Approval/OfficeTestSiteAdministratorAccess.php';
require_once $src.'Documents/OfficeArchiveUpload.php';
use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Approval\OfficeTestSiteAdministratorAccess;
use Brebo\Office\Documents\OfficeArchiveUpload;
try {
    if (!OfficeMount::isTest() || getenv('OFFICE_TEST_ARCHIVE_UPLOAD_ENABLED') !== 'enabled')
        throw new RuntimeException('worker_not_enabled');
    $options=getopt('', ['owner:','job:'], $rest);
    $owner=$options['owner']??null; $job=$options['job']??null;
    if ($rest !== $argc || !is_string($owner) || !preg_match('/^[1-9][0-9]{0,18}$/D',$owner)
        || !is_string($job) || !preg_match('/^[a-f0-9]{32}$/D',$job))
        throw new RuntimeException('worker_scope_invalid');
    $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',
        getenv('OFFICE_INTAKE_DB_PASSWORD')?:'', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_test'
        || !(new OfficeTestSiteAdministratorAccess($db))->isAuthorized($owner,true))
        throw new RuntimeException('worker_forbidden');
    $root=getenv('OFFICE_ARCHIVE_UPLOAD_ROOT')?:'';
    $status=(new OfficeArchiveUpload($root))->status($owner,$job);
    if ($status['state'] !== 'received_unverified') throw new RuntimeException('upload_not_received');
    unset($db,$status);
    // Fixed executable/entry point, no shell and no database/provider credentials in child env.
    // Independent hard wall-clock watchdog, including a stalled native parser.
    // Python publishes a normal timeout after 3600 seconds; GNU timeout terminates
    // the whole child process group after a short grace period if needed.
    if (!is_executable('/usr/bin/timeout')) throw new RuntimeException('worker_watchdog_unavailable');
    $process=proc_open(['/usr/bin/timeout','--signal=TERM','--kill-after=10s','3610s',
        '/usr/bin/python3',__DIR__.'/process_uploaded_archive.py',
        '--root',$root,'--owner',$owner,'--job',$job],
        [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR],$pipes,__DIR__,
        ['PATH'=>'/usr/bin:/bin','LANG'=>'C.UTF-8','PYTHONDONTWRITEBYTECODE'=>'1']);
    if (!is_resource($process)) throw new RuntimeException('worker_unavailable');
    exit(proc_close($process));
} catch (Throwable $e) {
    fwrite(STDERR,"OFFICE_UPLOAD_INVENTORY_BLOCKED authorization_or_worker_unavailable\n");
    exit(2);
}
