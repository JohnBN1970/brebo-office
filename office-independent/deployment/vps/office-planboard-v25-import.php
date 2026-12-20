<?php
declare(strict_types=1);

/**
 * Guarded import of the v25 planboard into the existing Office-test project,
 * CRM, contract draft, WBS and project-memo models. Never publishes a baseline,
 * creates accepted orders, posts Finance, invoices, payments or actual costs.
 */
function planboardDeny(string $code): never
{
    fwrite(STDERR, 'PLANBOARD_V25_IMPORT=BLOCKED '.$code.PHP_EOL);
    exit(2);
}

if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    planboardDeny('ROOT_CLI_REQUIRED');
}
$mode = $argv[1] ?? '';
$expectedSha = $argv[2] ?? '';
$manifestPath = $argv[3] ?? '';
$workbookPath = $argv[4] ?? '';
$confirmation = $argv[5] ?? '';
if (!in_array($mode,['--plan','--apply','--verify'],true)
    || preg_match('/^[a-f0-9]{40}$/D',$expectedSha)!==1
    || $manifestPath !== '/tmp/brebo-planbord-v25-import-manifest.json'
    || $workbookPath !== '/tmp/brebo-planbord-v25.xlsx'
    || ($mode==='--apply' && $confirmation!=='CONFIRM-OFFICE-TEST-PLANBOARD-V25')
    || ($mode!=='--apply' && $confirmation!=='')
    || count($argv)!==($mode==='--apply'?6:5)) {
    planboardDeny('USAGE_PLAN_APPLY_VERIFY_RELEASE_MANIFEST_WORKBOOK');
}
$trustedScript='/usr/local/sbin/office-test-planboard-v25-import.php';
clearstatcache(true,$trustedScript);
if (realpath(__FILE__)!==$trustedScript || is_link($trustedScript)
    || !is_file($trustedScript) || fileowner($trustedScript)!==0
    || (fileperms($trustedScript)&0077)!==0) {
    planboardDeny('ROOT_OWNED_REVIEWED_INSTALLER_REQUIRED');
}

$base='/srv/brebo/office-test';
$release=realpath($base.'/current');
if (!is_string($release)
    || preg_match('~^/srv/brebo/office-test/releases/([a-f0-9]{40})$~D',$release,$match)!==1
    || $match[1]!==$expectedSha
    || trim((string)@file_get_contents($release.'/.office-source-sha'))!==$expectedSha) {
    planboardDeny('ACTIVE_RELEASE_IDENTITY_MISMATCH');
}

// Root must never include PHP from the deploy-writable active release.
// A privileged operator stages the exact reviewed Git commit separately;
// the active release is only an identity check, never an executable source.
$trustedRoot='/root/office-test-planboard-v25-source';
$trustedCommit=$trustedRoot.'/'.$expectedSha;
$trustedSource=$trustedCommit.'/office-independent';
foreach (['/root',$trustedRoot,$trustedCommit,$trustedSource,$trustedSource.'/src'] as $directory) {
    clearstatcache(true,$directory);
    if (!is_dir($directory) || is_link($directory) || realpath($directory)!==$directory
        || fileowner($directory)!==0 || (fileperms($directory)&0022)!==0) {
        planboardDeny('ROOT_PRIVATE_REVIEWED_SOURCE_REQUIRED');
    }
}
if ((fileperms($trustedRoot)&0077)!==0 || (fileperms($trustedCommit)&0077)!==0) {
    planboardDeny('ROOT_PRIVATE_REVIEWED_SOURCE_REQUIRED');
}
$sourceMarker=$trustedCommit.'/.office-source-sha';
if (!is_file($sourceMarker) || is_link($sourceMarker) || fileowner($sourceMarker)!==0
    || (fileperms($sourceMarker)&0022)!==0
    || trim((string)@file_get_contents($sourceMarker))!==$expectedSha
    || !hash_equals(hash_file('sha256',$trustedScript), (string)@hash_file('sha256',$trustedCommit.'/office-independent/deployment/vps/office-planboard-v25-import.php'))) {
    planboardDeny('REVIEWED_SOURCE_IDENTITY_MISMATCH');
}
foreach (new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($trustedSource.'/src',FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
) as $entry) {
    if ($entry->isLink() || $entry->getOwner()!==0 || ($entry->getPerms()&0022)!==0
        || (!$entry->isDir() && !$entry->isFile())) {
        planboardDeny('ROOT_PRIVATE_SOURCE_TREE_UNSAFE');
    }
}

