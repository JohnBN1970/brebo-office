<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcTypedQuantitySource.php';
use Brebo\Office\Calculation\OfficeCalcTypedQuantitySource;

$assert = static function(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$deny = static function(callable $fn) use ($assert): void { try { $fn(); } catch (DomainException) { return; } $assert(false, 'Expected scope access denial'); };
foreach (['OFFICE_CALC_BUILDING_CONTEXT_ENABLED', 'OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED', 'OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED',
    'OFFICE_TEST_BUILDING_DWELLINGS_SCHEMA_VERIFIED', 'OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=enabled');
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schemas = [
    'office_operator_accounts (id INTEGER, active INTEGER, can_edit_crm INTEGER)',
    'office_crm_opportunities (id INTEGER, revision INTEGER, stage TEXT, status TEXT)',
    'office_calc_crm_drafts (id INTEGER, opportunity_id INTEGER, crm_revision INTEGER, project_id INTEGER)',
    'office_buildings (id INTEGER, building_name TEXT, active INTEGER)',
    'office_housing_types (id INTEGER, building_id INTEGER, code TEXT, name TEXT)',
    'office_crm_leads (id INTEGER, converted_opportunity_id INTEGER, building_id INTEGER)',
    'office_crm_deal_buildings (opportunity_id INTEGER, building_id INTEGER)',
    'office_building_elements (id INTEGER, building_id INTEGER, housing_type_id INTEGER, classification_code TEXT, element_code TEXT, description TEXT, unit TEXT, quantity TEXT, source_kind TEXT, source_reference TEXT, revision INTEGER)',
    'office_building_register_grants (building_id INTEGER, operator_id INTEGER)',
    'office_building_dwellings (id INTEGER, building_id INTEGER, housing_type_id INTEGER, dwelling_code TEXT, house_number TEXT, floor_label TEXT, active INTEGER)',
    'office_projects (id INTEGER)',
    'office_project_memberships (project_id INTEGER, operator_id INTEGER, permission TEXT)',
    'office_project_buildings (project_id INTEGER, building_id INTEGER)',
    'office_project_housing_types (project_id INTEGER, building_id INTEGER, housing_type_id INTEGER, dwelling_count INTEGER)',
    'office_project_calculation_scopes (id INTEGER, project_id INTEGER, building_id INTEGER, housing_type_id INTEGER, scope_kind TEXT, calc_calculation_id INTEGER)',
    'office_scope_quantity_lines (id INTEGER, scope_id INTEGER, line_code TEXT, description TEXT, unit TEXT, quantity_per_dwelling TEXT, unit_price_ex_vat TEXT)',
];
foreach ($schemas as $schema) $db->exec('CREATE TABLE '.$schema);
$db->exec("INSERT INTO office_operator_accounts VALUES (1,1,1),(2,1,0),(3,0,1),(4,1,1)");
$db->exec("INSERT INTO office_crm_opportunities VALUES (10,1,'proposal','open'),(20,1,'proposal','open'),(30,1,'proposal','open')");
$db->exec('INSERT INTO office_calc_crm_drafts VALUES (1,10,1,NULL),(2,20,1,NULL),(3,30,1,NULL),(4,10,1,1)');
$db->exec("INSERT INTO office_buildings VALUES (100,'Blok A',1),(101,'Blok B',1),(200,'Andere klant',1)");
$db->exec("INSERT INTO office_housing_types VALUES (1001,100,'A','Type A'),(1002,100,'B','Type B'),(1011,101,'A','Type A'),(2001,200,'X','Ander type')");
$db->exec('INSERT INTO office_crm_leads VALUES (1,10,100),(2,20,200),(3,30,100),(4,30,101)');
$db->exec('INSERT INTO office_crm_deal_buildings VALUES (10,100),(10,101),(20,200),(30,100)');
$db->exec("INSERT INTO office_building_elements VALUES
    (1000,100,1001,'31','Aa','Kozijnen','st','36.0000','drawing','Kozijnstaat R3',3),
    (1001,100,NULL,'31','Totaal','Omtrek','m','2262.1200','measurement','Meetstaat',1),
    (1002,101,1011,'31','Aa','Kozijnen','st','12.0000','manual',NULL,1),
    (1009,100,2001,'31','FOUT','Type ander gebouw','st','99','manual',NULL,1),
    (2000,200,2001,'31','SECRET','Andere klant','st','999','manual',NULL,1)");
$db->exec('INSERT INTO office_building_register_grants VALUES (100,1),(100,2),(200,4)');
$db->exec("INSERT INTO office_building_dwellings VALUES
    (1,100,1001,'A01','1','0',1),(2,100,1001,'A02','2','0',1),(3,100,1002,'B01','3','0',0),
    (4,100,NULL,'N01','4','0',1),(5,101,1011,'B01','1','0',1),(6,200,2001,'X01','1','0',1)");
$db->exec('INSERT INTO office_projects VALUES (1),(2)');
$db->exec("INSERT INTO office_project_memberships VALUES (1,1,'manage'),(1,2,'read'),(1,3,'manage'),(2,4,'manage')");
$db->exec('INSERT INTO office_project_buildings VALUES (1,100),(2,200)');
$db->exec('INSERT INTO office_project_housing_types VALUES (1,100,1001,8),(1,100,1002,0),(2,200,2001,99)');
$db->exec("INSERT INTO office_project_calculation_scopes VALUES
    (1,1,100,1001,'housing_type',10001),(2,1,100,1002,'housing_type',NULL),(3,2,200,2001,'housing_type',20001),
    (4,1,200,2001,'housing_type',NULL)");
$db->exec("INSERT INTO office_scope_quantity_lines VALUES
    (1,1,'Aa','Kozijnen','st','1.1250','SECRET_PRICE'),(2,2,'Ab','Nog geen woningen','st','2.0000','SECRET_PRICE'),
    (3,3,'SECRET','Andere klant','st','9','SECRET_PRICE'),(4,4,'INVALID','Ongeldige scope','st','8','SECRET_PRICE')");
$rights = static fn(PDO $db, int $actor, int $deal): bool => $actor === 1 && in_array($deal, [10,30], true);
$source = new OfficeCalcTypedQuantitySource($db);
$changes = (int)$db->query('SELECT total_changes()')->fetchColumn();
$draft = $source->forDraft(1, 1, $rights);
$assert(count($draft['buildings']) === 2 && count($draft['lines']) === 3, 'Linked building isolation and malformed-type exclusion');
$assert($draft['lines'][0]['quantity'] === '36.0000' && $draft['lines'][0]['basis'] === 'scope_total'
    && $draft['lines'][0]['quantity_per_dwelling'] === null, 'Aggregate total must not multiply by homes');
$assert($draft['buildings'][0]['concrete_dwelling_count'] === 3 && $draft['buildings'][0]['untyped_dwelling_count'] === 1
    && $draft['buildings'][0]['housing_types'][0]['concrete_dwelling_count'] === 2
    && $draft['buildings'][0]['housing_types'][1]['concrete_dwelling_count'] === 0, 'Concrete active homes counted by canonical type');
$assert($draft['buildings'][1]['count_status'] === 'not_authorized' && $draft['buildings'][1]['concrete_dwelling_count'] === null
    && $draft['buildings'][1]['dwellings'] === [], 'Lack of register grant is not zero and leaks no dwellings');
$assert(count($source->forDraft(3, 1, $rights)['lines']) === 0, 'Conflicting lead identities fail closed');
$deny(static fn() => $source->forDraft(2, 1, $rights));
$deny(static fn() => $source->forDraft(1, 4, $rights));
$deny(static fn() => $source->forDraft(1, 3, static fn() => true));
$deny(static fn() => $source->forDraft(4, 1, $rights));
$project = $source->forProject(1, 2);
$assert(count($project['lines']) === 2 && $project['lines'][0]['quantity_per_dwelling'] === '1.1250'
    && $project['lines'][0]['dwelling_count'] === 8 && $project['lines'][0]['quantity'] === '9.0000'
    && $project['lines'][0]['calculation_id'] === 10001, 'Native per-home scope multiplies once and retains linked calc identity');
$assert($project['lines'][1]['quantity'] === '0.0000' && $project['buildings'][0]['concrete_dwelling_count'] === 3,
    'Declared project count remains distinct from building register, including zero');
$assert(!str_contains(json_encode($project), 'SECRET') && !str_contains(json_encode($project), 'unit_price'), 'No finance/source leakage');
$deny(static fn() => $source->forProject(2, 2));
$deny(static fn() => $source->forProject(1, 3));
$deny(static fn() => $source->forProject(1, 4));
$assert((int)$db->query('SELECT total_changes()')->fetchColumn() === $changes, 'All source reads must be mutation-free');
$db->exec('UPDATE office_project_housing_types SET dwelling_count=9 WHERE project_id=1 AND housing_type_id=1001');
$changed = $source->forProject(1, 2);
$assert($changed['lines'][0]['quantity'] === '10.1250' && $changed['source_hash'] !== $project['source_hash'], 'Canonical count change changes source fingerprint and exact result');
$db->exec("INSERT INTO office_project_calculation_scopes VALUES (5,1,100,1001,'housing_type',10002)");
$db->exec("INSERT INTO office_scope_quantity_lines VALUES (5,5,'Aa','Alternatieve calculatie','st','2','SECRET_PRICE')");
$deny(static fn() => $source->forProject(1, 2));
$selected = $source->forProject(1, 2, 1);
$assert(count($selected['lines']) === 1 && $selected['lines'][0]['quantity'] === '10.1250', 'Select a canonical scope instead of adding alternatives twice');
$deny(static fn() => $source->forProject(1, 2, 3));
putenv('OFFICE_TEST_BUILDING_DWELLINGS_SCHEMA_VERIFIED=');
$unavailable = $source->forDraft(1, 1, $rights);
$assert($unavailable['buildings'][0]['concrete_dwelling_count'] === null && $unavailable['buildings'][0]['count_status'] === 'unavailable', 'Unverified schema cannot invent dwelling count');
echo "OFFICE_CALC_TYPED_QUANTITY_SOURCE_PASS\n";
