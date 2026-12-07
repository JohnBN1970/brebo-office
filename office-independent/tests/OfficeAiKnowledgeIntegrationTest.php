<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Documents/OfficeAiKnowledgeStore.php';
use Brebo\Office\Documents\OfficeAiKnowledgeStore;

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
    denied(fn()=> $store->approved('9','project','12',$domain),'knowledge_access_denied');
    denied(fn()=> $store->approved('7','project','13',$domain),'knowledge_access_denied');
    denied(fn()=> $store->approve('7','project','12',$id,1),'knowledge_approval_denied');
    $store->approve('8','project','12',$id,1);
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
} finally {
    $db->prepare('DELETE FROM office_ai_knowledge_withdrawals WHERE knowledge_id=?')->execute([$id]);
    $db->prepare('DELETE FROM office_ai_knowledge_revisions WHERE knowledge_id=?')->execute([$id]);
}