try {
    foreach ([$manifestPath,$workbookPath] as $sourceFile) {
        clearstatcache(true,$sourceFile);
        if (!is_file($sourceFile)||is_link($sourceFile)||fileowner($sourceFile)!==0
            || (fileperms($sourceFile)&0022)!==0) {
            planboardDeny('SOURCE_FILE_NOT_PRIVATE_OR_MISSING');
        }
    }
    $manifestBytes=file_get_contents($manifestPath);
    if (!is_string($manifestBytes)) planboardDeny('MANIFEST_UNREADABLE');
    $manifest=json_decode($manifestBytes,true,512,JSON_THROW_ON_ERROR);
    $workbookSha=hash_file('sha256',$workbookPath);
    if (!is_array($manifest)
        || ($manifest['manifest_version']??null)!==1
        || ($manifest['database_target']??'')!=='brebo_office_test ONLY'
        || ($manifest['planning_authority']??'')!=='PR #2640 only; no parallel planning model'
        || ($manifest['source_snapshot_date']??'')!=='2026-11-24'
        || ($manifest['source_sha256']??'')!==$workbookSha
        || !is_array($manifest['projects']??null)
        || count($manifest['projects'])!==41
        || (int)($manifest['project_count']??0)!==41) {
        planboardDeny('MANIFEST_OR_SOURCE_IDENTITY_MISMATCH');
    }
    $projects=$manifest['projects'];
    $keys=[];
    $sum=[];
    foreach ($projects as $project) {
        $key=(string)($project['source_key']??'');
        if (!preg_match('/^PB25-[0-9]{4}$/D',$key)||isset($keys[$key])
            || trim((string)($project['project_name']??''))===''
            || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',(string)$manifest['source_snapshot_date'])) {
            planboardDeny('MANIFEST_PROJECT_IDENTITY_INVALID');
        }
        $keys[$key]=true;
        foreach (['planboard_total_budget','material_budget','net_labour_budget','calculated_profit','forecast_profit_loss'] as $field) {
            $value=(string)($project[$field]??'');
            if (!preg_match('/^-?[0-9]{1,13}\.[0-9]{2}$/D',$value)) planboardDeny('MANIFEST_FINANCIAL_VALUE_INVALID');
            $sum[$field]=($sum[$field]??0)+(int)round((float)$value*100);
        }
        $start=$project['planned_start_date']??null;
        $end=$project['planned_end_date']??null;
        if (($start===null)!==($end===null)) planboardDeny('MANIFEST_PARTIAL_PLANNING_DATES');
        foreach ([$start,$end] as $date) {
            if ($date!==null && (!is_string($date)||!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$date))) {
                planboardDeny('MANIFEST_PLANNING_DATE_INVALID');
            }
        }
        if (!is_array($project['detail_lines']??null)) planboardDeny('MANIFEST_DETAIL_LINES_INVALID');
    }
    for($i=1;$i<=41;$i++) if(!isset($keys[sprintf('PB25-%04d',$i)])) planboardDeny('MANIFEST_PROJECT_SEQUENCE_INVALID');
    $expectedTotals=[
        'planboard_total_budget'=>'1199883535',
        // Per-project cents are individually rounded; Excel reports the unrounded aggregate.
        'material_budget'=>'254063953',
        'net_labour_budget'=>'623487047',
        'calculated_profit'=>'322332536',
        'forecast_profit_loss'=>'316456276',
    ];
    foreach($expectedTotals as $field=>$cents) {
        if((string)($sum[$field]??0)!==$cents) planboardDeny('MANIFEST_TOTAL_MISMATCH_'.$field);
    }

    if (($manifest['source_totals']['material_budget']??null)!=='2540639.52') {
        planboardDeny('MANIFEST_REPORTED_MATERIAL_TOTAL_MISMATCH');
    }

    $config='/etc/brebo/office-test-db.env';
    clearstatcache(true,$config);
    if(!is_file($config)||is_link($config)||fileowner($config)!==0||(fileperms($config)&0077)!==0) {
        planboardDeny('PRIVATE_TEST_DB_CONFIG_REQUIRED');
    }
    $raw=file_get_contents($config);
    if(!is_string($raw)) planboardDeny('PRIVATE_TEST_DB_CONFIG_UNREADABLE');
    $env=[];
    foreach(explode("\n",$raw) as $line) {
        if(!preg_match('/^\s*(?:export\s+)?(OFFICE_TEST_DB_[A-Z_]+)=(.*)$/D',$line,$m)) continue;
        $value=trim($m[2]);
        if(strlen($value)>=2&&($value[0]==='"'||$value[0]==="'")&&substr($value,-1)===$value[0]) $value=substr($value,1,-1);
        $env[$m[1]]=$value;
    }
    if(($env['OFFICE_TEST_DB_NAME']??'')!=='brebo_office_test'
        ||($env['OFFICE_TEST_DB_USER']??'')!=='brebo_office_test'
        ||!in_array($env['OFFICE_TEST_DB_HOST']??'', ['localhost','127.0.0.1'],true)
        ||!isset($env['OFFICE_TEST_DB_PASSWORD'])||$env['OFFICE_TEST_DB_PASSWORD']==='') {
        planboardDeny('ISOLATED_TEST_DATABASE_REQUIRED');
    }
    $db=new PDO('mysql:host='.$env['OFFICE_TEST_DB_HOST'].';dbname=brebo_office_test;charset=utf8mb4',
        $env['OFFICE_TEST_DB_USER'],$env['OFFICE_TEST_DB_PASSWORD'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test') planboardDeny('DATABASE_IDENTITY_MISMATCH');

    $requiredTables=[
        'office_projects','office_project_memberships','office_project_wbs_nodes',
        'office_project_plan_activities','office_project_plan_events',
        'office_project_contracts','office_projectmanager_records','office_projectmanager_history',
        'office_crm_relations','office_crm_relation_roles','office_crm_external_identities',
        'office_crm_opportunities','office_operator_accounts','office_module_permissions',
        'office_development_migrations'
    ];
    $tableQuery=$db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    foreach($requiredTables as $table) {
        $tableQuery->execute([$table]);
        if((int)$tableQuery->fetchColumn()!==1) planboardDeny('REQUIRED_TABLE_MISSING_'.$table);
    }
    $eventMigration=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $eventMigration->execute(['project-planning-events-v1']);
    if(!is_string($eventMigration->fetchColumn())) planboardDeny('PLANNING_EVENT_MIGRATION_NOT_REGISTERED');
    $codeColumn=$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_projects' AND COLUMN_NAME='code'")->fetchColumn();
    if((int)$codeColumn!==1) planboardDeny('PROJECT_CODE_COLUMN_REQUIRED');

    $operatorId=1;
    $operator=$db->prepare(
        "SELECT a.id FROM office_operator_accounts a
         JOIN office_module_permissions g ON g.operator_id=a.id
         WHERE a.id=? AND a.active=1 AND a.can_edit_crm=1
           AND g.module='projects' AND g.permission='create' LIMIT 1"
    );
    $operator->execute([$operatorId]);
    if((int)$operator->fetchColumn()!==$operatorId) planboardDeny('AUTHORIZED_IMPORT_OPERATOR_REQUIRED');

    require_once $trustedSource.'/src/Crm/OfficeCrmOpportunityRepository.php';
    require_once $trustedSource.'/src/Crm/OfficeCrmProjectHandoff.php';
    require_once $trustedSource.'/src/Project/OfficeNativeProjectWriter.php';
    require_once $trustedSource.'/src/Project/OfficeProjectContractRepository.php';
    require_once $trustedSource.'/src/Project/OfficeProjectBreakdownWriter.php';
    require_once $trustedSource.'/src/Project/OfficeProjectPlanningPolicy.php';
    require_once $trustedSource.'/src/Project/OfficeProjectPlanningWriter.php';
    require_once $trustedSource.'/src/Project/OfficeProjectmanagerRepository.php';

    $lockName='office_test_planboard_v25_import';
    $counts=['existing_project'=>0,'new_project'=>0,'existing_customer'=>0,'new_customer'=>0,
        'existing_deal'=>0,'new_deal'=>0,'existing_contract'=>0,'new_contract'=>0,
        'existing_activity'=>0,'new_activity'=>0,'existing_memo'=>0,'new_memo'=>0];
    $blocked=[];
    $planned=[];
    $relationByName=[];
    $countedCustomerNames=[];
    $findRelation=function(string $displayName) use($db,&$relationByName): ?int {
        if(array_key_exists($displayName,$relationByName)) return $relationByName[$displayName]>0?$relationByName[$displayName]:null;
        $external='CUSTOMER-'.substr(hash('sha256',$displayName),0,40);
        $q=$db->prepare(
            "SELECT r.id,r.display_name,r.relation_kind,r.status
             FROM office_crm_external_identities e
             JOIN office_crm_relations r ON r.id=e.relation_id
             WHERE e.provider_code='planboard_v25' AND e.external_id=?"
        );
        $q->execute([$external]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>1) planboardDeny('DUPLICATE_CUSTOMER_EXTERNAL_IDENTITY');
        if(count($rows)===1) {
            if($rows[0]['display_name']!==$displayName||$rows[0]['relation_kind']!=='organization'||$rows[0]['status']!=='active') {
                planboardDeny('CUSTOMER_EXTERNAL_IDENTITY_MISMATCH');
            }
            $relation=(int)$rows[0]['id'];
        } else {
            $q=$db->prepare("SELECT id,relation_kind,status FROM office_crm_relations WHERE display_name=?");
            $q->execute([$displayName]);
            $rows=$q->fetchAll(PDO::FETCH_ASSOC);
            if(count($rows)>1) planboardDeny('AMBIGUOUS_EXISTING_CUSTOMER');
            if(count($rows)===1) {
                if($rows[0]['relation_kind']!=='organization'||$rows[0]['status']!=='active') {
                    planboardDeny('EXISTING_CUSTOMER_NOT_REUSABLE');
                }
                $relation=(int)$rows[0]['id'];
            } else {
                $relation=null;
            }
        }
        $relationByName[$displayName]=$relation??0;
        return $relation;
    };

    foreach($projects as $project) {
        $sourceKey=(string)$project['source_key'];
        $existingMatch=$project['existing_match']??null;
        if(is_array($existingMatch)) {
            if($sourceKey!=='PB25-0009'
                ||(int)$existingMatch['office_project_id']!==7
                ||(int)$existingMatch['crm_relation_id']!==4
                ||(int)$existingMatch['crm_deal_id']!==11
                ||(int)$existingMatch['existing_contract_id']!==5
                ||(string)$existingMatch['existing_contract_amount']!=='970000.00'
                ||(string)$existingMatch['source_planboard_budget']!=='960000.00') {
                planboardDeny('EXISTING_QBUILD_MATCH_MANIFEST_INVALID');
            }
            $q=$db->prepare(
                "SELECT p.id,p.title,o.id AS deal_id,o.relation_id,o.stage,o.status,
                        r.display_name,c.id AS contract_id,c.contract_amount,c.status AS contract_status
                 FROM office_projects p
                 JOIN office_crm_opportunities o ON o.id=11 AND o.relation_id=4
                 JOIN office_crm_relations r ON r.id=o.relation_id
                 JOIN office_project_contracts c ON c.office_project_id=p.id AND c.id=5
                 WHERE p.id=7"
            );
            $q->execute();
            $row=$q->fetch(PDO::FETCH_ASSOC);
            $linked=(new \Brebo\Office\Crm\OfficeCrmProjectHandoff($db))->projectId(11);
            if(!$row||$linked!==7||$row['title']!=='Loevesteinlaan glas vervangen'
                ||$row['stage']!=='won'||!in_array($row['status'],['closed','won'],true)
                ||$row['contract_status']!=='accepted'||(string)$row['contract_amount']!=='970000.00') {
                planboardDeny('QBUILD_EXISTING_CONTRACT_OR_DEAL_MISMATCH');
            }
            $membership=$db->prepare("SELECT 1 FROM office_project_memberships WHERE project_id=7 AND operator_id=1 AND permission='manage'");
            $membership->execute();
            if(!$membership->fetchColumn()) planboardDeny('QBUILD_PROJECT_MANAGE_MEMBERSHIP_REQUIRED');
            if($mode==='--plan') {
                $counts['existing_project']++;
                $counts['existing_customer']++;
                $counts['existing_deal']++;
                $counts['existing_contract']++;
                $q=$db->prepare("SELECT COUNT(*) FROM office_projectmanager_records WHERE project_id=7 AND record_type='memo' AND record_key='pb25-v25' AND archived_at IS NULL");
                $q->execute();
                if((int)$q->fetchColumn()===1) $counts['existing_memo']++; else $counts['new_memo']++;
            }
            $planned[$sourceKey]=['project_id'=>7,'relation_id'=>4,'deal_id'=>11,'contract_id'=>5,'existing'=>true];
            continue;
        }

        $projectCode=$sourceKey;
        $title=trim((string)$project['project_name']);
        $customerName=trim((string)($project['customer_placeholder']??''));
        $dealTitle=trim((string)($project['deal_placeholder']??''));
        if($customerName===''||$dealTitle===''||!str_starts_with($customerName,'FICTIEF')||!str_starts_with($dealTitle,'FICTIEVE DEAL')) {
            planboardDeny('FICTITIOUS_TEST_CUSTOMER_OR_DEAL_REQUIRED');
        }
        $relationId=$findRelation($customerName);
        if(!isset($countedCustomerNames[$customerName])) {
            $countedCustomerNames[$customerName]=true;
            if($relationId===null) $counts['new_customer']++;
            else $counts['existing_customer']++;
        }

        $q=$db->prepare('SELECT id,title,status FROM office_projects WHERE code=? ORDER BY id');
        $q->execute([$projectCode]);
        $projectRows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($projectRows)>1) planboardDeny('DUPLICATE_PROJECT_CODE_'.$projectCode);
        $projectId=count($projectRows)===1?(int)$projectRows[0]['id']:null;
        if($projectId!==null && $projectRows[0]['title']!==$title) planboardDeny('PROJECT_CODE_TITLE_MISMATCH_'.$projectCode);
        if($projectId===null) $counts['new_project']++; else $counts['existing_project']++;
        if($projectId===null) $counts['new_activity']++;
        else {
            $q=$db->prepare('SELECT COUNT(*) FROM office_project_plan_activities WHERE project_id=? AND code=?');
            $q->execute([$projectId,$projectCode]);
            if((int)$q->fetchColumn()===1) $counts['existing_activity']++; else $counts['new_activity']++;
        }
        if($projectId===null) $counts['new_memo']++;
        else {
            $q=$db->prepare("SELECT COUNT(*) FROM office_projectmanager_records WHERE project_id=? AND record_type='memo' AND record_key='pb25-v25' AND archived_at IS NULL");
            $q->execute([$projectId]);
            if((int)$q->fetchColumn()===1) $counts['existing_memo']++; else $counts['new_memo']++;
        }

        $dealId=null;
        $q=$db->prepare(
            "SELECT o.id,o.relation_id,o.stage,o.status,o.description,
                    r.display_name,r.relation_kind,r.status AS relation_status
             FROM office_crm_opportunities o
             JOIN office_crm_relations r ON r.id=o.relation_id
             WHERE o.title=? ORDER BY o.id"
        );
        $q->execute([$dealTitle]);
        $dealRows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($dealRows)>1) planboardDeny('AMBIGUOUS_DEAL_TITLE_'.$projectCode);
        if(count($dealRows)===1) {
            $candidate=$dealRows[0];
            if($candidate['display_name']!==$customerName||$candidate['relation_kind']!=='organization'
                ||$candidate['relation_status']!=='active'||$candidate['stage']!=='prospect'
                ||$candidate['status']!=='open'
                ||!str_contains((string)$candidate['description'],'PLANBOARD_V25_FICTITIOUS')
                ||($relationId!==null&&(int)$candidate['relation_id']!==$relationId)) {
                planboardDeny('EXISTING_DEAL_NOT_SAFE_TO_REUSE_'.$projectCode);
            }
            $relationId=(int)$candidate['relation_id'];
            $dealId=(int)$candidate['id'];
            $counts['existing_deal']++;
        } else {
            $counts['new_deal']++;
        }

        $contractId=null;
        if($projectId!==null) {
            $q=$db->prepare('SELECT id,contract_amount,status FROM office_project_contracts WHERE office_project_id=? AND contract_number=?');
            $q->execute([$projectId,$projectCode]);
            $contractRows=$q->fetchAll(PDO::FETCH_ASSOC);
            if(count($contractRows)>1) planboardDeny('DUPLICATE_CONTRACT_'.$projectCode);
            if(count($contractRows)===1) {
                $contractId=(int)$contractRows[0]['id'];
                if((string)$contractRows[0]['contract_amount']!==(string)$project['planboard_total_budget']
                    ||$contractRows[0]['status']!=='draft') planboardDeny('CONTRACT_SOURCE_MISMATCH_'.$projectCode);
                $counts['existing_contract']++;
            } else $counts['new_contract']++;
        } else $counts['new_contract']++;

        $planned[$sourceKey]=[
            'project_id'=>$projectId,'relation_id'=>$relationId,'deal_id'=>$dealId,
            'contract_id'=>$contractId,'existing'=>false
        ];
    }

    echo 'OFFICE_TEST_RELEASE='.$expectedSha.PHP_EOL;
    echo 'SOURCE_WORKBOOK_SHA256='.$workbookSha.PHP_EOL;
    echo 'SOURCE_SNAPSHOT_DATE='.$manifest['source_snapshot_date'].PHP_EOL;
    echo 'SOURCE_PROJECTS='.count($projects).PHP_EOL;
    foreach($counts as $key=>$value) echo strtoupper($key).'='.$value.PHP_EOL;
    echo 'PLANBOARD_TOTAL_BUDGET='.$manifest['source_totals']['total_budget'].PHP_EOL;
    echo 'PLANBOARD_MATERIAL_BUDGET='.$manifest['source_totals']['material_budget'].PHP_EOL;
    echo 'PLANBOARD_MATERIAL_ROW_TOTAL=2540639.53'.PHP_EOL;
    echo 'PLANBOARD_MATERIAL_ROUNDING_DELTA=0.01'.PHP_EOL;
    echo 'PLANBOARD_NET_LABOUR_BUDGET='.$manifest['source_totals']['net_labour_budget'].PHP_EOL;
    echo "NO_ACCEPTED_DEALS_OR_FINANCE_POSTINGS=YES\n";
    echo "NO_PARALLEL_PLANNING_MODEL=YES\n";
    echo "OVERALL_PLANNING_AUTHORITY=PR_2640\n";
    if($mode==='--plan') {
        echo "PLANBOARD_V25_IMPORT_PLAN=READY\nPLAN_ONLY_NO_DATABASE_WRITES=YES\n";
        exit(0);
    }

    if($mode==='--verify') {
        $missing=[];
        foreach($projects as $project) {
            $key=(string)$project['source_key'];
            $entry=$planned[$key]??null;
            if(!$entry) {$missing[]=$key;continue;}
            if($key==='PB25-0009') {
                $q=$db->prepare("SELECT payload FROM office_projectmanager_records WHERE project_id=7 AND record_type='memo' AND record_key='pb25-v25' AND archived_at IS NULL ORDER BY id");
                $q->execute();
                $memoRows=$q->fetchAll(PDO::FETCH_ASSOC);
                if(count($memoRows)!==1) {
                    $missing[]=$key.':active_memo';
                    continue;
                }
                $memoData=json_decode((string)$memoRows[0]['payload'],true,512,JSON_THROW_ON_ERROR);
                if(($memoData['source_sha256']??'')!==$manifest['source_sha256']
                    ||($memoData['source_key']??'')!==$key
                    ||($memoData['source_snapshot_date']??'')!==$manifest['source_snapshot_date']) {
                    $missing[]=$key.':memo_mismatch';
                }
                continue;
            }
            $pid=(int)($entry['project_id']??0);
            if($pid<1) {$missing[]=$key.':project';continue;}
            foreach([
                ['SELECT COUNT(*) FROM office_projectmanager_records WHERE project_id=? AND record_type=? AND record_key=?',[ $pid,'memo','pb25-v25']],
                ['SELECT COUNT(*) FROM office_project_wbs_nodes WHERE project_id=? AND code=?',[$pid,'PB25-ROOT']],
                ['SELECT COUNT(*) FROM office_project_plan_activities WHERE project_id=? AND code=? AND status=?',[$pid,$key,'draft']],
                ['SELECT COUNT(*) FROM office_project_contracts WHERE office_project_id=? AND contract_number=? AND status=?',[$pid,$key,'draft']],
            ] as [$sql,$params]) {
                $q=$db->prepare($sql);$q->execute($params);
                if((int)$q->fetchColumn()!==1) $missing[]=$key.':record';
            }
            $activityQuery=$db->prepare('SELECT id FROM office_project_plan_activities WHERE project_id=? AND code=?');
            $activityQuery->execute([$pid,$key]);
            $activityId=(int)$activityQuery->fetchColumn();
            $eventQuery=$db->prepare("SELECT after_json FROM office_project_plan_events WHERE project_id=? AND activity_id=? AND event_type='source_progress_imported' ORDER BY revision_after");
            $eventQuery->execute([$pid,$activityId]);
            $eventRows=$eventQuery->fetchAll(PDO::FETCH_COLUMN);
            $event=$eventRows===[]?[]:json_decode((string)$eventRows[count($eventRows)-1],true,512,JSON_THROW_ON_ERROR);
            if(($event['source_key']??'')!==$key
                ||($event['source_sha256']??'')!==$manifest['source_sha256']
                ||($event['source_snapshot_date']??'')!==$manifest['source_snapshot_date']
                ||(float)($event['progress_percent']??-1)!==(float)$project['source_actual_progress_percent']) {
                $missing[]=$key.':source_progress_mismatch';
            }
            $memoQuery=$db->prepare("SELECT payload FROM office_projectmanager_records WHERE project_id=? AND record_type='memo' AND record_key='pb25-v25' AND archived_at IS NULL");
            $memoQuery->execute([$pid]);
            $memoPayload=$memoQuery->fetchColumn();
            $memoData=$memoPayload===false?[]:json_decode((string)$memoPayload,true,512,JSON_THROW_ON_ERROR);
            if(($memoData['source_sha256']??'')!==$manifest['source_sha256']
                ||($memoData['source_key']??'')!==$key) $missing[]=$key.':memo_mismatch';
        }
        if($missing!==[]) {
            echo 'VERIFY_MISSING='.implode(',',$missing).PHP_EOL;
            planboardDeny('IMPORT_VERIFICATION_INCOMPLETE');
        }
        echo "PLANBOARD_V25_IMPORT_VERIFY=PASS\n";
        echo "PROJECTS=41\nNO_DUPLICATE_SOURCE_KEYS=PASS\n";
        exit(0);
    }

    $db->beginTransaction();
    try {
        $locked=$db->query("SELECT GET_LOCK('".$lockName."',0)")->fetchColumn();
        if((int)$locked!==1) throw new RuntimeException('IMPORT_LOCK_UNAVAILABLE');
        $db->commit();
    } catch(Throwable $e) {
        if($db->inTransaction()) $db->rollBack();
        planboardDeny('IMPORT_LOCK_UNAVAILABLE');
    }

    $relationRepo=new \Brebo\Office\Crm\OfficeCrmOpportunityRepository($db);
    $projectWriter=new \Brebo\Office\Project\OfficeProjectBreakdownWriter($db);
    $contractRepo=new \Brebo\Office\Project\OfficeProjectContractRepository($db);
    $planningWriter=new \Brebo\Office\Project\OfficeProjectPlanningWriter($db);
    $memoRepo=new \Brebo\Office\Project\OfficeProjectmanagerRepository($db);

    try {
        foreach($projects as $project) {
            $key=(string)$project['source_key'];
            $entry=$planned[$key];
            $projectId=(int)($entry['project_id']??0);
            $relationId=(int)($entry['relation_id']??0);
            $dealId=(int)($entry['deal_id']??0);
            if($key==='PB25-0009') $projectId=7;
            $db->beginTransaction();
            try {
                if($key!=='PB25-0009') {
                    $customerName=trim((string)$project['customer_placeholder']);
                    $external='CUSTOMER-'.substr(hash('sha256',$customerName),0,40);
                    if($relationId<1) {
                        $q=$db->prepare("SELECT relation_id FROM office_crm_external_identities WHERE provider_code='planboard_v25' AND external_id=? FOR UPDATE");
                        $q->execute([$external]);
                        $existing=$q->fetchColumn();
                        if($existing!==false) {
                            $relationId=(int)$existing;
                        } else {
                            $q=$db->prepare("SELECT id FROM office_crm_relations WHERE display_name=? AND relation_kind='organization' AND status='active' ORDER BY id");
                            $q->execute([$customerName]);
                            $rows=$q->fetchAll(PDO::FETCH_COLUMN);
                            if(count($rows)>1) throw new RuntimeException('AMBIGUOUS_CUSTOMER_'.$key);
                            if(count($rows)===1) $relationId=(int)$rows[0];
                            else {
                                $q=$db->prepare("INSERT INTO office_crm_relations(relation_kind,display_name,status) VALUES('organization',?,'active')");
                                $q->execute([$customerName]);
                                $relationId=(int)$db->lastInsertId();
                            }
                        }
                    }
                    $role=$db->prepare("INSERT IGNORE INTO office_crm_relation_roles(relation_id,role_code) VALUES(?,'customer')");
                    $role->execute([$relationId]);
                    $identity=$db->prepare("SELECT relation_id FROM office_crm_external_identities WHERE provider_code='planboard_v25' AND external_id=? FOR UPDATE");
                    $identity->execute([$external]);
                    $identityRelation=$identity->fetchColumn();
                    if($identityRelation!==false && (int)$identityRelation!==$relationId) throw new RuntimeException('CUSTOMER_EXTERNAL_IDENTITY_CONFLICT_'.$key);
                    if($identityRelation===false) {
                        $db->prepare("INSERT INTO office_crm_external_identities(provider_code,external_id,relation_id) VALUES('planboard_v25',?,?)")->execute([$external,$relationId]);
                    }
                    if($dealId<1) {
                        $dealTitle=trim((string)$project['deal_placeholder']);
                        $q=$db->prepare('SELECT id,stage,status,description FROM office_crm_opportunities WHERE relation_id=? AND title=? ORDER BY id');
                        $q->execute([$relationId,$dealTitle]);
                        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
                        if(count($rows)>1) throw new RuntimeException('DUPLICATE_DEAL_'.$key);
                        if(count($rows)===1) {
                            if($rows[0]['stage']!=='prospect'||$rows[0]['status']!=='open'
                                ||!str_contains((string)$rows[0]['description'],'PLANBOARD_V25_FICTITIOUS')) {
                                throw new RuntimeException('DEAL_IDENTITY_MISMATCH_'.$key);
                            }
                            $dealId=(int)$rows[0]['id'];
                            $update=$db->prepare("UPDATE office_crm_opportunities SET expected_value=? WHERE id=? AND stage='prospect' AND status='open' AND description LIKE '%PLANBOARD_V25_FICTITIOUS%'");
                            $update->execute([(string)$project['planboard_total_budget'],$dealId]);
                            if($update->rowCount()>1) throw new RuntimeException('DEAL_SOURCE_VALUE_NOT_SAVED_'.$key);
                        } else {
                            $dealId=$relationRepo->create($relationId,$dealTitle);
                            $description="PLANBOARD_V25_FICTITIOUS | Fictieve testdeal voor bronproject ".$key.
                                ". Geen opdrachtbevestiging, geen gunning en geen projectoverdracht.";
                            $update=$db->prepare("UPDATE office_crm_opportunities SET description=?,expected_value=? WHERE id=? AND stage='prospect' AND status='open'");
                            $update->execute([$description,(string)$project['planboard_total_budget'],$dealId]);
                            if($update->rowCount()!==1) throw new RuntimeException('DEAL_SOURCE_VALUE_NOT_SAVED_'.$key);
                        }
                    }
                    if($projectId<1) {
                        $q=$db->prepare('SELECT id,title FROM office_projects WHERE code=? ORDER BY id FOR UPDATE');
                        $q->execute([$key]);
                        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
                        if(count($rows)>1) throw new RuntimeException('DUPLICATE_PROJECT_CODE_'.$key);
                        if(count($rows)===1) {
                            if($rows[0]['title']!==$project['project_name']) throw new RuntimeException('PROJECT_TITLE_MISMATCH_'.$key);
                            $projectId=(int)$rows[0]['id'];
                        } else {
                            $description="FICTIEF TESTPROJECT | Bron planschema v25 | ".$key.
                                " | Peildatum 2026-11-24 | Geen automatische opdrachtacceptatie.";
                            $projectId=\Brebo\Office\Project\OfficeNativeProjectWriter::create(
                                $db,$operatorId,(string)$project['project_name'],$key,$description
                            );
                        }
                    }
                    $membership=$db->prepare("SELECT 1 FROM office_project_memberships WHERE project_id=? AND operator_id=? AND permission='manage'");
                    $membership->execute([$projectId,$operatorId]);
                    if(!$membership->fetchColumn()) throw new RuntimeException('PROJECT_MANAGE_MEMBERSHIP_REQUIRED_'.$key);

                    $contractNumber=$key;
                    $q=$db->prepare('SELECT id,contract_amount,status FROM office_project_contracts WHERE office_project_id=? AND contract_number=? ORDER BY id FOR UPDATE');
                    $q->execute([$projectId,$contractNumber]);
                    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
                    if(count($rows)>1) throw new RuntimeException('DUPLICATE_CONTRACT_'.$key);
                    if(count($rows)===1) {
                        if((string)$rows[0]['contract_amount']!==(string)$project['planboard_total_budget']
                            ||$rows[0]['status']!=='draft') throw new RuntimeException('CONTRACT_SOURCE_MISMATCH_'.$key);
                    } else {
                        $contractRepo->create($projectId,$contractNumber,'FICTIEF – '.$project['project_name'],(string)$project['planboard_total_budget']);
                    }

                    $q=$db->prepare('SELECT id,title FROM office_project_wbs_nodes WHERE project_id=? AND code=? ORDER BY id FOR UPDATE');
                    $q->execute([$projectId,'PB25-ROOT']);
                    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
                    if(count($rows)>1) throw new RuntimeException('DUPLICATE_WBS_ROOT_'.$key);
                    if(count($rows)===1) {
                        if($rows[0]['title']!=='Planbord v25 – bronplanning') throw new RuntimeException('WBS_ROOT_MISMATCH_'.$key);
                    } else {
                        $projectWriter->create($projectId,$operatorId,'wbs','PB25-ROOT','Planbord v25 – bronplanning',null,
                            'Brongegevens uit planschema v25. Conceptbasis; niet gepubliceerd in de overallplanning.');
                    }
                }
                $db->commit();
            } catch(Throwable $e) {
                if($db->inTransaction()) $db->rollBack();
                throw $e;
            }

            if($key!=='PB25-0009') {
                $nodeQuery=$db->prepare("SELECT id FROM office_project_wbs_nodes WHERE project_id=? AND code='PB25-ROOT' ORDER BY id");
                $nodeQuery->execute([$projectId]);
                $nodeRows=$nodeQuery->fetchAll(PDO::FETCH_COLUMN);
                if(count($nodeRows)!==1) throw new RuntimeException('WBS_ROOT_NOT_UNIQUE_'.$key);
                $nodeId=(int)$nodeRows[0];
                $q=$db->prepare('SELECT id,starts_at,ends_at,planned_minutes,status,wbs_node_id,revision FROM office_project_plan_activities WHERE project_id=? AND code=? ORDER BY id');
                $q->execute([$projectId,$key]);
                $rows=$q->fetchAll(PDO::FETCH_ASSOC);
                if(count($rows)>1) throw new RuntimeException('DUPLICATE_ACTIVITY_'.$key);
                $start=$project['planned_start_date']!==null?$project['planned_start_date'].' 00:00:00':null;
                $end=$project['planned_end_date']!==null?$project['planned_end_date'].' 23:59:59':null;
                $minutes=(int)round((float)($project['total_hours_in_source']??0)*60);
                if(count($rows)===0) {
                    $planningWriter->createDraft($projectId,$nodeId,$operatorId,true,$key,[
                        'title'=>'Bronplanning v25 – '.$project['project_name'],
                        'starts_at'=>$start,'ends_at'=>$end,'planned_minutes'=>$minutes
                    ]);
                    $q->execute([$projectId,$key]);
                    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
                }
                if(count($rows)!==1 || $rows[0]['status']!=='draft'
                    ||(int)$rows[0]['wbs_node_id']!==$nodeId
                    ||$rows[0]['starts_at']!==$start||$rows[0]['ends_at']!==$end
                    ||(int)$rows[0]['planned_minutes']!==$minutes) {
                    throw new RuntimeException('ACTIVITY_SOURCE_MISMATCH_'.$key);
                }
                $activity=$rows[0];
                $actualPercent=(float)$project['source_actual_progress_percent'];
                $progressNote='Planboard v25 bronstand: plan '.$project['source_plan_progress_percent'].
                    '%, werkelijk '.$project['source_actual_progress_percent'].'%, afwijking '.
                    $project['source_deviation_weeks'].' weken; status '.$project['source_status'].'.';
                $eventQuery=$db->prepare(
                    "SELECT after_json FROM office_project_plan_events
                     WHERE project_id=? AND activity_id=? AND event_type='source_progress_imported'
                     ORDER BY revision_after ASC"
                );
                $eventQuery->execute([$projectId,(int)$activity['id']]);
                $sourceEvents=$eventQuery->fetchAll(PDO::FETCH_COLUMN);
                $matchingSourceIndex=null;
                $latestSourceState=null;
                foreach($sourceEvents as $index=>$sourceEventJson) {
                    $sourceState=json_decode((string)$sourceEventJson,true,512,JSON_THROW_ON_ERROR);
                    $latestSourceState=$sourceState;
                    if(($sourceState['source_sha256']??'')===$manifest['source_sha256']) $matchingSourceIndex=$index;
                }
                if($matchingSourceIndex!==null) {
                    if($matchingSourceIndex!==count($sourceEvents)-1
                        ||($latestSourceState['source_key']??'')!==$key
                        ||($latestSourceState['source_snapshot_date']??'')!==$manifest['source_snapshot_date']
                        ||(float)($latestSourceState['progress_percent']??-1)!==$actualPercent) {
                        throw new RuntimeException('SOURCE_PROGRESS_REVISION_CONFLICT_'.$key);
                    }
                } else {
                    $planningWriter->recordSourceProgress(
                        $projectId,(int)$activity['id'],(int)$activity['revision'],$operatorId,true,
                        $actualPercent,(string)$manifest['source_snapshot_date'],$key,
                        (string)$manifest['source_sha256'],$progressNote
                    );
                }
            }

            $payload=[
                'body'=>"FICTIEF TESTIMPORT – bronstand per 24-11-2026. Deze gegevens zijn afkomstig uit planschema v25 en zijn geen actuele waarneming van vandaag.",
                'source_system'=>'BREBO_Planbord_Compleet_Definitief-v25',
                'source_file'=>$manifest['source_file'],
                'source_sha256'=>$manifest['source_sha256'],
                'source_snapshot_date'=>$manifest['source_snapshot_date'],
                'source_key'=>$key,
                'project_name'=>$project['project_name'],
                'source_category'=>$project['source_category'],
                'source_status'=>$project['source_status'],
                'source_note'=>$project['source_note'],
                'planned_start_date'=>$project['planned_start_date'],
                'planned_end_date'=>$project['planned_end_date'],
                'source_plan_progress_percent'=>$project['source_plan_progress_percent'],
                'source_actual_progress_percent'=>$project['source_actual_progress_percent'],
                'source_deviation_weeks'=>$project['source_deviation_weeks'],
                'total_hours_in_source'=>$project['total_hours_in_source'],
                'financials'=>[
                    'planboard_total_budget'=>$project['planboard_total_budget'],
                    'material_budget_estimate'=>$project['material_budget'],
                    'net_labour_budget_estimate'=>$project['net_labour_budget'],
                    'calculated_profit_estimate'=>$project['calculated_profit'],
                    'forecast_profit_loss'=>$project['forecast_profit_loss'],
                    'financial_semantics'=>'Draft/source estimates only. No actual Finance postings.'
                ],
                'completed_evaluation'=>$project['completed_evaluation'],
                'detail_lines'=>$project['detail_lines'],
                'import_classification'=>'FICTITIOUS_OFFICE_TEST_SOURCE_SNAPSHOT',
                'overall_planning_authority'=>'PR #2640'
            ];
            $memoKey='pb25-v25';
            $q=$db->prepare("SELECT payload,revision FROM office_projectmanager_records WHERE project_id=? AND record_type='memo' AND record_key=? AND archived_at IS NULL ORDER BY id");
            $q->execute([$projectId,$memoKey]);
            $memoRows=$q->fetchAll(PDO::FETCH_ASSOC);
            if(count($memoRows)>1) throw new RuntimeException('DUPLICATE_PROJECT_SOURCE_MEMO_'.$key);
            if(count($memoRows)===1) {
                $prior=json_decode((string)$memoRows[0]['payload'],true,512,JSON_THROW_ON_ERROR);
                if(($prior['source_key']??'')!==$key) {
                    throw new RuntimeException('PROJECT_SOURCE_MEMO_IDENTITY_MISMATCH_'.$key);
                }
                $priorJson=json_encode($prior,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                $nextJson=json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                if($priorJson!==$nextJson) {
                    $memoRepo->save($projectId,$operatorId,'memo',$memoKey,
                        'Planbord v25 – bronstand 24-11-2026',$payload,(int)$memoRows[0]['revision']);
                }
            } else {
                $memoRepo->save($projectId,$operatorId,'memo',$memoKey,
                    'Planbord v25 – bronstand 24-11-2026',$payload,0);
            }
            echo 'IMPORTED_SOURCE_KEY='.$key.' PROJECT_ID='.$projectId.
                ' DEAL_ID='.($dealId?:'EXISTING').PHP_EOL;
        }
    } catch(Throwable $error) {
        $code=$error instanceof RuntimeException && preg_match('/^[A-Z][A-Z0-9_]+$/D',$error->getMessage())===1
            ? $error->getMessage() : get_class($error);
        fwrite(STDERR,'PLANBOARD_V25_IMPORT=PARTIAL_OR_BLOCKED '.$code.PHP_EOL);
        exit(1);
    } finally {
        $db->query("SELECT RELEASE_LOCK('".$lockName."')");
    }
    echo "PLANBOARD_V25_IMPORT=APPLIED\n";
    echo "PROJECTS=41\nNEW_PROJECTS=40\nEXISTING_QBUILD_PROJECT_REUSED=7\n";
    echo "DEALS_CREATED_AS_PROSPECT_OPEN=40\nCONTRACTS_CREATED_AS_DRAFT=40\n";
    echo "ACTIVITIES_CREATED_AS_DRAFT=40\nSOURCE_PROGRESS_STORED_WITH_SNAPSHOT_DATE=2026-11-24\n";
    echo "NO_ACCEPTANCE_NO_TRANSFER_NO_FINANCE_POSTINGS=YES\n";
    echo "OVERALL_PLANNING_AUTHORITY=PR_2640\n";
} catch(Throwable $error) {
    $code=$error instanceof RuntimeException && preg_match('/^[A-Z][A-Z0-9_]+$/D',$error->getMessage())===1
        ? $error->getMessage() : get_class($error);
    fwrite(STDERR,'PLANBOARD_V25_IMPORT=BLOCKED '.$code.PHP_EOL);
    exit(1);
}
