<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Documents/OfficeAiKnowledgeStore.php';
use Brebo\Office\Documents\OfficeAiKnowledgeStore;

$dsn=getenv('OFFICE_AI_KNOWLEDGE_CI_DSN');
if (!is_string($dsn)||!preg_match('/^mysql:host=127\.0\.0\.1;port=(?:3306|33306);dbname=calc_ai_knowledge_ci(?:;charset=utf8mb4)?$/D',$dsn)) {
    throw new RuntimeException('An explicit disposable localhost calc_ai_knowledge_ci database is required.');
}
$connect=static fn():PDO=>new PDO($dsn,getenv('OFFICE_AI_KNOWLEDGE_CI_USER')?:'root',getenv('OFFICE_AI_KNOWLEDGE_CI_PASSWORD')?:'',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$a=$connect();$b=$connect();
$a->exec((string)file_get_contents(__DIR__.'/../sql/20261207_ai_knowledge_revisions.sql'));
$a->exec((string)file_get_contents(__DIR__.'/../sql/20261207_ai_knowledge_withdrawal_audit.sql'));
$a->exec('DELETE FROM office_ai_knowledge_withdrawals');$a->exec('DELETE FROM office_ai_knowledge_revisions');
$id=str_repeat('c',32);$content='Fictieve goedgekeurde norm';
$insert=$a->prepare("INSERT INTO office_ai_knowledge_revisions(knowledge_id,revision,scope_type,scope_id,domain_code,title,content,source_reference,content_sha256,authored_by,status,approved_by,approved_at) VALUES(?,1,'project','31','calculation','Fictieve norm',?,'Fictieve bron',?,'8','approved','7','2026-01-02 10:00:00')");
$insert->execute([$id,$content,hash('sha256',$content)]);
$auth=static fn(string $actor,string $type,string $scope,string $action):bool=>$actor==='7'&&$type==='project'&&$scope==='31'&&$action==='read';
$store=new OfficeAiKnowledgeStore($a,$auth);
$expectUnavailable=static function(callable $read):void {
    try { $read(); } catch (RuntimeException $error) {if(in_array($error->getMessage(),['knowledge_selection_unavailable','knowledge_revision_conflict'],true))return;throw $error;}
    throw new RuntimeException('A stale approved knowledge revision was accepted.');
};
try {
    $a->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$a->beginTransaction();
    if (count($store->approvedSelected('7','project','31','calculation',[$id]))!==1) throw new RuntimeException('Missing initial knowledge');
    $b->prepare("UPDATE office_ai_knowledge_revisions SET status='withdrawn' WHERE knowledge_id=? AND revision=1")->execute([$id]);
    if (count($store->approvedSelected('7','project','31','calculation',[$id]))!==1) throw new RuntimeException('Fixture failed to establish an old RR snapshot');
    $expectUnavailable(fn()=>$store->approvedSelected('7','project','31','calculation',[$id],true));
    $a->rollBack();

    $b->prepare("UPDATE office_ai_knowledge_revisions SET status='approved' WHERE knowledge_id=? AND revision=1")->execute([$id]);
    $a->beginTransaction();$store->approvedSelected('7','project','31','calculation',[$id]);
    $b->prepare("INSERT INTO office_ai_knowledge_revisions(knowledge_id,revision,scope_type,scope_id,domain_code,title,content,source_reference,content_sha256,authored_by,status) VALUES(?,2,'project','31','calculation','Nieuwe fictieve norm',?,'Nieuwe fictieve bron',?,'8','draft')")
        ->execute([$id,$content,hash('sha256',$content)]);
    $expectUnavailable(fn()=>$store->approvedSelected('7','project','31','calculation',[$id],true));
    $a->rollBack();

    $b->prepare("UPDATE office_ai_knowledge_revisions SET status='approved',approved_by='7',approved_at='2026-01-03 10:00:00' WHERE knowledge_id=? AND revision=2")->execute([$id]);
    $a->beginTransaction();$rows=$store->approvedSelected('7','project','31','calculation',[$id],true);
    if (count($rows)!==1 || (int)$rows[0]['revision']!==2) throw new RuntimeException('Current approved revision missing');
    $a->rollBack();
    echo "OfficeCalcAiKnowledgeConcurrencyMariaDbTest PASS\n";
} finally {
    if ($a->inTransaction()) $a->rollBack();
    if ($b->inTransaction()) $b->rollBack();
}
