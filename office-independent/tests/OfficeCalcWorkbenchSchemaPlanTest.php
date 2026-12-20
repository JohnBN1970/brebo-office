<?php
declare(strict_types=1);
require_once __DIR__.'/../deployment/vps/OfficeCalcWorkbenchSchemaPlan.php';
$expect=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
$reject=static function(callable $fn,string $why)use($expect):void{$failed=false;try{$fn();}catch(RuntimeException){$failed=true;}$expect($failed,$why);};
$root=dirname(__DIR__);
$commercial=OfficeCalcWorkbenchSchemaPlan::source($root,'commercial');
$structure=OfficeCalcWorkbenchSchemaPlan::source($root,'structure');
$expect($commercial['id']==='calc-commercial-20261209-v1'&&$commercial['checksum']===hash_file('sha256',$root.'/deployment/vps/sql/office-calc-commercial-20261209.sql'),'Existing commercial registry identity and checksum remain compatible');
$expect($structure['id']==='calc-structure-20261209-v1'&&$structure['checksum']===hash('sha256',file_get_contents($root.'/deployment/hostinger/sql/office-calc-version-headings.sql')."\n".file_get_contents($root.'/deployment/vps/sql/office-calc-structure-20261209.sql')),'Existing combined structure checksum remains unchanged');
$methodSource=OfficeCalcWorkbenchSchemaPlan::source($root,'commercial_method');
$expect($methodSource['id']==='calc-commercial-method-20261210-v1'
    && $methodSource['checksum']===hash_file('sha256',$root.'/deployment/vps/sql/office-calc-commercial-method-20261210.sql')
    && count($methodSource['statements'])===3,
    'Versioned commercial method migration retains reviewed SQL and explicit registry identity');
$printSource=OfficeCalcWorkbenchSchemaPlan::source($root,'print_profiles');
$expect($printSource['id']==='calc-print-profiles-20261211-v1'&&$printSource['checksum']===hash_file('sha256',$root.'/deployment/vps/sql/office-calc-print-profiles-20261211.sql')&&count($printSource['statements'])===1,'Registered print profile migration must match reviewed bytes');
$unitSource=OfficeCalcWorkbenchSchemaPlan::source($root,'unit_catalog');
$expect($unitSource['id']==='calc-unit-catalog-20261212-v1'&&$unitSource['checksum']===hash_file('sha256',$root.'/schema/office-calc-unit-catalog.sql')&&count($unitSource['statements'])===1,'Unit catalog uses the same registered SQL bytes for both installers');
$expect(in_array('OFFICE_CALC_UNIT_CATALOG_SCHEMA_VERIFIED',OfficeCalcWorkbenchSchemaPlan::FLAGS,true),'Unit schema flag is explicitly allowlisted');
$priceSource=OfficeCalcWorkbenchSchemaPlan::source($root,'price_sources');
$expect($priceSource['id']==='calc-price-sources-20261215-v1'
    && $priceSource['checksum']===hash_file('sha256',$root.'/deployment/vps/sql/office-calc-price-sources-20261215.sql')
    && count($priceSource['statements'])===1,
    'Canonical Calc price-source migration uses exact reviewed bytes and one additive statement');
$baseSchema=['tables'=>['calculation_versions'=>'InnoDB','calculation_lines'=>'InnoDB','office_operator_accounts'=>'InnoDB'],
    'columns'=>[],'indexes'=>[],'foreign_keys'=>[],'collations'=>[],'defaults'=>[],'extras'=>[],'delete_rules'=>[]];
