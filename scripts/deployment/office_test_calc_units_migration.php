<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/office-independent/deployment/vps/OfficeCalcWorkbenchSchemaPlan.php';

/** Existing additive installer only. Same reviewed registry/schema contract as VPS. */
function officeTestMigrateCalcUnits(PDO $db,string $candidate):void
{
    if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
        ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['u213420663_office_test','brebo_office_test','calc_workbench_ci'],true))
        throw new RuntimeException('CALC_UNITS_ISOLATED_DATABASE_REQUIRED');
    $source=OfficeCalcWorkbenchSchemaPlan::source($candidate,'unit_catalog');
    $state=OfficeCalcWorkbenchSchemaPlan::plan($db,$candidate,['unit_catalog'])['unit_catalog'];
    if(!in_array($state['status'],['READY','PENDING','REGISTER_EXISTING'],true))
        throw new RuntimeException('CALC_UNITS_SCHEMA_REQUIRES_REVIEW');
    if($state['status']==='PENDING'){
        foreach($source['statements'] as $sql)$db->exec($sql);
    }
    OfficeCalcWorkbenchSchemaPlan::verify($db,'unit_catalog');
    if(!$state['registered']){
        $q=$db->prepare('INSERT IGNORE INTO office_development_migrations(migration_id,checksum) VALUES(?,?)');
        $q->execute([$source['id'],$source['checksum']]);
    }
    $after=OfficeCalcWorkbenchSchemaPlan::plan($db,$candidate,['unit_catalog'])['unit_catalog'];
    if($after['status']!=='READY'||!$after['registered'])
        throw new RuntimeException('CALC_UNITS_POST_INSTALL_VERIFICATION_FAILED');
    echo "OFFICE_TEST_CALC_UNIT_CATALOG_SCHEMA_PASS\n";
}
