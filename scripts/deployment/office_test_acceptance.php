<?php
declare(strict_types=1);
require __DIR__.'/office_test_environment.php';
require __DIR__.'/office_test_seed.php';
require __DIR__.'/OfficeOnSiteRolloutReadiness.php';
set_exception_handler(static function (Throwable $error): void {
    $message=$error instanceof RuntimeException ? $error->getMessage() : get_class($error);
    fwrite(STDERR,'OFFICE_TEST_ACCEPTANCE_ERROR='.$message."\n");
    exit(1);
});
[$base,$configPath,$config,$active]=officeTestEnvironment();
if (($argv[1]??'')!=='OFFICE-TEST' || realpath($argv[2]??'')!==$active || !preg_match('~/release-ci-([0-9a-f]{40})/private$~D',$active,$match)) throw new RuntimeException('TEST_ACCEPTANCE_SCOPE_INVALID');
$db=officeTestDatabase($config);
$fixture=seedOfficeTest($db,$match[1]);
$id=$fixture['project_id'];
$url='https://brebobv.nl/office-test/projecten/detail?id='.$id.'&tab=werkvoorbereiding';
$login='https://brebobv.nl/office-test/inloggen';
$handles=[];$jars=[];$accepted=false;$revokedSessionsOk=true;
function ensureTest(bool $ok,string $name): void { if (!$ok) throw new RuntimeException('ACCEPTANCE_FAILED='.$name); echo 'ACCEPTANCE_PASS='.$name."\n"; }
function requestTest(CurlHandle $h,string $url,?array $post=null): array {
    // Bound the acceptance burst on shared hosting; do not retry failed requests.
    usleep(350000);
    curl_setopt_array($h,[CURLOPT_URL=>$url,CURLOPT_POST=>$post!==null,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_TIMEOUT=>30,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    if ($post!==null) curl_setopt_array($h,[CURLOPT_POSTFIELDS=>http_build_query($post),CURLOPT_HTTPHEADER=>['Origin: https://brebobv.nl','Content-Type: application/x-www-form-urlencoded']]);
    else curl_setopt($h,CURLOPT_HTTPHEADER,[]);
    $response=curl_exec($h);
    if ($response===false) throw new RuntimeException('ACCEPTANCE_HTTP_TRANSPORT_FAILED');
    $status=curl_getinfo($h,CURLINFO_RESPONSE_CODE);$headerSize=curl_getinfo($h,CURLINFO_HEADER_SIZE);
    if ($status === 503) echo 'FIXTURE_HTTP_503_RESPONSE=' . substr(preg_replace('/\s+/',' ',strip_tags(substr($response,$headerSize))),0,180) . "\n";
    return [$status,substr($response,$headerSize),substr($response,0,$headerSize)];
}
function csrfTest(string $html): string {
    if (!preg_match('/name="csrf_token"\s+value="([a-f0-9]{64})"/',$html,$m)) throw new RuntimeException('ACCEPTANCE_CSRF_FORM_MISSING');
    return $m[1];
}
function dossierTest(PDO $db,int $project): array {
    $q=$db->prepare('SELECT * FROM office_project_start_dossiers WHERE project_id=?');$q->execute([$project]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new RuntimeException('ACCEPTANCE_DOSSIER_MISSING');return $row;
}
function postTest(CurlHandle $h,string $url,PDO $db,int $project,string $action,array $extra=[],array $expected=[303]): void {
    [$get,$html]=requestTest($h,$url);ensureTest($get===200,'form_'.$action);
    $row=dossierTest($db,$project);
    $post=array_merge(['csrf_token'=>($expected===[403]?str_repeat('a',64):csrfTest($html)),'dossier_id'=>$row['id'],'expected_revision'=>$row['revision'],'kickstart_action'=>$action],$extra);
    [$status]=requestTest($h,$url,$post);
    if ($status === 503) {
        // Diagnose only the bounded fictitious fixture through the same domain adapter.
        global $fixture, $handles, $active;
        $role=array_search($h,$handles,true);
        if ($role==='leader' && $project===$fixture['project_id']) {
            foreach (['Policy','Repository','QuestionsRepository','ActionHandler'] as $class) require_once $active.'/src/Project/OfficeProjectKickstart'.$class.'.php';
            try {
                (new \Brebo\Office\Project\OfficeProjectKickstartActionHandler(new \Brebo\Office\Project\OfficeProjectKickstartRepository($db),new \Brebo\Office\Project\OfficeProjectKickstartQuestionsRepository($db)))
                    ->handle($post,['actor_user_id'=>(int)$fixture['users']['leader']['id'],'authorized_dossier_id'=>(int)$row['id'],'csrf_token'=>$post['csrf_token'],'can_edit'=>true,'can_submit'=>true,'can_approve'=>true]);
                echo "FIXTURE_DIAGNOSTIC=CLI_PASS_HTTP_FAILED\n";
            } catch (\Throwable $error) {
                echo 'FIXTURE_DIAGNOSTIC='.get_class($error).': '.$error->getMessage()."\n";
            }
        }
    }
    ensureTest(in_array($status,$expected,true),$action.'_http_'.$status);
}
try {
    require_once $active.'/src/Approval/OfficeInnovationIdeaSchema.php';
    if (\Brebo\Office\Approval\OfficeInnovationIdeaSchema::ready($db)) {
        require_once $active.'/scripts/deployment/office_test_innovation_idea_acceptance.php';
        officeTestInnovationIdeaAcceptance($db,$fixture);
    } elseif (($config['OFFICE_TEST_INNOVATION_IDEAS_ENABLED']??'')==='enabled') {
        throw new RuntimeException('INNOVATION_IDEA_SCHEMA_NOT_READY_WHILE_FEATURE_ENABLED');
    }

    // Deployment acceptance must prove the new OnSite rejection ledger exists
    // and its verified flag is active. No employee sessions are fabricated.
    $onsiteColumns=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_onsite_rejection_reasons'
        ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
    ensureTest($onsiteColumns===['decision_reference','reason','recorded_at'],'onsite_rejection_schema_verified');
    ensureTest(($config['OFFICE_TEST_ONSITE_REJECTION_SCHEMA_VERIFIED']??'')==='enabled','onsite_rejection_flag_enabled');
    // Actual labour ledger may be prepared without enabling monetary postings.
    $labourExpected=[
        'office_inzet_actual_labour_costs'=>['id','approved_hours_id','project_id','person_id','work_date','approved_seconds','hourly_rate_cents','amount_cents','source_sha256','recorded_at'],
        'office_inzet_actual_labour_rates'=>['id','project_id','person_id','valid_from','valid_until','hourly_rate_cents','authorized_by','authorized_at','revoked_at'],
    ];
    $labourColumns=$db->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION");
    foreach ($labourExpected as $table=>$columns) {
        $labourColumns->execute([$table]);
        ensureTest($labourColumns->fetchAll(PDO::FETCH_COLUMN)===$columns,'actual_labour_schema_'.$table);
    }
    $labourUnique=$db->query("SELECT COUNT(*) FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_inzet_actual_labour_costs'
        AND INDEX_NAME='uq_actual_labour_approval' AND COLUMN_NAME='approved_hours_id' AND NON_UNIQUE=0")->fetchColumn();
    ensureTest((int)$labourUnique===1,'actual_labour_unique_approval');
    echo 'ACTUAL_LABOUR_POSTING_FLAG='.(($config['OFFICE_TEST_ACTUAL_LABOUR_COST_POSTING_ENABLED']??'')==='enabled'?'enabled':'disabled')."\\n";

    $onsiteReadiness=OfficeOnSiteRolloutReadiness::inspect($db);
    if ($onsiteReadiness['four_eyes_readiness']==='READY_FOR_CONTROLLED_TRIAL') {
        ensureTest(($config['OFFICE_TEST_ONSITE_FOUR_EYES_REQUIRED']??'')==='enabled','onsite_four_eyes_controlled_test_active');
    }
    echo 'ONSITE_HOURS_APPROVAL_ENABLED='.(($config['OFFICE_TEST_ONSITE_HOURS_APPROVAL_ENABLED']??'')==='enabled'?'yes':'no')."\\n";
    echo 'ONSITE_FOUR_EYES_ENABLED='.(($config['OFFICE_TEST_ONSITE_FOUR_EYES_REQUIRED']??'')==='enabled'?'yes':'no')."\\n";
    echo 'ONSITE_ACTUAL_LABOUR_COST_ENABLED='.(($config['OFFICE_TEST_ACTUAL_LABOUR_COST_POSTING_ENABLED']??'')==='enabled'?'yes':'no')."\\n";
    $repeat=seedOfficeTest($db,$match[1]);
    ensureTest($repeat['project_id']===$fixture['project_id'],'seed_idempotent');
    $fixture=$repeat;
    $anonymous=curl_init();[$status,$body,$headers]=requestTest($anonymous,$url);ensureTest($status===302 && str_contains($headers,'/office-test/inloggen'),'anonymous_redirect');
    [$status,$body,$headers]=requestTest($anonymous,'https://brebobv.nl/office-test/finance');
    ensureTest($status===302 && str_contains($headers,'/office-test/inloggen'),'finance_anonymous_redirect');
    [$status]=requestTest($anonymous,$login,['username'=>'invalid','password'=>'invalid']);ensureTest($status===403,'login_csrf_rejected');
    foreach ($fixture['users'] as $role=>$user) {
        $jar=tempnam($base,'ci-cookie-');chmod($jar,0600);$jars[]=$jar;
        $h=curl_init();curl_setopt_array($h,[CURLOPT_COOKIEFILE=>$jar,CURLOPT_COOKIEJAR=>$jar]);$handles[$role]=$h;
        [$status,$html]=requestTest($h,$login);ensureTest($status===200,'login_form_'.$role);
        [$status]=requestTest($h,$login,['csrf_token'=>csrfTest($html),'username'=>$user['username'],'password'=>$user['password']]);ensureTest(in_array($status,[302,303],true),'login_'.$role);
        [$status,$html]=requestTest($h,$url);ensureTest($status===($role==='outsider'?404:200),'project_acl_'.$role);
    }
    $leader=$handles['leader'];$reviewer=$handles['reviewer'];$reader=$handles['reader'];
    require __DIR__.'/office_test_dashboard_acceptance.php';
    $financeUrl='https://brebobv.nl/office-test/finance';
    foreach ([$financeUrl,$financeUrl.'?project_id='.$id] as $financeCheckUrl) {
        [$status,$financeHtml]=requestTest($leader,$financeCheckUrl);
        if ($status===503) {
            // Reproduce only the bounded fixture read; log error location, no records or secrets.
            foreach ($config as $key=>$value) if (is_string($value)) putenv($key.'='.$value);
            try {
                require_once $active.'/src/Finance/bootstrap.php';
                $source=\Brebo\Office\Finance\OfficeFinanceReadConnection::fromEnvironment();
                $financeData=(new \Brebo\Office\Finance\OfficeFinanceApplication($db,$source,$config['OFFICE_FINANCE_TABLE_PREFIX']??''))->read($fixture['users']['leader']['id'],null,str_contains($financeCheckUrl,'project_id=')?$id:null);
                $financeData['registered_drafts']=(new \Brebo\Office\Finance\OfficeFinanceDraftRegister($db))->visible($fixture['users']['leader']['id'],str_contains($financeCheckUrl,'project_id=')?$id:null);
                \Brebo\Office\Finance\OfficeFinanceView::render($financeData,'dashboard','',1,'');
                echo "FINANCE_FIXTURE_DIAGNOSTIC=CLI_PASS_HTTP_FAILED\n";
            } catch (Throwable $financeError) {
                echo 'FINANCE_FIXTURE_DIAGNOSTIC='.get_class($financeError).' code='.(string)$financeError->getCode().' file='.basename($financeError->getFile()).' line='.$financeError->getLine()."\n";
            }
        }
        ensureTest($status===200 && str_contains($financeHtml,'Finance') && !str_contains($financeHtml,'Finance is tijdelijk niet beschikbaar.'),'finance_dashboard_http_'.(str_contains($financeCheckUrl,'project_id=')?'project':'all'));
    }
    [$status]=requestTest($reader,$financeUrl);ensureTest($status===403,'finance_reader_acl_denied');
    ensureTest(str_contains($financeHtml,'href="/office-test/finance/verkoop"') && str_contains($financeHtml,'href="/office-test/finance/administratie"') && str_contains($financeHtml,'office-global-nav-v2'),'finance_restored_navigation');
    $contractUrl='https://brebobv.nl/office-test/projecten/detail?id='.$id.'&tab=werkbegroting';
    [$status,$contractHtml]=requestTest($leader,$contractUrl);
    ensureTest($status===200 && preg_match('/name="csrf" value="([a-f0-9]{64})"/',$contractHtml,$contractCsrf)===1 && str_contains($contractHtml,'create_project_contract'),'project_contract_controls');
    $contractPost=['action'=>'create_project_contract','csrf'=>$contractCsrf[1],'contract_number'=>'FICTIEF-CI-FINANCE','client_name'=>'FICTIEVE acceptatieklant','amount'=>'1.234,56'];
    [$status]=requestTest($leader,$contractUrl,array_replace($contractPost,['csrf'=>str_repeat('0',64)]));ensureTest($status===403,'project_contract_csrf_denied');
    [$status]=requestTest($reader,$contractUrl,$contractPost);ensureTest($status===403,'project_contract_reader_denied');
    $q=$db->prepare('SELECT id,contract_amount FROM office_project_contracts WHERE office_project_id=? AND contract_number=?');$q->execute([$id,$contractPost['contract_number']]);$contract=$q->fetch(PDO::FETCH_ASSOC);
    if (!$contract) {[$status]=requestTest($leader,$contractUrl,$contractPost);ensureTest($status===303,'project_contract_created');$q->execute([$id,$contractPost['contract_number']]);$contract=$q->fetch(PDO::FETCH_ASSOC);}
    ensureTest($contract && (string)$contract['contract_amount']==='1234.56','project_contract_decimal_persisted');
    $termPost=['action'=>'create_project_term','csrf'=>$contractCsrf[1],'contract_id'=>$contract['id'],'term_number'=>'1','description'=>'FICTIEF acceptatietermijn','amount'=>'123,45'];
    $q=$db->prepare('SELECT amount FROM office_project_terms WHERE contract_id=? AND term_number=1');$q->execute([$contract['id']]);$termAmount=$q->fetchColumn();
    if ($termAmount===false) {[$status]=requestTest($leader,$contractUrl,$termPost);ensureTest($status===303,'project_term_created');$q->execute([$contract['id']]);$termAmount=$q->fetchColumn();}
    ensureTest((string)$termAmount==='123.45','project_term_decimal_persisted');
    // Recovered native screens are required acceptance, not just a healthy dashboard.
    foreach (['/finance/verkoop','/finance/verkoop?new=1','/finance/administratie'] as $path) {
        [$status,$screen]=requestTest($leader,'https://brebobv.nl/office-test'.$path);
        ensureTest($status===200 && str_contains($screen,'data-office-theme="brebo-2026"'),'native_finance_screen_'.rawurlencode($path));
        [$status]=requestTest($reader,'https://brebobv.nl/office-test'.$path);
        ensureTest($status===403,'native_finance_reader_denied_'.rawurlencode($path));
    }
    foreach (['purchases','hours','payments','planning','review','customers'] as $tab) {
        [$status]=requestTest($leader,$financeUrl.'/administratie?tab='.$tab);
        ensureTest($status===200,'finance_administration_tab_'.$tab);
    }
    foreach (['/','/projecten','/projecten?view=gantt','/projecten?view=kanban','/gebouwen','/documenten','/personeel/medewerkers','/crm/relaties','/crm/aanvragen'] as $path) {
        [$status,$screen]=requestTest($leader,'https://brebobv.nl/office-test'.$path);
        // Module-specific ACL is retained. Report denied routes separately, reject missing/broken routes.
        ensureTest(in_array($status,[200,403],true),'office_route_'.rawurlencode($path).'_http_'.$status);
        if ($status===200) ensureTest(str_contains($screen,'data-office-theme="brebo-2026"') && substr_count($screen,'class="office-app-bar"')===1,'office_theme_'.rawurlencode($path));
    }
    foreach (['overzicht','planning','arbeid','werkbegroting','werkvoorbereiding','uitvoering'] as $tab) {
        [$status,$screen]=requestTest($leader,'https://brebobv.nl/office-test/projecten/detail?id='.$id.'&tab='.$tab);
        ensureTest($status===200 && str_contains($screen,'office-dossier-nav'),'project_tab_'.$tab);
    }
    echo 'OFFICE_TEST_FINANCE_URL='.$financeUrl."\n";
    [$status,$html]=requestTest($leader,$url);$csrf=csrfTest($html);
    [$status]=requestTest($leader,$url,['csrf_token'=>$csrf,'kickstart_action'=>'create_dossier']);ensureTest($status===303,'create_dossier');
    $row=dossierTest($db,$id);ensureTest((int)$row['project_leader_user_id']===(int)$fixture['users']['leader']['id'],'stored_leader');
    postTest($reader,$url,$db,$id,'approve',[],[403]);
    postTest($leader,$url,$db,$id,'approve',['csrf_token'=>str_repeat('0',64)],[403,409]);
    postTest($leader,$url,$db,$id,'start_execution',[],[409]);
    $items=array_fill_keys(['bouwplaatsdocumenten','werkinstructie','projectteam','logistiek_deelleveringen','kickstart_verslag','open_punten_beoordeeld'],'1');
    postTest($leader,$url,$db,$id,'save_checklist',['items'=>$items,'critical_open_points'=>'0']);
    $saved=dossierTest($db,$id);ensureTest(json_decode($saved['items_json'],true)['projectteam']===true,'database_save_and_read');
    postTest($leader,$url,$db,$id,'save_checklist',['items'=>$items,'critical_open_points'=>'0']);
    ensureTest((int)dossierTest($db,$id)['revision']===(int)$saved['revision'],'unchanged_save_preserves_revision');
    postTest($leader,$url,$db,$id,'save_checklist',['items'=>$items,'critical_open_points'=>'0','expected_revision'=>'1'],[409]);
    postTest($leader,$url,$db,$id,'add_question',['question'=>'FICTIEF: deellevering afgestemd?','answer'=>'Ja, fictief levervenster','decision'=>'Akkoord','owner_user_id'=>$fixture['users']['reviewer']['id'],'due_date'=>'2026-12-01']);
    postTest($leader,$url,$db,$id,'submit_for_approval');
    postTest($leader,$url,$db,$id,'approve');
    postTest($leader,$url,$db,$id,'approve',[],[409]);
    postTest($reviewer,$url,$db,$id,'reject',['note'=>''],[409]);
    postTest($reviewer,$url,$db,$id,'reject',['note'=>'FICTIEVE afwijzing voor acceptatie']);
    ensureTest(dossierTest($db,$id)['status']==='changes_requested','rejection_persisted');
    postTest($leader,$url,$db,$id,'submit_for_approval');postTest($leader,$url,$db,$id,'approve');postTest($reviewer,$url,$db,$id,'approve');
    ensureTest(dossierTest($db,$id)['status']==='released','independent_release');
    postTest($leader,$url,$db,$id,'start_execution');
    $q=$db->prepare('SELECT status FROM office_projects WHERE id=?');$q->execute([$id]);ensureTest($q->fetchColumn()==='active','execution_status_persisted');
    postTest($leader,$url,$db,$id,'save_checklist',['items'=>$items,'critical_open_points'=>'1']);
    postTest($leader,$url,$db,$id,'start_execution',[],[409]);ensureTest(dossierTest($db,$id)['status']==='draft','revision_revokes_release');
    $q->execute([$id]);ensureTest($q->fetchColumn()==='preparation','revision_blocks_execution_status');
    postTest($leader,$url,$db,$id,'submit_for_approval',[],[409]);
    postTest($leader,$url,$db,$id,'save_checklist',['items'=>$items,'critical_open_points'=>'0']);
    postTest($leader,$url,$db,$id,'submit_for_approval');postTest($leader,$url,$db,$id,'approve');postTest($reviewer,$url,$db,$id,'approve');
    [$status,$html]=requestTest($leader,$url);ensureTest($status===200 && str_contains($html,'FICTIEF: deellevering afgestemd?') && str_contains($html,'Uitvoering starten'),'final_render_and_controls');
    echo 'OFFICE_TEST_ACCEPTANCE_PROJECT='.$id."\n";
    require_once __DIR__.'/office_test_budget_acceptance.php';
    $supplier=budgetSourceAcceptance($db,$active,$fixture,$match[1]);
    budgetProcurementAcceptance($db,$active,$fixture,$supplier);
    budgetLabourAcceptance($db,$active,$fixture,$leader,$reader);
    $budgetUrl='https://brebobv.nl/office-test/projecten/detail?id='.$id.'&tab=werkbegroting';
    [$status,$budgetHtml]=requestTest($leader,$budgetUrl);
    ensureTest($status===200 && str_contains($budgetHtml,'class="office-work-budget"')
        && str_contains($budgetHtml,'Nog niet beschikbaar')
        && !str_contains($budgetHtml,'Werkbegroting tijdelijk niet beschikbaar'),'native_work_budget_http');
    foreach (['locked'=>'Vergrendelde werkbegroting #','baseline_494_32'=>'€ 494,32',
        'procurement_120'=>'€ 120,00','labour_255'=>'€ 255,00','remaining_34_32'=>'€ 34,32'] as $name=>$marker) {
        ensureTest(str_contains($budgetHtml,$marker),'budget_http_render_'.$name);
    }
    ensureTest(str_contains($budgetHtml,'<strong>Geboekte kosten</strong><span>Nog niet beschikbaar</span>')
        && str_contains($budgetHtml,'Een inkoopopdracht is geen betaling.'),'budget_missing_finance_is_unknown');
    [$status,$controlHtml]=requestTest($leader,'https://brebobv.nl/office-test/projecten/detail?id='.$id.'&tab=overzicht');
    ensureTest($status===200 && str_contains($controlHtml,'Projectbewaking') && str_contains($controlHtml,'€ 494,32')
        && str_contains($controlHtml,'€ 255,00'),'budget_project_control_same_sources');
    [$status,$deniedHtml]=requestTest($reader,$budgetUrl);
    ensureTest($status===200 && !str_contains($deniedHtml,'class="office-work-budget"')
        && str_contains($deniedHtml,'Finance-leesrechten'),'work_budget_finance_acl');
    [$status]=requestTest($handles['outsider'],$budgetUrl);
    ensureTest($status===404,'work_budget_project_acl');
    echo 'OFFICE_TEST_WORK_BUDGET_URL='.$budgetUrl."\n";
    $accepted=true;
} finally {
    foreach ($fixture['users'] as $user) {
        $q=$db->prepare('UPDATE office_operator_accounts SET active=0 WHERE id=? AND username=?');$q->execute([$user['id'],$user['username']]);
        $q=$db->prepare('UPDATE office_operator_sessions SET revoked_at=CURRENT_TIMESTAMP WHERE operator_id=? AND revoked_at IS NULL');$q->execute([$user['id']]);
    }
    if ($accepted) foreach ($handles as $role=>$h) {
        try { [$status]=requestTest($h,$url); $ok=$status===302; }
        catch (Throwable $ignored) { $ok=false; }
        $revokedSessionsOk=$revokedSessionsOk && $ok;
        if ($ok) echo 'ACCEPTANCE_PASS=session_revoked_'.$role."\n";
    }
    foreach ($handles as $h) curl_close($h);
    foreach ($jars as $jar) @unlink($jar);
}

ensureTest($revokedSessionsOk,'revoked_session_access_denied');
echo "OFFICE_TEST_HTTP_FOUR_EYES_ACCEPTANCE_PASS\n";
