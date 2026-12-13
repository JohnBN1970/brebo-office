<?php
declare(strict_types=1);

/** Additive test-only schema; does not activate a route or set runtime flags. */
function officeTestMigrateDealCustomerIntake(PDO $db,string $candidate): void
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
        || !in_array((string)$db->query('SELECT DATABASE()')->fetchColumn(),['u213420663_office_test','office_deal_intake_ci'],true)) {
        throw new RuntimeException('DEAL_CUSTOMER_INTAKE_MIGRATION_ENVIRONMENT_DENIED');
    }
    $source=$candidate.'/deployment/sql/office-crm-deal-customer-intake.sql';
    if (!is_file($source)||is_link($source)) throw new RuntimeException('DEAL_CUSTOMER_INTAKE_MIGRATION_SOURCE_MISSING');
    $sql=file_get_contents($source);
    if (!is_string($sql)||substr_count($sql,';')!==1||!str_starts_with(trim($sql),'CREATE TABLE IF NOT EXISTS office_crm_deal_customer_intake (')
        ||!str_ends_with(trim($sql),') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;')) throw new RuntimeException('DEAL_CUSTOMER_INTAKE_UNREVIEWED_DDL');
    $parent=$db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_crm_opportunities' AND COLUMN_NAME='id'")->fetchColumn();
    if (strtolower((string)$parent)!=='bigint unsigned') throw new RuntimeException('DEAL_CUSTOMER_INTAKE_PARENT_UNVERIFIED');
    $id='crm-deal-customer-intake-v1';$checksum=hash('sha256',$sql);
    $lookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute([$id]);$previous=$lookup->fetchColumn();
    $existing=(int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_crm_deal_customer_intake'")->fetchColumn();
    if ($previous===false&&$existing!==0) throw new RuntimeException('DEAL_CUSTOMER_INTAKE_UNREGISTERED_SCHEMA_REVIEW_REQUIRED');
    if ($previous!==false&&(!hash_equals((string)$previous,$checksum)||$existing!==1)) throw new RuntimeException('DEAL_CUSTOMER_INTAKE_MIGRATION_REVIEW_REQUIRED');
    if ($previous===false) $db->exec($sql);
    $expected=['id','opportunity_id','relation_id','contact_id','email_hash','invitation_hash','session_hash','scope_revision','deal_revision','categories_json','questions_json','draft_json','draft_revision','issued_by','issued_at','expires_at','token_used_at','submitted_at','revoked_at','revoked_by','reviewed_at','reviewed_by','review_decision','review_reason','accepted_keys_json','accepted_intake_revision'];
    $actual=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_crm_deal_customer_intake' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
    if ($actual!==$expected) throw new RuntimeException('DEAL_CUSTOMER_INTAKE_COLUMNS_UNVERIFIED');
    $q=$db->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_crm_deal_customer_intake' AND INDEX_NAME=? AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX");
    foreach (['uq_deal_customer_invitation_hash'=>'invitation_hash','uq_deal_customer_session_hash'=>'session_hash'] as $name=>$column) {
        $q->execute([$name]);
        if ($q->fetchAll(PDO::FETCH_COLUMN)!==[$column]) throw new RuntimeException('DEAL_CUSTOMER_INTAKE_UNIQUE_INDEX_UNVERIFIED');
    }
    $fk=$db->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_crm_deal_customer_intake' AND COLUMN_NAME='opportunity_id' AND REFERENCED_TABLE_NAME='office_crm_opportunities' AND REFERENCED_COLUMN_NAME='id'")->fetchColumn();
    if ((int)$fk!==1) throw new RuntimeException('DEAL_CUSTOMER_INTAKE_PARENT_FK_UNVERIFIED');
    $db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)')->execute([$id,$checksum]);
    echo "OFFICE_TEST_DEAL_CUSTOMER_INTAKE_SCHEMA_PASS\n";
}
