<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Documents/OfficeAiKnowledgeStore.php';
use Brebo\Office\Documents\OfficeAiKnowledgeStore;
use Brebo\Office\Documents\OfficeAiKnowledgeView;
use Brebo\Office\Documents\OfficeAiKnowledgeHandler;
require_once __DIR__.'/../src/Documents/OfficeAiKnowledgeView.php';
require_once __DIR__.'/../src/Documents/OfficeAiKnowledgeHandler.php';

$name = getenv('OFFICE_AI_KNOWLEDGE_TEST_DB') ?: '';
if (!preg_match('/^brebo_ai_knowledge_ci_[a-zA-Z0-9_]+$/D', $name)) {
    throw new RuntimeException('UNSAFE_KNOWLEDGE_TEST_DATABASE');
}
$db = new PDO('mysql:host=127.0.0.1;dbname='.$name.';charset=utf8mb4',
    getenv('OFFICE_AI_KNOWLEDGE_TEST_USER') ?: '',
    getenv('OFFICE_AI_KNOWLEDGE_TEST_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
if ($db->query('SELECT DATABASE()')->fetchColumn() !== $name) {
    throw new RuntimeException('UNSAFE_KNOWLEDGE_TEST_DATABASE');
}
foreach (['20261207_ai_knowledge_revisions.sql','20261207_ai_knowledge_withdrawal_audit.sql'] as $file) {
    $db->exec(file_get_contents(__DIR__.'/../sql/'.$file));
}
function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS: ".$label.PHP_EOL;
}
function denied(Closure $fn, string $expected): void {
    try { $fn(); } catch (RuntimeException $e) {
        check($e->getMessage()===$expected, $expected);
        return;
    }
    throw new RuntimeException('Expected denial: '.$expected);
}
$store = new OfficeAiKnowledgeStore($db, static fn($actor,$type,$scope,$action) =>
    $type==='project' && $scope==='12' && (
        ($actor==='7' && in_array($action,['create','read','review'],true)) ||
        ($actor==='8' && in_array($action,['review','read','withdraw'],true))
    ));
$domain = 'test_'.bin2hex(random_bytes(8));
$id = $store->create('7','project','12',$domain,'Norm','2 uur','Meetstaat');
try {
    check($store->approved('7','project','12',$domain)===[], 'draft excluded');
    check($store->catalogue('7','project','12',$domain)[0]['status']==='draft','catalogue draft');
    denied(fn()=> $store->history('7','project','13',$id),'knowledge_access_denied');
    require_once __DIR__.'/../src/Documents/OfficeAiKnowledgeContext.php';
    $context = new \Brebo\Office\Documents\OfficeAiKnowledgeContext($store);
    denied(fn()=> $context->select('7','12','calculation',[$id]),'knowledge_selection_unavailable');
    denied(fn()=> $context->select('7','13','calculation',[]),'knowledge_access_denied');
    $handler=new OfficeAiKnowledgeHandler($store);
    $csrf=str_repeat('a',64);
    $post=['action'=>'approve','knowledge_id'=>$id,'revision'=>'1','csrf'=>$csrf];
    check($handler->handle('8','12',$post,str_repeat('b',64))[0]===403,'CSRF rejected');
    check($handler->handle('7','12',$post,$csrf)[0]===403,'handler self approval rejected');
    check($handler->handle('8','13',$post,$csrf)[0]===403,'handler cross project rejected');
    $html=OfficeAiKnowledgeView::forms('calculation',$csrf,['create'=>false,'review'=>false],$store->history('7','project','12',$id));
    check(!str_contains($html,'value="approve"') && !str_contains($html,'value="revise"'),'unauthorized buttons absent');
    $html=OfficeAiKnowledgeView::render([['title'=>'<script>alert(1)</script>','revision'=>1,'status'=>'draft','source_reference'=>'<img>','knowledge_id'=>$id]],'calculation','12');
    check(!str_contains($html,'<script>') && str_contains($html,'&lt;script&gt;'),'catalogue escapes HTML');
    denied(fn()=> $store->approved('9','project','12',$domain),'knowledge_access_denied');
    denied(fn()=> $store->approved('7','project','13',$domain),'knowledge_access_denied');
    denied(fn()=> $store->approve('7','project','12',$id,1),'knowledge_approval_denied');
    check($handler->handle('8','12',$post,$csrf)[0]===200,'handler independent approval');
    check(count($store->approved('7','project','12',$domain))===1,'approved knowledge visible');
    denied(fn()=> $store->approve('8','project','12',$id,1),'knowledge_approval_denied');
    check($store->revise('7','project','12',$id,1,'Norm','3 uur','Nieuwe meetstaat')===2,'new revision');
    check($store->approved('7','project','12',$domain)===[],'pending revision blocks old knowledge');
    denied(fn()=> $store->revise('7','project','12',$id,1,'Norm','4 uur','Meetstaat'),'knowledge_revision_conflict');
    $store->approve('8','project','12',$id,2);
    check($store->approved('7','project','12',$domain)[0]['content']==='3 uur','latest approved revision');
    denied(fn()=> $store->withdraw('8','project','12',$id,2,''),'knowledge_withdrawal_reason_required');
    $store->withdraw('8','project','12',$id,2,'Norm vervallen');
    check($store->approved('7','project','12',$domain)===[],'withdrawn knowledge excluded');
    $q=$db->prepare('SELECT withdrawn_by,reason FROM office_ai_knowledge_withdrawals WHERE knowledge_id=? AND revision=2');
    $q->execute([$id]);
    $audit=$q->fetch(PDO::FETCH_ASSOC);
    check($audit && $audit['withdrawn_by']==='8' && $audit['reason']==='Norm vervallen','withdrawal audit');
    $q=$db->prepare('SELECT content FROM office_ai_knowledge_revisions WHERE knowledge_id=? AND revision=1');
    $q->execute([$id]);
    check($q->fetchColumn()==='2 uur','original content preserved');
    $history=$store->history('7','project','12',$id);
    check(count($history)===2 && $history[0]['withdrawal_reason']==='Norm vervallen','history and withdrawal reason');
    check($store->catalogue('7','project','12',$domain)[0]['status']==='withdrawn','catalogue latest status');
    // More than 100 approved sources: selected knowledge must bypass catalogue pagination.
    $prefix = bin2hex(random_bytes(6));
    $fixture = $db->prepare("INSERT INTO office_ai_knowledge_revisions
        (knowledge_id,revision,scope_type,scope_id,domain_code,title,content,
         source_reference,content_sha256,authored_by,status,approved_by,approved_at)
        VALUES (?,1,'project','12','calculation','Fixture norm',?,
                'Regression fixture',?,'7','approved','8',CURRENT_TIMESTAMP(6))");
    for ($i=0; $i<101; $i++) {
        $contents = 'Fixture '.(string)$i;
        $fixture->execute([$prefix.sprintf('%020x',$i),$contents,hash('sha256',$contents)]);
    }
    $last = $prefix.sprintf('%020x',100);
    $first = $prefix.sprintf('%020x',0);
    $selected = $context->select('7','12','calculation',[$last,$first]);
    check(count($selected)===2 && $selected[0]['id']===$last
        && $selected[1]['id']===$first,'selected source after first 100 and caller order');
    denied(fn()=> $context->select('7','12','calculation',[$last,$last]),'knowledge_invalid_input');
    denied(fn()=> $context->select('7','12','construction',[$last]),'knowledge_selection_unavailable');
    denied(fn()=> $context->select('7','12','calculation',[str_repeat('f',32)]),'knowledge_selection_unavailable');

} finally {
    if (isset($prefix)) {
        $db->prepare("DELETE FROM office_ai_knowledge_revisions WHERE knowledge_id LIKE ?")->execute([$prefix.'%']);
    }
    $db->prepare('DELETE FROM office_ai_knowledge_withdrawals WHERE knowledge_id=?')->execute([$id]);
    $db->prepare('DELETE FROM office_ai_knowledge_revisions WHERE knowledge_id=?')->execute([$id]);
}