foreach(['calculation_versions','calculation_lines','office_operator_accounts'] as $table){
    $baseSchema['columns'][$table]['id']=['type'=>'bigint unsigned','nullable'=>'NO'];
    $baseSchema['indexes'][$table.'.PRIMARY']=['unique'=>true,'columns'=>['id']];
}
$orderedSource=OfficeCalcWorkbenchSchemaPlan::source($root,'ordered_tail');
$expect($orderedSource['id']==='calc-ordered-tail-20261218-v1'&&count($orderedSource['statements'])===1
    &&$orderedSource['checksum']===hash_file('sha256',$root.'/deployment/vps/sql/office-calc-ordered-tail-20261218.sql'),'Ordered tail migration is explicitly registered and checksum-pinned');
$orderedPending=OfficeCalcWorkbenchSchemaPlan::feature($baseSchema,'ordered_tail');
$expect($orderedPending['status']==='PENDING'&&$orderedPending['actions']===['ADD_COLUMN_calculation_versions_ordered_tail_draft_json'],'Only additive version column required');
$orderedSchema=$baseSchema;$orderedSchema['columns']['calculation_versions']['ordered_tail_draft_json']=['type'=>'longtext','nullable'=>'YES'];
$expect(OfficeCalcWorkbenchSchemaPlan::feature($orderedSchema,'ordered_tail')['status']==='READY','Exact nullable column accepted');
$orderedSchema['defaults']['calculation_versions']['ordered_tail_draft_json']='{}';
$expect(OfficeCalcWorkbenchSchemaPlan::feature($orderedSchema,'ordered_tail')['status']==='BLOCKED','Unexpected default cannot enable storage');
$expect(in_array('OFFICE_CALC_ORDERED_TAIL_SCHEMA_VERIFIED',OfficeCalcWorkbenchSchemaPlan::FLAGS,true),'Dedicated schema flag');
$pending=OfficeCalcWorkbenchSchemaPlan::feature($baseSchema,'price_sources');
$expect($pending['status']==='PENDING'&&count($pending['actions'])===8,
    'Missing canonical price-source columns are explicitly pending and additive');
$readySchema=$baseSchema;
$readyTypes=['price_source_type'=>["enum('manual','article','recipe','supplier_quote')",'NO'],
    'office_source_id'=>['varchar(128)','YES'],'source_reference'=>['varchar(255)','YES'],
    'source_supplier'=>['varchar(255)','YES'],'source_unit_price'=>['decimal(19,4)','YES'],
    'source_price_date'=>['date','YES'],'source_document_id'=>['varchar(128)','YES'],'source_details'=>['text','YES']];
foreach($readyTypes as $name=>[$type,$nullable])$readySchema['columns']['calculation_lines'][$name]=['type'=>$type,'nullable'=>$nullable];
$ready=OfficeCalcWorkbenchSchemaPlan::feature($readySchema,'price_sources');
$expect($ready['status']==='READY'&&$ready['actions']===[]&&$ready['errors']===[],
    'All eight exact price-source column definitions verify ready');
$driftSchema=$readySchema;
$driftSchema['columns']['calculation_lines']['source_details']=['type'=>'varchar(255)','nullable'=>'YES'];
$drift=OfficeCalcWorkbenchSchemaPlan::feature($driftSchema,'price_sources');
$expect($drift['status']==='BLOCKED'&&in_array('COLUMN_calculation_lines_source_details',$drift['errors'],true),
    'Incompatible existing price-source column is blocked, never silently altered');
