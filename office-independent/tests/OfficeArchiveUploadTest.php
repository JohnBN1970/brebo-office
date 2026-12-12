<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Documents/OfficeArchiveUpload.php';
use Brebo\Office\Documents\OfficeArchiveUpload as Upload;

$root = sys_get_temp_dir().'/office-archive-'.bin2hex(random_bytes(12));
if (!mkdir($root,0700)) throw new RuntimeException('fixture root');
$checks=0;
function check(bool $ok,string $why): void { global $checks; ++$checks; if (!$ok) throw new RuntimeException($why); }
function denied(callable $fn,string $code): void {
    try { $fn(); } catch (DomainException $e) { check($e->getMessage()===$code,$code.' got '.$e->getMessage()); return; }
    throw new RuntimeException('Expected '.$code);
}
function removeFixture(string $p): void {
    if (is_dir($p) && !is_link($p)) { foreach (new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $f) removeFixture($f->getPathname()); rmdir($p); }
    else unlink($p);
}
try {
    $space=200*1024**3;
    $s=new Upload($root,static function()use(&$space){return $space;});
    denied(fn()=>$s->begin('1','../wrong.zip',10),'upload_invalid_archive');
    denied(fn()=>$s->begin('1','no.exe',10),'upload_invalid_archive');
    denied(fn()=>$s->begin('1','large.tar',Upload::MAX_BYTES+1),'upload_invalid_archive');
    $part=str_repeat('a',Upload::CHUNK_BYTES);$tail='fixture';$size=strlen($part.$tail);
    $job=$s->begin('1','project.tar.gz',$size);$id=$job['id'];
    check($job['offset']===0&&$job['state']==='receiving','new job');
    check(count($s->list('1'))===1&&$s->list('2')===[],'owner isolation');
    denied(fn()=>$s->status('2',$id),'upload_not_found');
    denied(fn()=>$s->chunk('2',$id,0,$part,hash('sha256',$part)),'upload_not_found');
    denied(fn()=>$s->chunk('1',$id,Upload::CHUNK_BYTES,$tail,hash('sha256',$tail)),'upload_offset_conflict');
    denied(fn()=>$s->chunk('1',$id,0,$part,str_repeat('0',64)),'upload_invalid_chunk');
    denied(fn()=>$s->chunk('1',$id,0,$tail,hash('sha256',$tail)),'upload_invalid_chunk');
    $space=1;
    denied(fn()=>$s->chunk('1',$id,0,$part,hash('sha256',$part)),'upload_insufficient_space');
    $space=200*1024**3;
    $j=$s->chunk('1',$id,0,$part,hash('sha256',$part));
    check($j['offset']===Upload::CHUNK_BYTES,'first chunk');
    check($s->chunk('1',$id,0,$part,hash('sha256',$part))===$j,'idempotent retry');
    $different=str_repeat('b',Upload::CHUNK_BYTES);
    denied(fn()=>$s->chunk('1',$id,0,$different,hash('sha256',$different)),'upload_chunk_conflict');
    check($s->status('1',$id)['hashes']===[hash('sha256',$part)],'resume hashes');
    // Simulate crash before publishing metadata; next write truncates suffix.
    file_put_contents($root.'/'.$id.'/archive.bin','oops',FILE_APPEND);
    $j=$s->chunk('1',$id,Upload::CHUNK_BYTES,$tail,hash('sha256',$tail));
    check($j['state']==='received_unverified'&&$j['offset']===$size,'received only');
    check($j['inventory']['state']==='awaiting_inventory','complete bytes do not imply processed inventory');
    check(hash_file('sha256',$root.'/'.$id.'/archive.bin')===hash('sha256',$part.$tail),'exact bytes');
    check($s->nextPendingInventory(static fn(string $owner):bool=>$owner==='1')===['owner'=>'1','id'=>$id],'trusted CLI selects complete authorized upload');
    check($s->nextPendingInventory(static fn(string $owner):bool=>false)===null,'revoked owner not scheduled');
    $other=$s->begin('2','second.zip',3);
    check($s->nextPendingInventory(static fn(string $owner):bool=>$owner==='2')===null,'incomplete source not scheduled');
    $s->chunk('2',$other['id'],0,'abc',hash('sha256','abc'));
    check($s->nextPendingInventory(static fn(string $owner):bool=>$owner==='2')===['owner'=>'2','id'=>$other['id']],'next authorized owner independent of first');
    // A worker status, including a failed status, is never automatically retried.
    $statusPath=$root.'/'.$other['id'].'/inventory-status.json';
    file_put_contents($statusPath,json_encode(['contract'=>'office-archive-upload-inventory-v1','job_id'=>$other['id'],'owner'=>'2','bytes'=>3,
        'chunk_commitment'=>hash('sha256',hash('sha256','abc')),'canonical_records_created'=>false,'knowledge_approved'=>false,
        'updated_at'=>time(),'state'=>'blocked','reason'=>'calc_archive_tar_decode_failed']));
    chmod($statusPath,0600);
    check($s->nextPendingInventory(static fn(string $owner):bool=>$owner==='2')===null,'blocked upload requires explicit retry');
    unlink($statusPath);
    check($s->nextPendingInventory(static fn(string $owner):bool=>$owner==='2')===['owner'=>'2','id'=>$other['id']],'pending source can be selected again');
    denied(fn()=>$s->cancel('1',$id),'upload_already_received');
    $pending=$s->begin('1','pending.zip',10);
    denied(fn()=>$s->cancel('2',$pending['id']),'upload_not_found');
    $s->cancel('1',$pending['id']);
    check(count($s->list('1'))===1,'cancel incomplete');
    for($i=0;$i<4;$i++)$s->begin('1','large-'.$i.'.tar',Upload::MAX_BYTES);
    denied(fn()=>$s->begin('1','exceeds.tar',Upload::MAX_BYTES),'upload_quota');
    $space=Upload::RESERVE_BYTES+1;
    denied(fn()=>$s->begin('2','disk.zip',2),'upload_insufficient_space');
    chmod($root,0755);
    try { new Upload($root); throw new LogicException('unsafe root accepted'); }
    catch (RuntimeException $e) { check($e->getMessage()==='upload_storage_not_private','private permissions'); }
    chmod($root,0700);
    $page=file_get_contents(__DIR__.'/../public/office-archive-import.php');
    foreach (['OfficeMount::isTest()','OfficeTestSiteAdministratorAccess','SELECT DATABASE()','brebo_office_test','OFFICE_TEST_ARCHIVE_UPLOAD_ENABLED','HTTP_X_CSRF_TOKEN','hash_equals($csrf','awaiting_inventory','inventory_ready','crypto.subtle.digest','Cache-Control: no-store'] as $required)
        check(str_contains($page,$required),'route contract '.$required);
    foreach (['shell_exec(','proc_open(','INSERT INTO office_','exec('] as $forbidden)
        check(!str_contains($page,$forbidden),'route side effect '.$forbidden);
    foreach (['office-settings.php','index.php'] as $name)
        check(str_contains(file_get_contents(__DIR__.'/../public/'.$name),'/office-test/instellingen/integraties'),'navigation '.$name);
    echo "OFFICE_ARCHIVE_UPLOAD_PASS checks=$checks private_fixture_only\n";
} finally { chmod($root,0700); removeFixture($root); }
