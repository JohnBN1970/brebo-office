<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/office-independent/deployment/vps/OfficeCalcWorkbenchSchemaPlan.php';

/** Opt-in through the existing isolated Office-test installer only. No flags or business data. */
function officeTestMigrateCalcExternalHistory(PDO $db,string $candidate):void
{
    if (PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
        ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),
            ['u213420663_office_test','brebo_office_test','calc_workbench_ci'],true)) {
        throw new RuntimeException('CALC_EXTERNAL_HISTORY_ISOLATED_DATABASE_REQUIRED');
    }
    require_once $candidate.'/src/Calculation/OfficeCalcExternalHistoryStore.php';
    $source=OfficeCalcWorkbenchSchemaPlan::source($candidate,'external_history');
    if (!hash_equals(hash('sha256',\Brebo\Office\Calculation\OfficeCalcExternalHistoryStore::SCHEMA),$source['checksum'])) {
        throw new RuntimeException('CALC_EXTERNAL_HISTORY_SOURCE_MISMATCH');
    }
    $features=['external_labor','external_history'];$allowed=['READY','PENDING','REGISTER_EXISTING'];
    // Inspect both dependencies before any DDL. Partial schema and mismatched ledger fail closed.
    $plan=OfficeCalcWorkbenchSchemaPlan::plan($db,$candidate,$features);
    foreach ($features as $feature) if (!in_array($plan[$feature]['status'],$allowed,true)) {
        throw new RuntimeException('CALC_EXTERNAL_SCHEMA_REQUIRES_REVIEW_'.$feature);
    }
    foreach ($features as $feature) {
        $state=OfficeCalcWorkbenchSchemaPlan::plan($db,$candidate,[$feature])[$feature];
        if (!in_array($state['status'],$allowed,true)) throw new RuntimeException('CALC_EXTERNAL_SCHEMA_DRIFT_'.$feature);
        if ($state['status']!=='READY') {
            if ($state['status']==='PENDING') {
                $source=OfficeCalcWorkbenchSchemaPlan::source($candidate,$feature);
                foreach ($source['statements'] as $statement) $db->exec($statement);
            }
            OfficeCalcWorkbenchSchemaPlan::verify($db,$feature);
            $q=$db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)');
            $q->execute([$state['migration_id'],$state['checksum']]);
        }
        $after=OfficeCalcWorkbenchSchemaPlan::plan($db,$candidate,[$feature])[$feature];
        if ($after['status']!=='READY'||!$after['registered']) throw new RuntimeException('CALC_EXTERNAL_SCHEMA_POST_VERIFY_'.$feature);
    }
    echo "OFFICE_TEST_CALC_EXTERNAL_LABOR_SCHEMA_PASS\nOFFICE_TEST_CALC_EXTERNAL_HISTORY_SCHEMA_PASS\n";
}