$flags=OfficeCalcWorkbenchSchemaPlan::flags("[brebo-office-test]\nenv[OFFICE_INTAKE_DB_PASSWORD] = private-fixture-secret\nenv[OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED] = \"enabled\"\n");
$expect($flags['OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED']==='enabled'&&$flags['OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED']==='unset'&&!str_contains(json_encode($flags),'private-fixture-secret'),'Only whitelisted schema flags enter the report');
$reject(fn()=>OfficeCalcWorkbenchSchemaPlan::flags("env[OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED] = enabled\nenv[OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED] = disabled"),'Duplicate pool flags cannot hide a disabled value');
$reject(fn()=>OfficeCalcWorkbenchSchemaPlan::flags("env[OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED] = \"enabled'"),'Malformed quoted flags cannot pass verification');
$single=[['unique'=>true,'columns'=>['opportunity_id']],['unique'=>true,'columns'=>['calculation_id']]];
$multi=[['unique'=>false,'columns'=>['opportunity_id']],['unique'=>true,'columns'=>['calculation_id']]];
$expect(!in_array(false,OfficeCalcWorkbenchSchemaPlan::draftIndexes($single,false),true),'Original single-draft constraint is retained');
$expect(!in_array(false,OfficeCalcWorkbenchSchemaPlan::draftIndexes($multi,true),true),'Declared multi-calc schema uses reviewed lookup and independent unique calculation identity');
$expect(OfficeCalcWorkbenchSchemaPlan::draftIndexes($multi,false)['CRM_DRAFT_UNIQUE_OPPORTUNITY']===false,'An unannounced lost uniqueness constraint remains blocked');
$expect(OfficeCalcWorkbenchSchemaPlan::draftIndexes($single,true)['CRM_DRAFT_UNIQUE_OPPORTUNITY']===false,'Multi-calc activation cannot conceal a surviving single-draft constraint');
$expect(OfficeCalcWorkbenchSchemaPlan::draftIndexes([['unique'=>false,'columns'=>['opportunity_id','calculation_id']]],true)['CRM_DRAFT_UNIQUE_CALC_ID']===false,'A composite lookup does not prove canonical identity uniqueness');
$temp=sys_get_temp_dir().'/calc-schema-source-'.bin2hex(random_bytes(6));
mkdir($temp.'/deployment/vps/sql',0700,true);
try{
    $path=$temp.'/deployment/vps/sql/office-calc-commercial-20261209.sql';
    file_put_contents($path,file_get_contents($root.'/deployment/vps/sql/office-calc-commercial-20261209.sql')."\n-- changed bytes\n");
    $reject(fn()=>OfficeCalcWorkbenchSchemaPlan::source($temp,'commercial'),'First-run migration must match reviewed bytes even before registry entry exists');
    unlink($path);symlink($root.'/deployment/vps/sql/office-calc-commercial-20261209.sql',$path);
    $reject(fn()=>OfficeCalcWorkbenchSchemaPlan::source($temp,'commercial'),'Migration source cannot escape the pinned release via symlink');
}finally{unlink($path);rmdir($temp.'/deployment/vps/sql');rmdir($temp.'/deployment/vps');rmdir($temp.'/deployment');rmdir($temp);}
echo "OFFICE_CALC_WORKBENCH_SCHEMA_PLAN=PASS\n";

