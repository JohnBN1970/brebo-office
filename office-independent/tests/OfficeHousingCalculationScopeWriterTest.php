<?php
declare(strict_types=1);
require_once __DIR__.'/OfficeHousingScopeFixture.php';
require_once __DIR__.'/../src/Project/OfficeHousingCalculationLink.php';
require_once __DIR__.'/../src/Calculation/OfficeCalcTypedQuantitySource.php';
use Brebo\Office\Project\OfficeHousingCalculationScopeWriter;
use Brebo\Office\Project\OfficeHousingCalculationLink;
use Brebo\Office\Project\OfficeHousingScopeConflict;
use Brebo\Office\Project\OfficeHousingScopeAccessDenied;
use Brebo\Office\Calculation\OfficeCalcProjectScopeRepository;

$assert = static function(bool $ok, string $reason): void { if (!$ok) throw new RuntimeException($reason); };
$reject = static function(callable $fn, string $class = DomainException::class) use ($assert): void {
    try { $fn(); } catch (Throwable $error) { $assert($error instanceof $class, 'Wrong rejection: '.get_class($error)); return; }
    throw new RuntimeException('Expected rejection: '.$class);
};
putenv('OFFICE_BASE_PATH=/office-test');
foreach (['OFFICE_HOUSING_TYPE_WRITE_ENABLED','OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED','OFFICE_CALC_HOUSING_LINK_ENABLED'] as $flag) putenv($flag.'=enabled');
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
OfficeHousingScopeFixture::create($db);
$writer = new OfficeHousingCalculationScopeWriter($db);
$link = new OfficeHousingCalculationLink($db);
$access = new OfficeCalcProjectScopeRepository($db);
$financial = OfficeHousingScopeFixture::financialSnapshot($db);
$counts = static fn(): array => [(int)$db->query('SELECT COUNT(*) FROM office_project_calculation_scopes')->fetchColumn(), (int)$db->query('SELECT COUNT(*) FROM office_building_audit_events')->fetchColumn()];
$revision = $writer->revision(1,17);
$assert(preg_match('/^[a-f0-9]{64}$/D', $revision) === 1, 'Expected versioned scope state');
foreach ([18,19,20,999] as $actor) $reject(static fn() => $writer->create(1,1001,$actor,$revision), OfficeHousingScopeAccessDenied::class);
$assert($counts() === [0,0], 'Unauthorized create changed scope/audit');
$assert($access->canLaunch(17,1,9001) && !$access->canLaunch(17,1,41), 'Office and local Calc identities must never alias');
$assert(!$access->canLaunch(21,1,9001) && !$access->canLaunch(17,1,9003), 'Project manage alone or read-only Calc grant must deny');
$assert(!$access->canLaunch(17,1,9004) && !$access->canLaunch(17,1,9005), 'Cross-project/projectless identity must deny');
$ids = $writer->createMany(1,[1001,1002],17,$revision);
$assert(count($ids)===2 && $counts()===[2,2], 'Atomic preparation must create one scope and one audit event per type');
$assert(OfficeHousingScopeFixture::financialSnapshot($db)===$financial, 'Preparation must not create or alter financial/source records');
$db->prepare("INSERT INTO office_scope_quantity_lines VALUES (1,?,'Aa','Fictief kozijn','st',1.1250,123.45)")->execute([$ids[1001]]);
$financial['office_scope_quantity_lines']=$db->query('SELECT * FROM office_scope_quantity_lines')->fetchAll(PDO::FETCH_ASSOC);
$scope = $db->query('SELECT * FROM office_project_calculation_scopes WHERE housing_type_id=1001')->fetch(PDO::FETCH_ASSOC);
$assert((int)$scope['building_id']===100 && $scope['scope_kind']==='housing_type' && $scope['calc_calculation_id']===null, 'Preparation must preserve native type identity without creating a calculation');
$events = $db->query('SELECT * FROM office_building_audit_events ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$after = json_decode($events[0]['after_json'], true, 512, JSON_THROW_ON_ERROR);
$assert($events[0]['context_type']==='project' && (int)$events[0]['context_id']===1 && (int)$events[0]['operator_id']===17
    && $after['kind']==='housing_calculation_scope' && $after['scope']['housing_type_id']===1001, 'Existing building audit must retain exact actor and scoped source');
$current = $writer->revision(1,17);
$assert($current!==$revision && $writer->createMany(1,[1001,1002],17,$current)===$ids && $counts()===[2,2], 'Idempotent preparation may not duplicate scope/audit');
$reject(static fn() => $writer->create(1,1011,17,$revision), OfficeHousingScopeConflict::class);
$reject(static fn() => $writer->createMany(1,[1011,2001],17,$current));
$assert($counts()===[2,2] && $writer->revision(1,17)===$current, 'Invalid later bulk member must roll back earlier scope and audit');
foreach ([[1021],[2001],[9999],[1001,1001],['1001'],[]] as $invalid) $reject(static fn() => $writer->createMany(1,$invalid,17,$current));
$assert($counts()===[2,2], 'Invalid or inactive type changed scopes');
$db->exec("INSERT INTO office_project_calculation_scopes (project_id,building_id,housing_type_id,scope_kind,scope_label) VALUES (1,100,1001,'housing_type','Fictief dubbel')");
$duplicateId=(int)$db->lastInsertId();
$duplicateRevision=$writer->revision(1,17);
$reject(static fn() => $writer->create(1,1001,17,$duplicateRevision));
$db->prepare('DELETE FROM office_project_calculation_scopes WHERE id=?')->execute([$duplicateId]);
foreach ([[1001,41,17],[1001,9003,17],[1001,9004,17],[1001,9005,17],[1001,9001,21]] as [$type,$calc,$actor]) {
    $reject(static fn() => $link->link(1,$type,$calc,$actor,$current), OfficeHousingScopeAccessDenied::class);
}
$assert($counts()===[2,2], 'A rejected Calc identity/grant changed the audit');
$link->link(1,1001,9001,17,$current);
$assert((int)$db->query('SELECT calc_calculation_id FROM office_project_calculation_scopes WHERE housing_type_id=1001')->fetchColumn()===9001, 'Scope must store Office ID 9001, never local ID 41');
putenv('OFFICE_TEST_BUILDING_DWELLINGS_SCHEMA_VERIFIED=');
putenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED=');
$source=(new \Brebo\Office\Calculation\OfficeCalcTypedQuantitySource($db))->forProject(1,18,$ids[1001]);
$assert(count($source['lines'])===1 && $source['lines'][0]['calculation_id']===9001
    && $source['lines'][0]['quantity_per_dwelling']==='1.1250' && $source['lines'][0]['dwelling_count']===8
    && $source['lines'][0]['quantity']==='9.0000' && !str_contains(json_encode($source),'unit_price'),
    'Existing typed source adapter must retain the linked Office identity and multiply canonical per-home quantity once');
$current = $writer->revision(1,17);
$assert($counts()===[2,3], 'Link must audit exactly once');
$link->link(1,1001,9001,17,$current);
$assert($counts()===[2,3] && $writer->revision(1,17)===$current, 'Same existing link must be idempotent');
$reject(static fn() => $link->link(1,1001,9002,17,$current));
$reject(static fn() => $link->link(1,1002,9001,17,$current));
$assert($counts()===[2,3], 'Existing links must not be overwritten or shared by two scopes');
$db->exec("CREATE TRIGGER reject_housing_audit BEFORE INSERT ON office_building_audit_events BEGIN SELECT RAISE(ABORT,'fictitious audit failure'); END");
$reject(static fn() => $link->link(1,1002,9002,17,$current), PDOException::class);
$assert($db->query('SELECT calc_calculation_id FROM office_project_calculation_scopes WHERE housing_type_id=1002')->fetchColumn()===null
    && $counts()===[2,3] && !$db->inTransaction(), 'Audit failure must roll back the scope link');
$db->exec('DROP TRIGGER reject_housing_audit');
$db->exec('UPDATE office_project_housing_types SET dwelling_count=9 WHERE project_id=1 AND housing_type_id=1001');
$reject(static fn() => $writer->create(1,1011,17,$current), OfficeHousingScopeConflict::class);
$db->exec('UPDATE office_project_housing_types SET dwelling_count=8 WHERE project_id=1 AND housing_type_id=1001');
$db->exec("INSERT INTO office_building_audit_events(building_id,operator_id,event_type,context_type,context_id,before_json,after_json) VALUES(100,17,'updated','project',1,'{}','{}')");
$reject(static fn() => $writer->create(1,1011,17,$current), OfficeHousingScopeConflict::class);
$current = $writer->revision(1,17);
$db->exec("UPDATE office_project_memberships SET permission='read' WHERE project_id=1 AND operator_id='17'");
$reject(static fn() => $writer->create(1,1011,17,$current), OfficeHousingScopeAccessDenied::class);
$db->exec("UPDATE office_project_memberships SET permission='manage' WHERE project_id=1 AND operator_id='17'");
foreach (['OFFICE_HOUSING_TYPE_WRITE_ENABLED','OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED'] as $flag) {
    putenv($flag.'='); $reject(static fn() => $writer->create(1,1011,17,$current)); putenv($flag.'=enabled');
}
putenv('OFFICE_CALC_HOUSING_LINK_ENABLED=');
$reject(static fn() => $link->link(1,1002,9002,17,$current));
putenv('OFFICE_CALC_HOUSING_LINK_ENABLED=enabled');
putenv('OFFICE_BASE_PATH=/office');
$reject(static fn() => $writer->create(1,1011,17,$current));
putenv('OFFICE_BASE_PATH=/office-test');
$db->beginTransaction();
$reject(static fn() => $writer->create(1,1011,17,$current));
$assert($db->inTransaction(), 'Caller transaction must not be committed or rolled back');
$db->rollBack();
$assert(OfficeHousingScopeFixture::financialSnapshot($db)===$financial, 'Scope operations must not write finance, source quantities, Calc identities or grants');
echo "OFFICE_HOUSING_CALCULATION_SCOPE_WRITER_PASS\n";
