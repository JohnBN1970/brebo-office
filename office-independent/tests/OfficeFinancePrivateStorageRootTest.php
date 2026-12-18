<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Finance/OfficeFinancePrivateStorageRoot.php';
use Brebo\Office\Finance\OfficeFinancePrivateStorageRoot;

function expectStorageFailure(callable $fn,string $label):void{
    try{$fn();}catch(RuntimeException){return;}
    throw new RuntimeException($label);
}
$old=[];
foreach(['OFFICE_BASE_PATH','OFFICE_FINANCE_UPLOAD_PRIVATE_ROOT','OFFICE_DOCUMENT_STORAGE_ROOT',
    'OFFICE_FINANCE_ENABLED','OFFICE_FINANCE_SCHEMA_VERIFIED','OFFICE_TEST_FINANCE_EXTRACTION_QUEUE_ENABLED'] as $key){
    $old[$key]=getenv($key);
}
$base=sys_get_temp_dir().'/finance-private-root-'.bin2hex(random_bytes(8));
$web=$base.'/web';$docs=$base.'/private-docs';
mkdir($web,0700,true);mkdir($docs,0700,true);
try{
    $_SERVER['DOCUMENT_ROOT']=$web;
    putenv('OFFICE_BASE_PATH=/office-test');
    putenv('OFFICE_FINANCE_UPLOAD_PRIVATE_ROOT');
    putenv('OFFICE_DOCUMENT_STORAGE_ROOT='.$docs);
    putenv('OFFICE_FINANCE_ENABLED');putenv('OFFICE_FINANCE_SCHEMA_VERIFIED');putenv('OFFICE_TEST_FINANCE_EXTRACTION_QUEUE_ENABLED');

    $storage=OfficeFinancePrivateStorageRoot::resolve(false);
    if($storage!==null||file_exists($docs.'/finance-drafts'))throw new RuntimeException('Read must not create Finance storage');
    // The authenticated intake GET must tolerate an absent root before the first POST creates it.
    $controller=file_get_contents(dirname(__DIR__).'/public/office-finance.php');
    if($controller===false||!str_contains($controller,'if (is_string($storage) && is_dir($storage) && !is_link($storage)) {'))
        throw new RuntimeException('Finance intake listing must guard the nullable storage root');
    if(is_string($storage)&&is_dir($storage)&&!is_link($storage))throw new RuntimeException('Missing directory must be skipped');
    $root=OfficeFinancePrivateStorageRoot::resolve(true);
    if($root!==$docs.'/finance-drafts'||!is_dir($root)||(fileperms($root)&07777)!==0700)throw new RuntimeException('Private fallback directory');
    $again=OfficeFinancePrivateStorageRoot::resolve(false);
    if($again!==$root)throw new RuntimeException('Stable fallback path');

    putenv('OFFICE_FINANCE_ENABLED=enabled');putenv('OFFICE_FINANCE_SCHEMA_VERIFIED=enabled');
    putenv('OFFICE_TEST_FINANCE_EXTRACTION_QUEUE_ENABLED=enabled');
    putenv('OFFICE_FINANCE_UPLOAD_PRIVATE_ROOT');
    expectStorageFailure(fn()=>OfficeFinancePrivateStorageRoot::resolve(true),'Worker accepted an implicit FPM-only fallback');

    putenv('OFFICE_FINANCE_UPLOAD_PRIVATE_ROOT='.$root);
    if(OfficeFinancePrivateStorageRoot::resolve(false)!==$root)throw new RuntimeException('Explicit shared root');
    putenv('OFFICE_FINANCE_UPLOAD_PRIVATE_ROOT='.$docs);
    expectStorageFailure(fn()=>OfficeFinancePrivateStorageRoot::resolve(false),'Document root itself accepted as Finance root');

    $outside=$base.'/outside';mkdir($outside,0700);
    $link=$docs.'/finance-drafts-link';symlink($outside,$link);
    putenv('OFFICE_TEST_FINANCE_EXTRACTION_QUEUE_ENABLED');
    putenv('OFFICE_FINANCE_UPLOAD_PRIVATE_ROOT='.$link);
    expectStorageFailure(fn()=>OfficeFinancePrivateStorageRoot::resolve(true),'Symlink root accepted');

    putenv('OFFICE_FINANCE_UPLOAD_PRIVATE_ROOT='.$web);
    expectStorageFailure(fn()=>OfficeFinancePrivateStorageRoot::resolve(false),'Web root accepted');
    putenv('OFFICE_BASE_PATH=/office');
    expectStorageFailure(fn()=>OfficeFinancePrivateStorageRoot::resolve(false),'Production path accepted');
    echo "OFFICE_FINANCE_PRIVATE_STORAGE_ROOT_PASS\n";
}finally{
    foreach($old as $key=>$value){if($value===false)putenv($key);else putenv($key.'='.$value);}
    unset($_SERVER['DOCUMENT_ROOT']);
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $item){if($item->isDir()&&!$item->isLink())rmdir($item->getPathname());else unlink($item->getPathname());}
    rmdir($base);
}