// Optional real MariaDB contract: same disposable database as the central workbench fixture.
$dsn=getenv('OFFICE_CALC_SCHEMA_TEST_DSN');
if(!is_string($dsn)||$dsn===''){echo "OFFICE_CALC_WORKBENCH_SCHEMA_MARIADB=NOT_RUN\n";exit;}
if(!preg_match('/^mysql:host=127\.0\.0\.1;port=[0-9]{1,5};dbname=calc_workbench_ci;charset=utf8mb4$/D',$dsn))throw new RuntimeException('Disposable loopback fixture required');
$user=getenv('OFFICE_CALC_SCHEMA_TEST_USER')?:'root';$password=getenv('OFFICE_CALC_SCHEMA_TEST_PASSWORD')?:'';
$pdoOptions=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
$admin=new PDO(str_replace(';dbname=calc_workbench_ci','',$dsn),$user,$password,$pdoOptions);
$admin->exec('CREATE DATABASE IF NOT EXISTS calc_workbench_ci CHARACTER SET utf8mb4');
$db=new PDO($dsn,$user,$password,$pdoOptions);
$expect((int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()===0,'Schema fixture must start empty');
require_once dirname(__DIR__,2).'/scripts/deployment/office_test_calc_commercial_migration.php';
require_once dirname(__DIR__,2).'/scripts/deployment/office_test_calc_structure_migration.php';
require_once dirname(__DIR__,2).'/scripts/deployment/office_test_calc_units_migration.php';
try{
    foreach([
        'office_operator_accounts(id BIGINT UNSIGNED PRIMARY KEY)',
        'calculation_versions(id BIGINT UNSIGNED PRIMARY KEY,status VARCHAR(24),direct_cost DECIMAL(22,8))',
        'calculation_lines(id BIGINT UNSIGNED PRIMARY KEY,version_id BIGINT UNSIGNED,quantity DECIMAL(18,4),material_unit_cost DECIMAL(18,4),source_details TEXT)',
        'office_development_migrations(migration_id VARCHAR(190) PRIMARY KEY,checksum CHAR(64) NOT NULL)',
    ] as $table)$db->exec('CREATE TABLE '.$table.' ENGINE=InnoDB');
    $db->exec("INSERT INTO office_operator_accounts VALUES(1);INSERT INTO calculation_versions VALUES(77,'accepted',123.45678901),(78,'draft',0);INSERT INTO calculation_lines VALUES(88,77,3.4567,35.7142,'{\"source\":\"fictitious\"}')");
    $financial=static fn()=>[$db->query('SELECT id,status,direct_cost FROM calculation_versions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),$db->query('SELECT * FROM calculation_lines ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)];
    $before=$financial();
    $plan=OfficeCalcWorkbenchSchemaPlan::plan($db,$root);
    $expect($plan['commercial']['status']==='PENDING'&&$plan['structure']['status']==='PENDING','Read-only plan distinguishes reviewed additive changes');
    $expect((int)$db->query('SELECT COUNT(*) FROM office_development_migrations')->fetchColumn()===0&&$financial()===$before,'Planning changes neither registry nor financial data');
    foreach([1,2] as $_){officeTestMigrateCalcCommercial($db,$root);officeTestMigrateCalcStructure($db,$root);}
    $plan=OfficeCalcWorkbenchSchemaPlan::plan($db,$root);
    $expect($plan['commercial']['status']==='READY'&&$plan['structure']['status']==='READY'&&$financial()===$before,'Registered migrations are idempotent and preserve accepted quantities, prices and source JSON');
    $expect((int)$db->query('SELECT COUNT(*) FROM office_development_migrations')->fetchColumn()===2,'Only the two existing migration identities are registered');
    $db->exec('ALTER TABLE office_calc_version_headings DROP INDEX ix_calc_heading_parent');
    $plan=OfficeCalcWorkbenchSchemaPlan::plan($db,$root);
    $expect($plan['structure']['status']==='BLOCKED'&&in_array('REGISTERED_SCHEMA_DRIFT',$plan['structure']['errors'],true),'Registered but incomplete index schema must not be re-approved');
    $reject(fn()=>officeTestVerifyCalcStructureSchema($db),'Activation verification inspects the actual index');
    $db->exec('ALTER TABLE office_calc_version_headings ADD KEY ix_calc_heading_parent(version_id,parent_heading_id,sort_order,id)');
    $db->exec('ALTER TABLE office_calc_recipe_commercial_overrides DROP FOREIGN KEY fk_office_calc_commercial_override_actor');
    $reject(fn()=>officeTestMigrateCalcCommercial($db,$root),'An incompatible existing table is rejected before any DDL');
    $db->exec('ALTER TABLE office_calc_recipe_commercial_overrides ADD CONSTRAINT fk_office_calc_commercial_override_actor FOREIGN KEY(updated_by) REFERENCES office_operator_accounts(id)');
    $db->exec("INSERT INTO office_calc_version_headings(id,version_id,code_system,heading_code,title,sort_order,parent_heading_id) VALUES(1,77,'free','A','FICTIEF A',1,NULL),(2,78,'free','B','FICTIEF B',1,1)");
    $reject(fn()=>officeTestVerifyCalcStructureSchema($db),'Cross-version parent hierarchy remains blocked');
    $db->exec('DELETE FROM office_calc_version_headings');
    $db->prepare('UPDATE office_development_migrations SET checksum=? WHERE migration_id=?')->execute([str_repeat('0',64),$commercial['id']]);
    $plan=OfficeCalcWorkbenchSchemaPlan::plan($db,$root);
    $expect($plan['commercial']['status']==='BLOCKED'&&in_array('MIGRATION_CHECKSUM_CHANGED',$plan['commercial']['errors'],true),'Registry mismatch is reported without replacing evidence');
    $reject(fn()=>officeTestMigrateCalcCommercial($db,$root),'Checksum mismatch cannot be bypassed by an otherwise matching schema');
    $db->prepare('UPDATE office_development_migrations SET checksum=? WHERE migration_id=?')->execute([$commercial['checksum'],$commercial['id']]);
    $db->beginTransaction();$reject(fn()=>officeTestMigrateCalcStructure($db,$root),'DDL cannot implicitly commit a caller transaction');$expect($db->inTransaction(),'Rejected invocation preserves caller transaction');$db->rollBack();
    $expect($financial()===$before,'All rejection cases leave canonical financial evidence unchanged');
    $methodPlan=OfficeCalcWorkbenchSchemaPlan::plan($db,$root,['commercial_method']);
    $expect($methodPlan['commercial_method']['status']==='PENDING'
        && (int)$db->query('SELECT COUNT(*) FROM office_development_migrations')->fetchColumn()===2,
        'Additive margin method is initially unregistered and its plan is read-only');
    foreach ($methodSource['statements'] as $sql) $db->exec($sql);
    OfficeCalcWorkbenchSchemaPlan::verify($db,'commercial_method');
    $q=$db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)');
    $q->execute([$methodSource['id'],$methodSource['checksum']]);
    $methodPlan=OfficeCalcWorkbenchSchemaPlan::plan($db,$root,['commercial_method']);
    $expect($methodPlan['commercial_method']['status']==='READY'
        && $methodPlan['commercial_method']['registered']
        && $financial()===$before
        && (string)$db->query('SELECT commercial_method FROM calculation_versions WHERE id=77')->fetchColumn()==='tail_costs',
        'Registered new method migration preserves accepted financial rows and tail default');
    $db->exec('ALTER TABLE office_calc_line_commercial_overrides DROP FOREIGN KEY fk_calc_line_commercial_actor');
    $methodPlan=OfficeCalcWorkbenchSchemaPlan::plan($db,$root,['commercial_method']);
    $expect($methodPlan['commercial_method']['status']==='BLOCKED','Registered margin override foreign key drift is blocked');
    $db->exec('ALTER TABLE office_calc_line_commercial_overrides ADD CONSTRAINT fk_calc_line_commercial_actor FOREIGN KEY(updated_by) REFERENCES office_operator_accounts(id)');
    $printPlan=OfficeCalcWorkbenchSchemaPlan::plan($db,$root,['print_profiles']);
    $expect($printPlan['print_profiles']['status']==='PENDING'&&$financial()===$before,'Print profile planning leaves financial history untouched');
    foreach($printSource['statements'] as $sql)$db->exec($sql);
    OfficeCalcWorkbenchSchemaPlan::verify($db,'print_profiles');
    $q->execute([$printSource['id'],$printSource['checksum']]);
    foreach($printSource['statements'] as $sql)$db->exec($sql);
    $printPlan=OfficeCalcWorkbenchSchemaPlan::plan($db,$root,['print_profiles']);
    $expect($printPlan['print_profiles']['status']==='READY'&&$printPlan['print_profiles']['registered']&&$financial()===$before,'Print profile migration registered and repeatable');
    $db->exec('ALTER TABLE office_calc_print_profile_revisions DROP FOREIGN KEY fk_calc_print_profile_actor');
    $printPlan=OfficeCalcWorkbenchSchemaPlan::plan($db,$root,['print_profiles']);
    $expect($printPlan['print_profiles']['status']==='BLOCKED','Registered print profile FK drift blocked');
    $unitCount=(int)$db->query('SELECT COUNT(*) FROM office_development_migrations')->fetchColumn();
    $unitPlan=OfficeCalcWorkbenchSchemaPlan::plan($db,$root,['unit_catalog'])['unit_catalog'];
    $expect($unitPlan['status']==='PENDING'&&!$unitPlan['registered']&&$financial()===$before,'Unit plan does not create schema or change financial data');
    $expect((int)$db->query('SELECT COUNT(*) FROM office_development_migrations')->fetchColumn()===$unitCount,'Unit plan leaves registry unchanged');
    foreach($unitSource['statements'] as $sql)$db->exec($sql);
    $unitPlan=OfficeCalcWorkbenchSchemaPlan::plan($db,$root,['unit_catalog'])['unit_catalog'];
    $expect($unitPlan['status']==='REGISTER_EXISTING'&&!$unitPlan['registered'],'Existing reviewed schema is not yet a registered release');
    officeTestMigrateCalcUnits($db,$root);
    officeTestMigrateCalcUnits($db,$root);
    $unitPlan=OfficeCalcWorkbenchSchemaPlan::plan($db,$root,['unit_catalog'])['unit_catalog'];
    $expect($unitPlan['status']==='READY'&&$unitPlan['registered']&&$financial()===$before
        &&(int)$db->query('SELECT COUNT(*) FROM office_development_migrations')->fetchColumn()===$unitCount+1,'Unit migration registers once and preserves accepted financial data');
    $db->beginTransaction();$reject(fn()=>officeTestMigrateCalcUnits($db,$root),'Unit DDL cannot implicitly commit a caller transaction');$expect($db->inTransaction(),'Rejected unit migration preserves caller transaction');$db->rollBack();
    $db->prepare('UPDATE office_development_migrations SET checksum=? WHERE migration_id=?')->execute([str_repeat('0',64),$unitSource['id']]);
    $expect(OfficeCalcWorkbenchSchemaPlan::plan($db,$root,['unit_catalog'])['unit_catalog']['status']==='BLOCKED','Registered unit checksum mismatch is blocked');
    $reject(fn()=>officeTestMigrateCalcUnits($db,$root),'Shared installer also rejects unit checksum drift');
    $db->prepare('UPDATE office_development_migrations SET checksum=? WHERE migration_id=?')->execute([$unitSource['checksum'],$unitSource['id']]);
    $db->exec('ALTER TABLE office_calc_unit_revisions DROP FOREIGN KEY fk_calc_unit_revision_actor');
    $expect(OfficeCalcWorkbenchSchemaPlan::plan($db,$root,['unit_catalog'])['unit_catalog']['status']==='BLOCKED','Unit history foreign key drift cannot be reapproved');
    $reject(fn()=>officeTestMigrateCalcUnits($db,$root),'Shared installer rejects the same unit schema drift');
    $expect($financial()===$before,'Unit checks do not change financial evidence');
    echo "OFFICE_CALC_UNIT_CATALOG_VPS_PLAN_MARIADB=PASS\n";
    echo "OFFICE_CALC_WORKBENCH_SCHEMA_MARIADB=PASS\n";
}finally{
    if($db->inTransaction())$db->rollBack();
    foreach(['office_calc_unit_revisions','office_calc_print_profile_revisions','office_calc_line_commercial_overrides','office_calc_heading_line_links','office_calc_version_headings','office_calc_recipe_commercial_overrides','calculation_lines','calculation_versions','office_operator_accounts','office_development_migrations'] as $table)$db->exec('DROP TABLE IF EXISTS '.$table);
}
