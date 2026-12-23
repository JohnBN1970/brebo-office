<?php
declare(strict_types=1);

/** Opt-in shared Office-test migration, never a VPS activation or production installer. */
function officeTestMigrateStockLedger(PDO $db,string $candidate): void
{
    if (PHP_SAPI!=='cli' || $db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql' || $db->inTransaction()
        || !in_array($db->query('SELECT DATABASE()')->fetchColumn(),['u213420663_office_test','office_stock_ledger_ci'],true)) {
        throw new RuntimeException('STOCK_LEDGER_ISOLATED_DATABASE_REQUIRED');
    }
    $quarantineLookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $quarantineLookup->execute(['stock-quarantine-20261223-v1']);
    $quarantineInstalled=$quarantineLookup->fetchColumn()!==false;
    $expected=[
        'office_stock_locations'=>['id','code','name','active','created_by','created_at'],
        'office_stock_positions'=>array_merge(
            ['id','location_id','catalogue_article_id','article_key','article_code','specification','unit','physical_milli','reserved_milli'],
            $quarantineInstalled?['quarantined_milli']:[],
            ['revision','created_by','created_at']
        ),
        'office_stock_reservations'=>['position_id','baseline_line_id','project_id','held_milli','issued_milli'],
        'office_stock_events'=>['id','position_id','baseline_line_id','project_id','actor_id','event_type','request_key','request_sha256','reason','result_json','created_at'],
        'office_stock_procurement_actions'=>['request_key','request_sha256','project_id','baseline_line_id','actor_id','order_id','result_json','created_at'],
        'office_stock_receipt_allocations'=>['receipt_id','position_id','baseline_line_id','project_id','received_milli','held_milli','issued_milli','released_milli','returned_milli'],
        'office_stock_policies'=>['position_id','mode','min_milli','max_milli','revision','updated_by','updated_at'],
        'office_stock_settings_events'=>['id','actor_id','subject_type','subject_id','before_json','after_json','reason','created_at'],
        'office_stock_purchase_approvals'=>['order_id','order_sha256','approved_by','reason','approved_at','issued_by','issue_evidence','issued_at'],
        'office_stock_material_plan_assignments'=>['baseline_line_id','project_id','activity_id','activity_revision','revision','updated_by','updated_at'],
        'office_stock_material_plan_events'=>['id','baseline_line_id','project_id','actor_id','revision','before_json','after_json','reason','created_at'],
        'office_stock_delivery_confirmations'=>['id','order_line_id','order_sha256','revision','open_milli','expected_on','evidence','actor_id','created_at'],
    ];
    $dependencies=[
        'office_calc_work_budget_lines'=>['id','baseline_id','cost_type','quantity'],
        'office_calc_work_budget_baselines'=>['id','acceptance_transfer_id','locked_at','version_number'],
        'office_calc_crm_acceptance_transfers'=>['id','office_project_id'],
        'office_work_budget_material_identity'=>['baseline_line_id','article_code','specification','unit'],
        'office_work_budget_purchase_orders'=>['id','project_id','status'],
        'office_work_budget_purchase_order_lines'=>['id','order_id','baseline_line_id','quantity_milli'],
        'office_work_budget_receipts'=>['id','order_line_id','quantity_milli','receipt_key'],
        'office_project_plan_activities'=>['id','project_id','wbs_node_id','starts_at','ends_at','status','revision'],
        'office_development_migrations'=>['migration_id','checksum'],
    ];
    $engine=$db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $columns=$db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    foreach ($dependencies as $table=>$names) {
        $engine->execute([$table]);$actualEngine=$engine->fetchColumn();
        $columns->execute([$table]);$actual=$columns->fetchAll(PDO::FETCH_COLUMN);
        if (strcasecmp((string)$actualEngine,'InnoDB')!==0 || array_diff($names,$actual)!==[]) {
            throw new RuntimeException('STOCK_LEDGER_DEPENDENCY_UNVERIFIED='.$table);
        }
    }
    $parent=$db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='office_calc_work_budget_lines' AND COLUMN_NAME='id'")->fetchColumn();
    if (!preg_match('/^bigint(?:\([0-9]+\))? unsigned$/D',strtolower((string)$parent))) {
        throw new RuntimeException('STOCK_LEDGER_PARENT_TYPE_UNVERIFIED');
    }
    $path=$candidate.'/schema/office-stock-ledger.sql';
    if (!is_file($path)||is_link($path)) throw new RuntimeException('STOCK_LEDGER_SCHEMA_SOURCE_MISSING');
    $sql=file_get_contents($path);
    if (!is_string($sql)) throw new RuntimeException('STOCK_LEDGER_SCHEMA_SOURCE_INVALID');
    $statements=array_values(array_filter(array_map('trim',explode(';',$sql))));
    if (count($statements)!==count($expected) || substr_count($sql,';')!==count($expected)) {
        throw new RuntimeException('STOCK_LEDGER_UNREVIEWED_MIGRATION');
    }
    foreach (array_keys($expected) as $i=>$table) {
        if (!str_starts_with($statements[$i],'CREATE TABLE IF NOT EXISTS '.$table.' (')
            || !str_ends_with($statements[$i],') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')) {
            throw new RuntimeException('STOCK_LEDGER_UNREVIEWED_DDL='.$table);
        }
    }
    $id='stock-ledger-20261212-v1';$checksum=hash('sha256',$sql);
    $lookup=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute([$id]);$previous=$lookup->fetchColumn();
    if ($previous!==false&&!hash_equals((string)$previous,$checksum)) throw new RuntimeException('STOCK_LEDGER_CHECKSUM_CHANGED');
    $present=[];
    foreach ($expected as $table=>$names) {
        $engine->execute([$table]);$actualEngine=$engine->fetchColumn();
        if ($actualEngine===false) continue;
        $present[]=$table;
        $columns->execute([$table]);$actual=$columns->fetchAll(PDO::FETCH_COLUMN);
        if (strcasecmp((string)$actualEngine,'InnoDB')!==0||$actual!==$names) {
            throw new RuntimeException('STOCK_LEDGER_EXISTING_SCHEMA_UNVERIFIED='.$table);
        }
    }
    if (($previous===false&&$present!==[])||($previous!==false&&count($present)!==count($expected))) {
        throw new RuntimeException('STOCK_LEDGER_PARTIAL_OR_UNREGISTERED_SCHEMA_REVIEW_REQUIRED');
    }
    if ($previous===false) foreach ($statements as $statement) $db->exec($statement);
    foreach ($expected as $table=>$names) {
        $engine->execute([$table]);$actualEngine=$engine->fetchColumn();
        $columns->execute([$table]);
        if (strcasecmp((string)$actualEngine,'InnoDB')!==0||$columns->fetchAll(PDO::FETCH_COLUMN)!==$names) {
            throw new RuntimeException('STOCK_LEDGER_SCHEMA_UNVERIFIED='.$table);
        }
    }
    $indexes=[
        ['office_stock_locations','uq_stock_location_code',['code']],
        ['office_stock_positions','uq_stock_position_identity',['location_id','article_key']],
        ['office_stock_positions','uq_stock_position_catalogue',['location_id','catalogue_article_id']],
        ['office_stock_reservations','PRIMARY',['position_id','baseline_line_id']],
        ['office_stock_events','uq_stock_event_request',['request_key']],
        ['office_stock_procurement_actions','PRIMARY',['request_key']],
        ['office_stock_procurement_actions','uq_stock_procurement_order',['order_id']],
        ['office_stock_receipt_allocations','PRIMARY',['receipt_id']],
        ['office_stock_policies','PRIMARY',['position_id']],
        ['office_stock_purchase_approvals','PRIMARY',['order_id']],
        ['office_stock_material_plan_assignments','PRIMARY',['baseline_line_id']],
        ['office_stock_material_plan_events','uq_stock_material_plan_revision',['baseline_line_id','revision']],
        ['office_stock_delivery_confirmations','uq_stock_delivery_revision',['order_line_id','revision']],
    ];
    $index=$db->prepare('SELECT COLUMN_NAME FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX');
    foreach ($indexes as [$table,$name,$fields]) {
        $index->execute([$table,$name]);
        if ($index->fetchAll(PDO::FETCH_COLUMN)!==$fields) throw new RuntimeException('STOCK_LEDGER_INDEX_UNVERIFIED='.$name);
    }
    $foreign=$db->prepare('SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? AND REFERENCED_TABLE_NAME=? AND REFERENCED_COLUMN_NAME=?');
    foreach ([
        ['office_stock_positions','location_id','office_stock_locations','id'],
        ['office_stock_reservations','position_id','office_stock_positions','id'],
        ['office_stock_reservations','baseline_line_id','office_calc_work_budget_lines','id'],
        ['office_stock_events','position_id','office_stock_positions','id'],
        ['office_stock_events','baseline_line_id','office_calc_work_budget_lines','id'],
        ['office_stock_procurement_actions','baseline_line_id','office_calc_work_budget_lines','id'],
        ['office_stock_procurement_actions','order_id','office_work_budget_purchase_orders','id'],
        ['office_stock_receipt_allocations','receipt_id','office_work_budget_receipts','id'],
        ['office_stock_receipt_allocations','position_id','office_stock_positions','id'],
        ['office_stock_receipt_allocations','baseline_line_id','office_calc_work_budget_lines','id'],
        ['office_stock_policies','position_id','office_stock_positions','id'],
        ['office_stock_purchase_approvals','order_id','office_work_budget_purchase_orders','id'],
        ['office_stock_material_plan_assignments','baseline_line_id','office_calc_work_budget_lines','id'],
        ['office_stock_material_plan_assignments','project_id','office_project_plan_activities','project_id'],
        ['office_stock_material_plan_assignments','activity_id','office_project_plan_activities','id'],
        ['office_stock_material_plan_events','baseline_line_id','office_calc_work_budget_lines','id'],
        ['office_stock_delivery_confirmations','order_line_id','office_work_budget_purchase_order_lines','id'],
    ] as $key) {
        $foreign->execute($key);
        if ((int)$foreign->fetchColumn()!==1) throw new RuntimeException('STOCK_LEDGER_FK_UNVERIFIED='.implode(':',$key));
    }
    $record=$db->prepare('INSERT IGNORE INTO office_development_migrations(migration_id,checksum) VALUES(?,?)');
    $record->execute([$id,$checksum]);
    echo "OFFICE_TEST_STOCK_LEDGER_SCHEMA_PASS\n";
}
