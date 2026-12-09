<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/office-independent/deployment/vps/OfficeCalcWorkbenchSchemaPlan.php';

/** Existing installer caller only. This helper never opens credentials or activates a flag. */
function officeTestVerifyCalcAiProposalsSchema(PDO $db): void
{
    OfficeCalcWorkbenchSchemaPlan::verify($db,'ai_proposals');
}

function officeTestMigrateCalcAiProposals(PDO $db,string $candidate): void
{
    if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
        ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['u213420663_office_test','brebo_office_test','calc_workbench_ci'],true)) {
        throw new RuntimeException('CALC_AI_PROPOSALS_ISOLATED_DATABASE_REQUIRED');
    }
    $source=OfficeCalcWorkbenchSchemaPlan::source($candidate,'ai_proposals');
    $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');$q->execute([$source['id']]);$previous=$q->fetchColumn();
    if($previous!==false&&!hash_equals((string)$previous,$source['checksum']))throw new RuntimeException('CALC_AI_PROPOSALS_MIGRATION_CHECKSUM_CHANGED');
    $plan=OfficeCalcWorkbenchSchemaPlan::feature(OfficeCalcWorkbenchSchemaPlan::metadata($db),'ai_proposals');
    // Both tables must be absent, or already exactly compatible. No ALTER,
    // historical-event replacement or guessed conversion of an experimental store.
    if($plan['status']==='BLOCKED')throw new RuntimeException('CALC_AI_PROPOSALS_EXISTING_SCHEMA_REQUIRES_REVIEW');
    if($previous===false)foreach($source['statements'] as $statement)$db->exec($statement);
    officeTestVerifyCalcAiProposalsSchema($db);
    $q=$db->prepare('INSERT IGNORE INTO office_development_migrations(migration_id,checksum) VALUES(?,?)');
    $q->execute([$source['id'],$source['checksum']]);
    echo "OFFICE_TEST_CALC_AI_PROPOSALS_SCHEMA_PASS\n";
}
