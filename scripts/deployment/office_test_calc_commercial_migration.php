<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/office-independent/deployment/vps/OfficeCalcWorkbenchSchemaPlan.php';

/** Called by the existing isolated installer; never reads credentials or activates a flag. */
function officeTestVerifyCalcCommercialSchema(PDO $db): void
{
    OfficeCalcWorkbenchSchemaPlan::verify($db,'commercial');
}

function officeTestMigrateCalcCommercial(PDO $db,string $candidate): void
{
    if (PHP_SAPI!=='cli' || $db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql' || $db->inTransaction()
        || !in_array($db->query('SELECT DATABASE()')->fetchColumn(),['u213420663_office_test','brebo_office_test','calc_workbench_ci'],true)) {
        throw new RuntimeException('CALC_COMMERCIAL_ISOLATED_DATABASE_REQUIRED');
    }
    $source=OfficeCalcWorkbenchSchemaPlan::source($candidate,'commercial');
    $id=$source['id'];$checksum=$source['checksum'];$statements=$source['statements'];
    $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');$q->execute([$id]);$previous=$q->fetchColumn();
    if ($previous!==false && !hash_equals((string)$previous,$checksum)) throw new RuntimeException('CALC_COMMERCIAL_MIGRATION_CHECKSUM_CHANGED');
    $plan=OfficeCalcWorkbenchSchemaPlan::feature(OfficeCalcWorkbenchSchemaPlan::metadata($db),'commercial');
    if($plan['status']==='BLOCKED')throw new RuntimeException('CALC_COMMERCIAL_EXISTING_SCHEMA_REQUIRES_REVIEW');
    if ($previous===false) {
        // DDL is additive and idempotent; accepted values and cost rows are not updated.
        foreach ($statements as $statement) $db->exec($statement);
    }
    officeTestVerifyCalcCommercialSchema($db);
    $q=$db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');$q->execute([$id,$checksum]);
    echo "OFFICE_TEST_CALC_COMMERCIAL_SCHEMA_PASS\n";
}
