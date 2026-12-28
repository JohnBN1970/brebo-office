<?php
declare(strict_types=1);
require __DIR__.'/office_test_environment.php';
[$base,$path,$config,$active]=officeTestEnvironment();
if (($argv[1]??'') !== 'OFFICE-TEST') throw new RuntimeException('EXPLICIT_TEST_MODE_REQUIRED');
$candidate=realpath($argv[2]??'');
if (!$candidate || !str_starts_with($candidate,$base.'/release-ci-') || !str_ends_with($candidate,'/private')) throw new RuntimeException('INVALID_CANDIDATE');
$db=officeTestDatabase($config);
// Calculatie uses the same registered additive installer as the other modules.
// Execute after the shared migration ledger is available below.
// Only reviewed additive DDL; production and seed data are separate paths.
$schema=$candidate.'/schema/office-project-kickstart.sql';
$sql=file_get_contents($schema);
$sql=preg_replace('/--[^\n]*/','',$sql);
$statements=array_filter(array_map('trim',explode(';',$sql)));
foreach ($statements as $statement) {
    if (!preg_match('/^CREATE TABLE IF NOT EXISTS (office_project_start_(?:dossiers|approvals|events|questions))\s*\(/D',$statement)) throw new RuntimeException('UNREVIEWED_MIGRATION');
}
$db->exec('CREATE TABLE IF NOT EXISTS office_development_migrations (migration_id VARCHAR(190) PRIMARY KEY, checksum CHAR(64) NOT NULL, applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
require_once __DIR__.'/office_test_calc_commercial_migration.php';
officeTestMigrateCalcCommercial($db,$candidate);
require_once __DIR__.'/office_test_calc_structure_migration.php';
officeTestMigrateCalcStructure($db,$candidate);
require_once __DIR__.'/office_test_calc_units_migration.php';
officeTestMigrateCalcUnits($db,$candidate);
require_once __DIR__.'/office_test_calc_ai_proposals_migration.php';
officeTestMigrateCalcAiProposals($db,$candidate);
$id='project-kickstart-v1';$hash=hash_file('sha256',$schema);
$q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');$q->execute([$id]);$existing=$q->fetchColumn();
if ($existing!==false && !hash_equals($existing,$hash)) throw new RuntimeException('MIGRATION_CHECKSUM_CHANGED');
foreach ($statements as $statement) $db->exec($statement);
$q=$db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');$q->execute([$id,$hash]);
foreach (['office_project_start_dossiers','office_project_start_approvals','office_project_start_events','office_project_start_questions'] as $table) {
    $db->query('SELECT 1 FROM `'.$table.'` LIMIT 0');
}
// OnSite rejection reasons are additive and must exist before any rejected review.
// Never create review decisions or test hours during schema installation.
$rejectionSchema=$candidate.'/src/Inzet/OfficeOnSiteRejectionReasonSchema.php';
if (!is_file($rejectionSchema)) throw new RuntimeException('ONSITE_REJECTION_SCHEMA_SOURCE_MISSING');
require_once $rejectionSchema;
$rejectionStatements=\Brebo\Office\Inzet\OfficeOnSiteRejectionReasonSchema::statements();
if (count($rejectionStatements)!==1
    || !preg_match('/^CREATE TABLE IF NOT EXISTS office_onsite_rejection_reasons\\s*\\(/D',$rejectionStatements[0])) {
    throw new RuntimeException('UNREVIEWED_ONSITE_MIGRATION');
}
$required=$db->query("SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_onsite_hours_decisions'")->fetchColumn();
if ((int)$required!==1) throw new RuntimeException('ONSITE_DECISIONS_SCHEMA_MISSING');
$existingColumns=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_onsite_rejection_reasons'
    ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
$expectedColumns=['decision_reference','reason','recorded_at'];
if ($existingColumns!==[] && $existingColumns!==$expectedColumns) {
    throw new RuntimeException('ONSITE_REJECTION_SCHEMA_MISMATCH');
}
$rejectionMigrationId='onsite-rejection-reasons-v1';
$rejectionChecksum=hash('sha256',implode(';',$rejectionStatements));
$rejectionChecksumLookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
$rejectionChecksumLookup->execute([$rejectionMigrationId]);
$previousChecksum=$rejectionChecksumLookup->fetchColumn();
if ($previousChecksum!==false && !hash_equals((string)$previousChecksum,$rejectionChecksum)) {
    throw new RuntimeException('ONSITE_MIGRATION_CHECKSUM_CHANGED');
}
foreach ($rejectionStatements as $statement) $db->exec($statement);
$verifiedColumns=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_onsite_rejection_reasons'
    ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
if ($verifiedColumns!==$expectedColumns) throw new RuntimeException('ONSITE_REJECTION_SCHEMA_UNVERIFIED');
$q=$db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');
$q->execute([$rejectionMigrationId,$rejectionChecksum]);
echo "OFFICE_TEST_ONSITE_REJECTION_SCHEMA_PASS\\n";
// Prepare the Office-test actual labour ledger, but do NOT enable cost posting.
// The rate source must be separately authorized before the feature flag is set.
$labourSchemaPath=$candidate.'/src/Inzet/OfficeApprovedLabourCostSchema.php';
if (!is_file($labourSchemaPath)) throw new RuntimeException('ACTUAL_LABOUR_SCHEMA_SOURCE_MISSING');
require_once $labourSchemaPath;
$labourStatements=\Brebo\Office\Inzet\OfficeApprovedLabourCostSchema::statements();
$labourTables=['office_inzet_actual_labour_costs','office_inzet_actual_labour_rates'];
if (count($labourStatements)!==count($labourTables)) throw new RuntimeException('UNREVIEWED_ACTUAL_LABOUR_MIGRATION');
foreach ($labourStatements as $i=>$statement) {
    if (!str_starts_with($statement,'CREATE TABLE IF NOT EXISTS '.$labourTables[$i].' (')) {
        throw new RuntimeException('UNREVIEWED_ACTUAL_LABOUR_MIGRATION');
    }
}
$parentType=$db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_inzet_approved_hours' AND COLUMN_NAME='id'")->fetchColumn();
if (!preg_match('/^bigint(?:\\([0-9]+\\))? unsigned$/D',strtolower((string)$parentType))) throw new RuntimeException('ACTUAL_LABOUR_PARENT_SCHEMA_UNVERIFIED');
$expectedLabourColumns=[
    'office_inzet_actual_labour_costs'=>['id','approved_hours_id','project_id','person_id','work_date','approved_seconds','hourly_rate_cents','amount_cents','source_sha256','recorded_at'],
    'office_inzet_actual_labour_rates'=>['id','project_id','person_id','valid_from','valid_until','hourly_rate_cents','authorized_by','authorized_at','revoked_at'],
];
$labourColumns=$db->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION");
foreach ($expectedLabourColumns as $table=>$columns) {
    $labourColumns->execute([$table]);
    $existing=$labourColumns->fetchAll(PDO::FETCH_COLUMN);
    if ($existing!==[] && $existing!==$columns) throw new RuntimeException('ACTUAL_LABOUR_SCHEMA_MISMATCH='.$table);
}
$labourMigrationId='onsite-actual-labour-ledger-v1';
$labourChecksum=hash('sha256',implode(';',$labourStatements));
$labourLookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
$labourLookup->execute([$labourMigrationId]);
$priorLabourChecksum=$labourLookup->fetchColumn();
if ($priorLabourChecksum!==false && !hash_equals((string)$priorLabourChecksum,$labourChecksum)) {
    throw new RuntimeException('ACTUAL_LABOUR_MIGRATION_CHECKSUM_CHANGED');
}
foreach ($labourStatements as $statement) $db->exec($statement);
foreach ($expectedLabourColumns as $table=>$columns) {
    $labourColumns->execute([$table]);
    if ($labourColumns->fetchAll(PDO::FETCH_COLUMN)!==$columns) throw new RuntimeException('ACTUAL_LABOUR_SCHEMA_UNVERIFIED='.$table);
}
$unique=$db->query("SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_inzet_actual_labour_costs'
    AND INDEX_NAME='uq_actual_labour_approval' AND COLUMN_NAME='approved_hours_id' AND NON_UNIQUE=0")->fetchColumn();
if ((int)$unique!==1) throw new RuntimeException('ACTUAL_LABOUR_UNIQUE_INDEX_MISSING');
$labourRecord=$db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');
$labourRecord->execute([$labourMigrationId,$labourChecksum]);
echo "OFFICE_TEST_ACTUAL_LABOUR_SCHEMA_PASS\n";
// Only add the sales PDF archive where the native sales registration already exists.
if((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_finance_sales_invoice'")->fetchColumn()===1){
    require_once $candidate.'/src/Sales/OfficeSalesIssuedDocument.php';
    $issuedSql=\Brebo\Office\Sales\OfficeSalesIssuedDocument::schema();
    if(!str_starts_with($issuedSql,'CREATE TABLE IF NOT EXISTS office_finance_sales_issued_document ('))throw new RuntimeException('UNREVIEWED_SALES_PDF_MIGRATION');
    $issuedId='sales-issued-pdf-v1';$issuedHash=hash('sha256',$issuedSql);
    $lookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');$lookup->execute([$issuedId]);$previous=$lookup->fetchColumn();
    if($previous!==false&&!hash_equals((string)$previous,$issuedHash))throw new RuntimeException('SALES_PDF_MIGRATION_CHECKSUM_CHANGED');
    $columns=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_finance_sales_issued_document' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
    $expected=['invoice_id','invoice_number','delivery_id','pdf_bytes','sha256','archived_at'];
    if($columns!==[]&&$columns!==$expected)throw new RuntimeException('SALES_PDF_SCHEMA_MISMATCH');
    $db->exec($issuedSql);
    $columns=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_finance_sales_issued_document' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
    if($columns!==$expected)throw new RuntimeException('SALES_PDF_SCHEMA_UNVERIFIED');
    $types=$db->query("SELECT COLUMN_NAME,DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_finance_sales_issued_document'")->fetchAll(PDO::FETCH_KEY_PAIR);
    if(($types['pdf_bytes']??'')!=='longblob')throw new RuntimeException('SALES_PDF_BLOB_UNVERIFIED');
    $unique=$db->query("SELECT MIN(COLUMN_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_finance_sales_issued_document' AND NON_UNIQUE=0 GROUP BY INDEX_NAME HAVING COUNT(*)=1")->fetchAll(PDO::FETCH_COLUMN);
    if(!in_array('invoice_id',$unique,true)||!in_array('delivery_id',$unique,true))throw new RuntimeException('SALES_PDF_UNIQUE_UNVERIFIED');
    $db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)')->execute([$issuedId,$issuedHash]);
    echo "OFFICE_TEST_SALES_PDF_SCHEMA_PASS\n";
}else echo "OFFICE_TEST_SALES_PDF_SCHEMA_SKIPPED_NO_SALES\n";
echo "OFFICE_TEST_ADDITIVE_MIGRATIONS_PASS\n";

// Read gate for the existing locked Calc baseline. No new or parallel budget tables.
require_once $candidate.'/src/Calculation/OfficeCalcWorkBudgetSchemaPreflight.php';
$budgetSchema=\Brebo\Office\Calculation\OfficeCalcWorkBudgetSchemaPreflight::verify($db);
if (!$budgetSchema['verified']) throw new RuntimeException('WORK_BUDGET_SCHEMA_UNVERIFIED');
echo "OFFICE_TEST_WORK_BUDGET_SCHEMA_PASS\n";

// Existing, reviewed additive v2 storage: never rewrite locked baseline rows.
$decimalFile=$candidate.'/deployment/hostinger/sql/office-calc-work-budget-decimal-quantity-v2.sql';
$decimalHash=hash_file('sha256',$decimalFile);
$decimalId='calc-work-budget-decimal-v2';
$prior=budgetMigrationChecksum($db,$decimalId);
if ($prior!==false && !hash_equals((string)$prior,$decimalHash)) throw new RuntimeException('DECIMAL_MIGRATION_CHECKSUM_CHANGED');
$expectedDecimals=['quantity_decimal'=>'decimal(18,4)','unit_cost_decimal'=>'decimal(18,4)','budget_decimal'=>'decimal(22,4)'];
$columns=$db->query("SELECT COLUMN_NAME,COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_calc_work_budget_lines'")->fetchAll(PDO::FETCH_KEY_PAIR);
$found=array_intersect_key($columns,$expectedDecimals);
if ($found===[]) {
    $decimalSql=preg_replace('/--[^\n]*/','',file_get_contents($decimalFile));
    if (trim($decimalSql)!=="ALTER TABLE office_calc_work_budget_lines\n  ADD COLUMN quantity_decimal DECIMAL(18,4) NULL AFTER quantity,\n  ADD COLUMN unit_cost_decimal DECIMAL(18,4) NULL AFTER unit_cost_cents,\n  ADD COLUMN budget_decimal DECIMAL(22,4) NULL AFTER budget_cents;") throw new RuntimeException('UNREVIEWED_DECIMAL_MIGRATION');
    $db->exec($decimalSql);
}
$columns=$db->query("SELECT COLUMN_NAME,COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_calc_work_budget_lines'")->fetchAll(PDO::FETCH_KEY_PAIR);
foreach ($expectedDecimals as $column=>$type) if (strtolower($columns[$column]??'')!==$type) throw new RuntimeException('DECIMAL_SCHEMA_UNVERIFIED='.$column);
$q=$db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');$q->execute([$decimalId,$decimalHash]);
echo "OFFICE_TEST_WORK_BUDGET_DECIMAL_SCHEMA_PASS\n";
function budgetMigrationChecksum(PDO $db,string $id): mixed {
    $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');$q->execute([$id]);return $q->fetchColumn();
}

// Code dependency gate, before activation. No connection to external Finance data.
$financeCore=$candidate.'/packages/brebo-finance-core';
if (!is_file($financeCore.'/bootstrap.php')) throw new RuntimeException('FINANCE_CORE_PACKAGE_MISSING');
putenv('OFFICE_FINANCE_CORE_ROOT='.$financeCore);
require_once $candidate.'/src/Finance/bootstrap.php';
foreach ([\Brebo\Office\Finance\OfficeFinanceApplication::class,
    \Brebo\Office\Finance\OfficeFinanceView::class,
    \Brebo\Finance\Service\PayablesWorkQueueBuilder::class] as $class) {
    if (!class_exists($class)) throw new RuntimeException('FINANCE_DEPENDENCY_CLASS_MISSING='.$class);
}
echo "OFFICE_TEST_FINANCE_DEPENDENCIES_PASS\n";

// Restore the previously installed native Finance workspace, without changing business data.
require_once $candidate.'/src/Finance/Center/Schema.php';
require_once $candidate.'/src/Sales/OfficeSalesSchema.php';
foreach (array_merge(\Brebo\Office\Finance\Center\Schema::statements(),\Brebo\Office\Sales\OfficeSalesSchema::statements()) as $ddl) {
    if (!preg_match('/^CREATE TABLE (office_finance_[a-z_]+) \(/D',$ddl,$table)) throw new RuntimeException('FINANCE_RESTORE_SCHEMA_SCOPE_INVALID');
    preg_match_all('/(?:\(|,\s*)([a-z][a-z_]+) (?:VARCHAR|BIGINT|INTEGER|MEDIUMTEXT|TEXT)/',$ddl,$fields);
    if ($fields[1]===[]) throw new RuntimeException('FINANCE_RESTORE_SCHEMA_FIELDS_MISSING');
    $db->query('SELECT `'.implode('`,`',$fields[1]).'` FROM `'.$table[1].'` WHERE 1=0');
}
$db->query('SELECT invoice_email,offer_email,billing_street,billing_postal_code,billing_city,billing_country_code FROM office_crm_relations WHERE 1=0');
echo "OFFICE_TEST_NATIVE_FINANCE_SCHEMA_PASS\n";

// Register the reviewed native purchase schema from PR #1973. Never alter existing invoice data.
$purchaseSchemaFile=$candidate.'/deployment/sql/20261118_native_purchase_invoices.sql';
if (!is_file($purchaseSchemaFile)) throw new RuntimeException('FINANCE_PURCHASE_SCHEMA_SOURCE_MISSING');
$purchaseSql=(string)file_get_contents($purchaseSchemaFile);
$purchaseSql=preg_replace('/^\\s*--[^\\n]*$/m','',$purchaseSql);
$purchaseStatements=array_values(array_filter(array_map('trim',explode(';',$purchaseSql))));
$purchaseTables=['office_finance_invoices','office_finance_invoice_lines','office_finance_invoice_events','office_finance_invoice_documents'];
if (count($purchaseStatements)!==count($purchaseTables)) throw new RuntimeException('FINANCE_PURCHASE_MIGRATION_SCOPE_INVALID');
foreach ($purchaseStatements as $i=>$statement) {
    if (!preg_match('/^CREATE TABLE IF NOT EXISTS '.preg_quote($purchaseTables[$i],'/').'\\s*\\(/D',$statement)) throw new RuntimeException('UNREVIEWED_FINANCE_PURCHASE_MIGRATION');
}
$purchaseId='finance-native-purchase-invoices-v1';
$purchaseHash=hash_file('sha256',$purchaseSchemaFile);
$purchasePrior=budgetMigrationChecksum($db,$purchaseId);
if ($purchasePrior!==false && !hash_equals((string)$purchasePrior,$purchaseHash)) throw new RuntimeException('FINANCE_PURCHASE_MIGRATION_CHECKSUM_CHANGED');
// CREATE TABLE IF NOT EXISTS cannot validate an existing table; reject partial or incompatible schemas.
$purchaseExpected=[
 'office_finance_invoices'=>['id','supplier_id','supplier_name','invoice_number','invoice_date','due_date','currency','subtotal','vat_total','total','status','created_by','created_at'],
 'office_finance_invoice_lines'=>['id','invoice_id','line_number','description','quantity','unit','unit_price','net_amount','vat_rate','vat_amount','office_project_id'],
 'office_finance_invoice_events'=>['id','invoice_id','event_type','operator_id','event_data','created_at'],
 'office_finance_invoice_documents'=>['id','invoice_id','document_id','document_reference','created_at'],
];
$purchaseColumns=$db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
foreach ($purchaseExpected as $table=>$expected) {
    $purchaseColumns->execute([$table]);
    $existing=$purchaseColumns->fetchAll(PDO::FETCH_COLUMN);
    if ($existing!==[] && $existing!==$expected) throw new RuntimeException('FINANCE_PURCHASE_SCHEMA_MISMATCH='.$table);
}
foreach ($purchaseStatements as $statement) $db->exec($statement);
foreach ($purchaseExpected as $table=>$expected) {
    $purchaseColumns->execute([$table]);
    if ($purchaseColumns->fetchAll(PDO::FETCH_COLUMN)!==$expected) throw new RuntimeException('FINANCE_PURCHASE_SCHEMA_UNVERIFIED='.$table);
}
$q=$db->prepare('INSERT IGNORE INTO office_development_migrations(migration_id,checksum) VALUES (?,?)');
$q->execute([$purchaseId,$purchaseHash]);
echo "OFFICE_TEST_FINANCE_PURCHASE_SCHEMA_PASS\\n";

// Presentation preferences reuse the existing dashboard table; no business records are changed.
require_once $candidate.'/src/Dashboard/OfficeDashboardPreferences.php';
$dashboardSql=\Brebo\Office\Dashboard\OfficeDashboardPreferences::schema();
$dashboardHash=hash('sha256',$dashboardSql);
$q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
$q->execute(['dashboard-preferences-v1']);$prior=$q->fetchColumn();
if($prior!==false&&!hash_equals((string)$prior,$dashboardHash))throw new RuntimeException('DASHBOARD_MIGRATION_CHECKSUM_CHANGED');
$db->exec($dashboardSql);
$db->query('SELECT operator_id,layout_json,updated_at FROM office_dashboard_preferences LIMIT 0');
$q=$db->prepare('INSERT IGNORE INTO office_development_migrations(migration_id,checksum) VALUES (?,?)');
$q->execute(['dashboard-preferences-v1',$dashboardHash]);
echo "DASHBOARD_PREFERENCES_SCHEMA_VERIFIED\n";

// Native WBS/RBS: additive structures only, installed exclusively in OFFICE-TEST.
require_once $candidate.'/src/Project/OfficeProjectBreakdownSchemaPreflight.php';
\Brebo\Office\Project\OfficeProjectBreakdownSchemaPreflight::assertReady($db);
$breakdownSqlFile=$candidate.'/deployment/hostinger/sql/office-project-wbs-rbs.sql';
if (!is_file($breakdownSqlFile)) throw new RuntimeException('WBS_RBS_SCHEMA_SOURCE_MISSING');
$breakdownSql=file_get_contents($breakdownSqlFile);
$breakdownStatements=array_values(array_filter(array_map('trim',explode(';',preg_replace('/--[^\n]*/','',$breakdownSql)))));
$breakdownTables=['office_project_wbs_nodes','office_project_wbs_links','office_project_rbs_categories','office_project_rbs_risk_links'];
if (count($breakdownStatements)!==count($breakdownTables)) throw new RuntimeException('UNREVIEWED_WBS_RBS_MIGRATION');
foreach ($breakdownStatements as $index=>$statement) {
    if (!str_starts_with($statement,'CREATE TABLE IF NOT EXISTS '.$breakdownTables[$index].' (')) {
        throw new RuntimeException('UNREVIEWED_WBS_RBS_TABLE');
    }
}
$breakdownMigrationId='project-wbs-rbs-v1';
$breakdownChecksum=hash_file('sha256',$breakdownSqlFile);
$breakdownLookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
$breakdownLookup->execute([$breakdownMigrationId]);
$breakdownPrior=$breakdownLookup->fetchColumn();
if ($breakdownPrior!==false && !hash_equals((string)$breakdownPrior,$breakdownChecksum)) {
    throw new RuntimeException('WBS_RBS_MIGRATION_CHECKSUM_CHANGED');
}
// Avoid a partially installed schema if a previous attempt left only some tables.
$breakdownExisting=$db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('office_project_wbs_nodes','office_project_wbs_links','office_project_rbs_categories','office_project_rbs_risk_links')")->fetchAll(PDO::FETCH_COLUMN);
if ($breakdownExisting!==[] && count($breakdownExisting)!==count($breakdownTables)) {
    throw new RuntimeException('WBS_RBS_PARTIAL_SCHEMA_REQUIRES_REVIEW');
}
foreach ($breakdownStatements as $statement) $db->exec($statement);
foreach ($breakdownTables as $table) $db->query('SELECT 1 FROM `'.$table.'` LIMIT 0');
$breakdownRecord=$db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');
$breakdownRecord->execute([$breakdownMigrationId,$breakdownChecksum]);
echo "OFFICE_TEST_WBS_RBS_SCHEMA_PASS\n";

// Deal revision review audit: additive OFFICE-TEST migration, no existing calculation data is changed.
$dealReviewSqlFile=$candidate.'/deployment/vps/sql/office-calc-deal-revision-reviews-REVIEW.sql';
if (!is_file($dealReviewSqlFile)) throw new RuntimeException('DEAL_REVIEW_SCHEMA_SOURCE_MISSING');
$dealReviewSql=file_get_contents($dealReviewSqlFile);
$dealReviewStatements=array_values(array_filter(array_map('trim',explode(';',preg_replace('/--[^\\n]*/','',$dealReviewSql)))));
if (count($dealReviewStatements)!==1 || !preg_match('/^CREATE TABLE office_calc_deal_revision_reviews\\s*\\(/D',$dealReviewStatements[0])) {
    throw new RuntimeException('UNREVIEWED_DEAL_REVIEW_MIGRATION');
}
$dealReviewMigrationId='calc-deal-revision-reviews-v1';
$dealReviewChecksum=hash_file('sha256',$dealReviewSqlFile);
$dealReviewLookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
$dealReviewLookup->execute([$dealReviewMigrationId]);
$dealReviewPrior=$dealReviewLookup->fetchColumn();
if ($dealReviewPrior!==false && !hash_equals((string)$dealReviewPrior,$dealReviewChecksum)) {
    throw new RuntimeException('DEAL_REVIEW_MIGRATION_CHECKSUM_CHANGED');
}
$dealReviewColumns=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_calc_deal_revision_reviews' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
$dealReviewExpected=['id','draft_id','deal_revision','reviewed_by','reviewed_at'];
if ($dealReviewColumns!==[] && $dealReviewColumns!==$dealReviewExpected) {
    throw new RuntimeException('DEAL_REVIEW_SCHEMA_MISMATCH');
}
if ($dealReviewColumns===[]) $db->exec($dealReviewStatements[0]);
$db->query('SELECT draft_id,deal_revision,reviewed_by,reviewed_at FROM office_calc_deal_revision_reviews LIMIT 0');
$dealReviewRecord=$db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');
$dealReviewRecord->execute([$dealReviewMigrationId,$dealReviewChecksum]);
echo "OFFICE_TEST_DEAL_REVIEW_SCHEMA_PASS\n";



$acceptanceSql=require $candidate.'/src/Crm/OfficeCommercialAcceptanceSchema.php';
$acceptanceId='crm-commercial-acceptance-v1';
$acceptanceHash=hash('sha256',$acceptanceSql);
$lookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
$lookup->execute([$acceptanceId]);
$previous=$lookup->fetchColumn();
if ($previous!==false && !hash_equals((string)$previous,$acceptanceHash)) {
    throw new RuntimeException('COMMERCIAL_ACCEPTANCE_SCHEMA_CHECKSUM_CHANGED');
}
$db->exec($acceptanceSql);
$db->query('SELECT opportunity_id,quotation_id,acceptance_kind,evidence_document_id,accepted_by_operator_id,accepted_at,contract_amount_ex_vat_cents,idempotency_key FROM office_commercial_acceptances LIMIT 0');
$dealReviewRecord->execute([$acceptanceId,$acceptanceHash]);

require_once $candidate.'/src/Crm/OfficeOrderNumbers.php';
$seriesSql=\Brebo\Office\Crm\OfficeOrderNumbers::SCHEMA;
$seriesId='crm-order-number-series-v1';
$seriesHash=hash('sha256',$seriesSql);
$lookup->execute([$seriesId]);
$previous=$lookup->fetchColumn();
if ($previous!==false && !hash_equals((string)$previous,$seriesHash)) throw new RuntimeException('ORDER_SERIES_CHECKSUM_CHANGED');
$db->exec($seriesSql);
$knownTable=$db->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
foreach (['office_calc_crm_drafts'=>'calculation_id','office_crm_direct_project_transfers'=>'project_id'] as $table=>$column) {
    $knownTable->execute([$table]);
    if (!$knownTable->fetchColumn()) continue;
    $key=$column==='project_id' ? 'direct_project_id' : 'calculation_id';
    $db->exec("INSERT INTO office_order_number_series ($key)
        SELECT DISTINCT t.$column FROM $table t LEFT JOIN office_order_number_series s ON s.$key=t.$column
        WHERE s.id IS NULL AND t.$column>0 ORDER BY t.$column ON DUPLICATE KEY UPDATE id=office_order_number_series.id");
}
$dealReviewRecord->execute([$seriesId,$seriesHash]);

require_once __DIR__.'/office_test_order_number_migration.php';
officeTestMigrateOrderNumberSeries($db);

// Add only the quotation-number register. The C/G series and the other
// financial/operational migrations remain untouched.
$quotationRegisterId='crm-order-quotation-register-v1';
$quotationRegisterSql=\Brebo\Office\Crm\OfficeOrderNumbers::QUOTATION_SCHEMA;
$quotationRegisterHash=hash('sha256',$quotationRegisterSql);
$lookup->execute([$quotationRegisterId]);
$existingQuotationRegisterHash=$lookup->fetchColumn();
if ($existingQuotationRegisterHash!==false
    && !hash_equals((string)$existingQuotationRegisterHash,$quotationRegisterHash)) {
    throw new RuntimeException('ORDER_QUOTATION_REGISTER_CHECKSUM_CHANGED');
}
$db->exec($quotationRegisterSql);
$db->query('SELECT quotation_id,quotation_version,series_id,offer_revision,calculation_version FROM office_order_quotation_numbers LIMIT 0');
$dealReviewRecord->execute([$quotationRegisterId,$quotationRegisterHash]);
echo "OFFICE_TEST_ORDER_QUOTATION_REGISTER_PASS\\n";

echo "OFFICE_TEST_ORDER_SERIES_QUOTATION_V2_PASS\\n";

// Issued quotation evidence schema: additive only, checksummed, and fail-closed.
// This runner is explicitly restricted to the isolated Office-test config above.
// Parent tables are checked before any DDL; this does not enable feature flags.
$quotationEvidenceMigrations = [
    '20261222_calendar_versions.sql' => ['office_calendar_versions','office_operator_accounts'],
    '20261201_deal_accepted_quotation_basis.sql' => [
        'office_deal_accepted_quotation_basis',
        'office_calc_crm_acceptance_transfers',
    ],
    '20261202_issued_quotation_documents.sql' => [
        'office_issued_quotation_documents',
        'office_order_quotation_numbers',
    ],
    '20261202_issued_quotation_deliveries.sql' => [
        'office_issued_quotation_deliveries',
        'office_issued_quotation_documents',
    ],
    '20261202_mail_quotation_attachment_evidence.sql' => [
        'office_mail_quotation_attachment_evidence',
        'office_mail_outbound_deliveries',
    ],
];
$tableExists = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
foreach ($quotationEvidenceMigrations as $file => [$targetTable, $parentTable]) {
    $migrationPath = $candidate.'/migrations/'.$file;
    if (!is_file($migrationPath) || is_link($migrationPath)) {
        throw new RuntimeException('QUOTATION_MIGRATION_SOURCE_MISSING='.$file);
    }
    $tableExists->execute([$parentTable]);
    if ((int)$tableExists->fetchColumn() !== 1) {
        throw new RuntimeException('QUOTATION_MIGRATION_PARENT_MISSING='.$parentTable);
    }
    $sql = file_get_contents($migrationPath);
    if (!is_string($sql)) throw new RuntimeException('QUOTATION_MIGRATION_READ_FAILED='.$file);
    $sql = preg_replace('/^--[^\\n]*\\n/m', '', $sql);
    $sql = trim($sql);
    if (!preg_match('/^CREATE TABLE IF NOT EXISTS '.preg_quote($targetTable,'/').' \\(/D', $sql)
        || !str_ends_with($sql, 'ENGINE=InnoDB;') && !str_ends_with($sql, 'ENGINE=InnoDB')) {
        throw new RuntimeException('QUOTATION_MIGRATION_SCOPE_INVALID='.$file);
    }
    $migrationId = ($targetTable==='office_calendar_versions'?'agenda-':'issued-quotation-').$file;
    $migrationHash = hash('sha256', $sql);
    $lookup->execute([$migrationId]);
    $previousHash = $lookup->fetchColumn();
    if ($previousHash !== false && !hash_equals((string)$previousHash, $migrationHash)) {
        throw new RuntimeException('QUOTATION_MIGRATION_CHECKSUM_CHANGED='.$file);
    }
    $db->exec($sql);
    $db->query('SELECT 1 FROM `'.$targetTable.'` LIMIT 0');
    $dealReviewRecord->execute([$migrationId, $migrationHash]);
    echo 'OFFICE_TEST_QUOTATION_SCHEMA_PASS='.$targetTable."\\n";
}
echo "OFFICE_TEST_ISSUED_QUOTATION_EVIDENCE_SCHEMA_PASS\\n";

// Projectmanager: register only the reviewed, additive tables.
$projectmanagerPath = $candidate.'/schema/20261206_projectmanager.sql';
$projectmanagerSql = file_get_contents($projectmanagerPath);
if ($projectmanagerSql === false) throw new RuntimeException('PROJECTMANAGER_SCHEMA_SOURCE_MISSING');
$projectmanagerTables = [
    'office_projectmanager_records',
    'office_projectmanager_history',
    'office_projectmanager_document_links',
];
$projectmanagerStatements = array_values(array_filter(array_map('trim', explode(';', $projectmanagerSql))));
if (count($projectmanagerStatements) !== count($projectmanagerTables)) {
    throw new RuntimeException('UNREVIEWED_PROJECTMANAGER_MIGRATION');
}
foreach ($projectmanagerTables as $index => $table) {
    if (!preg_match('/^CREATE TABLE IF NOT EXISTS '.preg_quote($table, '/').'\s*\(/D', $projectmanagerStatements[$index])) {
        throw new RuntimeException('UNREVIEWED_PROJECTMANAGER_MIGRATION');
    }
}
$projectmanagerId = 'projectmanager-v1';
$projectmanagerHash = hash('sha256', $projectmanagerSql);
$lookup = $db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
$lookup->execute([$projectmanagerId]);
$previous = $lookup->fetchColumn();
if ($previous !== false && !hash_equals((string)$previous, $projectmanagerHash)) {
    throw new RuntimeException('PROJECTMANAGER_MIGRATION_CHECKSUM_CHANGED');
}
foreach ($projectmanagerStatements as $statement) $db->exec($statement);
$db->query('SELECT project_id, record_type, record_key, title, payload, revision, archived_at, created_by_operator_id, updated_by_operator_id, updated_at FROM office_projectmanager_records LIMIT 0');
$db->query('SELECT record_id, project_id, revision, action, payload, operator_id FROM office_projectmanager_history LIMIT 0');
$db->query('SELECT record_id, project_id, document_id, created_by_operator_id FROM office_projectmanager_document_links LIMIT 0');
$register = $db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id, checksum) VALUES (?, ?)');
$register->execute([$projectmanagerId, $projectmanagerHash]);
echo "OFFICE_TEST_PROJECTMANAGER_SCHEMA_PASS\n";

// Building maintenance: only the reviewed, additive dossier/revision/report
// storage. This runner retains its existing shared-hosting isolation above;
// the VPS does not gain a new credential or privileged migration path here.
require_once $candidate.'/src/Maintenance/OfficeMaintenanceSchema.php';
\Brebo\Office\Maintenance\OfficeMaintenanceSchema::migrate($db);
echo "OFFICE_TEST_MAINTENANCE_SCHEMA_PASS\n";

if (($config['OFFICE_TEST_AI_KNOWLEDGE_ENABLED']??'')==='enabled'
    && ($config['OFFICE_TEST_AI_KNOWLEDGE_SCHEMA_VERIFIED']??'')==='enabled') {
    require_once $candidate.'/src/Documents/OfficeKnowledgeApprovalSchema.php';
    \Brebo\Office\Documents\OfficeKnowledgeApprovalSchema::migrate($db,true);
}

// The central report approval schema must already be present. Explicit opt-in
// only; no automatic grants or runtime feature activation from this migration.
if(($config['OFFICE_TEST_BUILDING_REPORT_APPROVAL_ENABLED']??'')==='enabled'){
    require_once $candidate.'/src/Documents/OfficeReportBuildingApprovalSchema.php';
    \Brebo\Office\Documents\OfficeReportBuildingApprovalSchema::migrate($db);
    echo "OFFICE_TEST_BUILDING_REPORT_APPROVAL_SCHEMA_PASS\n";
}
if(($config['OFFICE_TEST_BUILDING_REPORT_ISSUANCE_ENABLED']??'')==='enabled'){
    require_once $candidate.'/src/Documents/OfficeReportBuildingIssuanceSchema.php';
    \Brebo\Office\Documents\OfficeReportBuildingIssuanceSchema::migrate($db);
    echo "OFFICE_TEST_BUILDING_REPORT_ISSUANCE_SCHEMA_PASS\n";
}

if(($config['OFFICE_TEST_BUILDING_REPORT_MAIL_ENABLED']??'')==='enabled'){
    require_once $candidate.'/src/Mail/OfficeMailBuildingReportEvidence.php';
    \Brebo\Office\Mail\OfficeMailBuildingReportEvidence::migrate($db);
    echo "OFFICE_TEST_BUILDING_REPORT_MAIL_SCHEMA_PASS\n";
}

// Additive Marketing revisions use this installer and the same checksum ledger.
// The VPS deployer does not call this runner: its privileged schema gate remains.
require_once __DIR__.'/office_test_marketing_content_migration.php';
officeTestMigrateMarketingContent($db, $candidate);

// Deal-owned supplementary FR-201 fields. Applies only through this isolated shared
// Office-test installer; the VPS requires its separate approved DB preflight.
require_once __DIR__.'/office_test_deal_intake_migration.php';
officeTestMigrateDealIntake($db, $candidate);
require_once __DIR__.'/office_test_deal_customer_intake_migration.php';
officeTestMigrateDealCustomerIntake($db, $candidate);

// Stock reservations require the independently verified procurement parents.
// Install only through the existing isolated test installer after explicit approval.
if (getenv('OFFICE_TEST_STOCK_SCHEMA_INSTALL') === 'enabled') {
    require_once __DIR__.'/office_test_stock_ledger_migration.php';
    officeTestMigrateStockLedger($db, $candidate);
}
if (getenv('OFFICE_TEST_STOCK_QUARANTINE_SCHEMA_INSTALL') === 'enabled') {
    require_once __DIR__.'/office_test_stock_quarantine_migration.php';
    officeTestMigrateStockQuarantine($db,$candidate,true);
}

// Explicitly approved isolated FTD identity migration; no runtime activation.
if (getenv('OFFICE_TEST_FTD_PROJECT_MAPPING_SCHEMA_INSTALL') === 'enabled') {
    require_once __DIR__.'/office_test_ftd_project_link_migration.php';
    officeTestMigrateFtdProjectLinks($db, $candidate);
}

// Explicitly approved isolated FTD person links; no runtime activation.
if (getenv('OFFICE_TEST_FTD_PERSON_LINK_SCHEMA_INSTALL') === 'enabled') {
    require_once __DIR__.'/office_test_ftd_person_link_migration.php';
    officeTestMigrateFtdPersonLinks($db, $candidate);
}

// Internal innovation ideas are Office-owned business data, not broker/outbox records.
// Explicit isolated-schema opt-in only; no runtime feature activation is performed here.
if (getenv('OFFICE_TEST_INNOVATION_IDEAS_SCHEMA_INSTALL') === 'enabled') {
    require_once $candidate.'/src/Approval/OfficeInnovationIdeaSchema.php';
    $innovationStatements=\Brebo\Office\Approval\OfficeInnovationIdeaSchema::statements();
    $innovationTables=array_keys(\Brebo\Office\Approval\OfficeInnovationIdeaSchema::COLUMNS);
    if (count($innovationStatements)!==2 || $innovationTables!==[
        'office_innovation_ideas','office_innovation_idea_events'
    ]) throw new RuntimeException('UNREVIEWED_INNOVATION_IDEA_MIGRATION');
    foreach ($innovationStatements as $index=>$statement) {
        if (!str_starts_with($statement,'CREATE TABLE IF NOT EXISTS '.$innovationTables[$index].' (')
            || !str_ends_with($statement,'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')) {
            throw new RuntimeException('UNREVIEWED_INNOVATION_IDEA_DDL');
        }
    }
    $present=$db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME IN ('office_innovation_ideas','office_innovation_idea_events')")->fetchAll(PDO::FETCH_COLUMN);
    if ($present!==[] && count($present)!==2) throw new RuntimeException('PARTIAL_INNOVATION_IDEA_SCHEMA');
    $id=\Brebo\Office\Approval\OfficeInnovationIdeaSchema::MIGRATION;
    $checksum=hash('sha256',implode(';',$innovationStatements));
    $lookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute([$id]);$previous=$lookup->fetchColumn();
    if ($previous!==false&&!hash_equals((string)$previous,$checksum)) {
        throw new RuntimeException('INNOVATION_IDEA_MIGRATION_CHECKSUM_CHANGED');
    }
    if ($present===[] && $previous!==false) throw new RuntimeException('REGISTERED_INNOVATION_IDEA_SCHEMA_MISSING');
    if ($present!==[] && $previous===false) throw new RuntimeException('UNREGISTERED_INNOVATION_IDEA_SCHEMA');
    foreach ($innovationStatements as $statement) $db->exec($statement);
    if (!\Brebo\Office\Approval\OfficeInnovationIdeaSchema::ready($db)) {
        throw new RuntimeException('INNOVATION_IDEA_SCHEMA_UNVERIFIED');
    }
    $db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)')
        ->execute([$id,$checksum]);
    echo "OFFICE_TEST_INNOVATION_IDEA_SCHEMA_PASS\n";
}
// Private FTD source evidence: install only after explicit isolated test-DB approval.
if (getenv('OFFICE_TEST_FTD_HOURS_SNAPSHOT_SCHEMA_INSTALL') === 'enabled') {
    require_once __DIR__.'/office_test_ftd_hours_snapshot_migration.php';
    officeTestMigrateFtdHoursSnapshots($db, $candidate);
}


// Native mail receipt evidence: the existing shared-hosting test installer
// is the only shared-hosting schema route. Separate opt-in; no runtime activation.
if (getenv('OFFICE_TEST_MAIL_CRM_RECEIPT_SCHEMA_INSTALL') === 'enabled') {
    require_once __DIR__.'/office_test_mail_crm_receipt_migration.php';
    officeTestMigrateMailCrmReceipt($db,$candidate);
}


// Explicit test-only source evidence. No automatic runtime activation or permission grants.
if (getenv('OFFICE_TEST_MARKET_MONITOR_SCHEMA_INSTALL') === 'enabled') {
    require_once $candidate.'/src/Documents/OfficeMarketSchemaChain.php';
    foreach(\Brebo\Office\Documents\OfficeMarketSchemaChain::run($db,true) as $component=>$result)
        echo "OFFICE_TEST_MARKET_".$component."_SCHEMA=".$result."\n";
}

// Strategy register is an explicit test-only additive installation, not an activation.
if (getenv('OFFICE_TEST_STRATEGY_SCHEMA_INSTALL') === 'enabled') {
    require_once __DIR__.'/office_test_strategy_migration.php';
    officeTestMigrateStrategy($db,$candidate);
}

// External Calc history is explicitly test-only. Schema installation grants no import rights.
if (getenv('OFFICE_TEST_CALC_EXTERNAL_HISTORY_SCHEMA_INSTALL') === 'enabled') {
    require_once __DIR__.'/office_test_calc_external_history_migration.php';
    officeTestMigrateCalcExternalHistory($db,$candidate);
}

// Additive spatial concept revisions; no runtime feature activation and no VPS DDL.
if (getenv('OFFICE_TEST_BUILDING_MODEL_SCHEMA_INSTALL') === 'enabled') {
    require_once __DIR__.'/office_test_building_model_migration.php';
    officeTestMigrateBuildingModel($db,$candidate);
}
