<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Documents/OfficePrivateFileStorage.php';

use Brebo\Office\Documents\OfficePrivateFileStorage;

$root = sys_get_temp_dir() . '/office-private-storage-test-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700)) {
    throw new RuntimeException('setup_failed');
}
$source = tempnam(sys_get_temp_dir(), 'office-source-');
file_put_contents($source, 'BREBO original test');
try {
    $storage = new OfficePrivateFileStorage($root);
    $a = $storage->put($source);
    $b = $storage->put($source);
    if ($a !== $b || $a['storage_provider'] !== 'office_private'
        || file_get_contents($storage->authorizedPath($a['storage_key'])) !== 'BREBO original test') {
        throw new RuntimeException('storage_roundtrip_failed');
    }
    try {
        $storage->authorizedPath('../etc/passwd');
        throw new RuntimeException('traversal_was_accepted');
    } catch (InvalidArgumentException $expected) {
    }
    $parent=$root.'/originals';
    $prefix=dirname($storage->authorizedPath($a['storage_key']));
    chmod($parent,0750);chmod($prefix,0750);
    $keys=[];
    $shared=new OfficePrivateFileStorage($root,static function(string $key)use(&$keys,$storage):void{
        if(file_get_contents($storage->authorizedPath($key))!=='BREBO original test')
            throw new RuntimeException('callback_received_unverified_original');
        $keys[]=$key;
    });
    if($shared->put($source)!==$a||$keys!==[$a['storage_key']])
        throw new RuntimeException('verified_callback_not_called');
    clearstatcache(true,$parent);clearstatcache(true,$prefix);
    if((fileperms($parent)&0777)!==0750||(fileperms($prefix)&0777)!==0750)
        throw new RuntimeException('shared_directory_mode_was_reset');
    $failed=false;
    try{(new OfficePrivateFileStorage($root,static function(string $key):void{
        throw new RuntimeException('scoped_policy_rejected');
    }))->put($source);}catch(RuntimeException $e){$failed=$e->getMessage()==='scoped_policy_rejected';}
    if(!$failed)throw new RuntimeException('callback_rejection_not_propagated');
    $storage->put($source);
    clearstatcache(true,$parent);clearstatcache(true,$prefix);
    if((fileperms($parent)&0777)!==0700||(fileperms($prefix)&0777)!==0700)
        throw new RuntimeException('legacy_private_policy_changed');
    echo "OFFICE_PRIVATE_STORAGE_TEST_OK\nOFFICE_SHARED_MAIL_CALLBACK=PASS\n";
} finally {
    @unlink($source);
    $files = glob($root . '/originals/*/*') ?: [];
    foreach ($files as $file) { @unlink($file); }
    foreach (glob($root . '/originals/*') ?: [] as $directory) { @rmdir($directory); }
    @rmdir($root . '/originals');
    @rmdir($root);
}
