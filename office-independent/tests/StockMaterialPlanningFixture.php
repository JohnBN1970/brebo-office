<?php
declare(strict_types=1);

use Brebo\Office\WorkingBudget\ProjectMaterialSchedule;
use Brebo\Office\Project\OfficeProjectPlanningWriter;

/** Real native planning ledger and current immutable material budget in disposable MariaDB. */
function stockMaterialPlanningFixture(PDO $db):void
{
    if($db->query('SELECT DATABASE()')->fetchColumn()!=='office_stock_ledger_ci')throw new RuntimeException('Wrong material planning fixture.');
    require_once dirname(__DIR__).'/src/WorkingBudget/ProjectMaterialSchedule.php';
    require_once dirname(__DIR__).'/src/Project/OfficeProjectPlanningPolicy.php';
    require_once dirname(__DIR__).'/src/Project/OfficeProjectPlanningWriter.php';
    $eventSchema=file_get_contents(dirname(__DIR__).'/schema/office-project-planning-events.sql');
    if(!is_string($eventSchema))throw new RuntimeException('Missing native planning audit schema.');
    foreach(array_filter(array_map('trim',explode(';',preg_replace('/--[^\n]*/','',$eventSchema)))) as $statement)$db->exec($statement);

    $db->exec("INSERT INTO office_projects VALUES(23,'Materiaalplanning fixture'),(24,'Ander project')");
    $db->exec("INSERT INTO office_project_memberships VALUES(23,10,'manage'),(23,31,'read'),(24,10,'manage')");
    $db->exec("INSERT INTO office_calc_crm_acceptance_transfers VALUES(23,23),(24,24)");
    $db->exec("INSERT INTO office_calc_work_budget_baselines VALUES(23,23,'2026-12-01 09:00:00',1),(24,24,'2026-12-01 09:00:00',1)");
    $db->exec("INSERT INTO office_calc_work_budget_lines VALUES(2301,23,'material',1,20.0000),(2302,23,'material',1,12.5000),
        (2303,23,'material',1,1.2345),(2304,23,'labour',1,12.0000),(2401,24,'material',1,5.0000)");
    $db->exec("INSERT INTO office_work_budget_material_identity(baseline_line_id,article_code,specification,unit)
        VALUES(2301,'KIT-01','300 ml','st'),(2302,'KIT-01','300 ml','st'),(2303,'KIT-01','300 ml','st'),(2401,'KIT-01','300 ml','st')");
    $db->exec("INSERT INTO office_project_wbs_nodes(id,project_id,code,title) VALUES(130,13,'WP-13','Werkpakket 13'),
        (230,23,'WP-23','Montage'),(240,24,'WP-24','Ander werkpakket')");
    $q=$db->prepare('INSERT INTO office_project_plan_activities(id,project_id,wbs_node_id,code,title,starts_at,ends_at,planned_minutes,status,revision,created_by,updated_by)
        VALUES(?,?,?,?,?,?,?,480,?,1,10,10)');
    foreach([
        [1301,13,130,'M13-A','Montage A','2027-03-22 07:00:00','2027-03-22 16:00:00','ready'],
        [1302,13,130,'M13-B','Montage B','2027-03-29 07:00:00','2027-03-29 16:00:00','planned'],
        [2301,23,230,'M23-A','Montage A','2027-03-22 07:00:00','2027-03-22 16:00:00','draft'],
        [2302,23,230,'M23-B','Montage B','2027-03-29 07:00:00','2027-03-29 16:00:00','planned'],
        [2303,23,230,'M23-C','Nog geen datum',null,null,'draft'],
        [2304,23,230,'M23-D','Afgerond','2027-03-05 07:00:00','2027-03-05 16:00:00','done'],
        [2401,24,240,'M24-A','Ander project','2027-03-22 07:00:00','2027-03-22 16:00:00','ready'],
    ] as $r)$q->execute($r);

    $keys=['OFFICE_BASE_PATH','OFFICE_TEST_STOCK_ENABLED','OFFICE_TEST_STOCK_SCHEMA_VERIFIED','OFFICE_TEST_STOCK_PLANNING_ENABLED','OFFICE_TEST_STOCK_PROCUREMENT_CONTROL_ENABLED'];
    $prior=[];foreach($keys as $key)$prior[$key]=getenv($key);
    $counts=static function()use($db):array{
        return array_map(static fn(string $table):int=>(int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn(),
            ['office_stock_events','office_work_budget_purchase_orders','office_work_budget_receipts','office_calc_work_budget_lines']);
    };
    $row=static function(array $view,int $id):array{
        foreach($view['rows'] as $r)if($r['baseline_line_id']===$id)return $r;
        throw new RuntimeException('Missing material row '.$id);
    };
    $schedule=new ProjectMaterialSchedule($db);
    try{
        putenv('OFFICE_BASE_PATH=/office-test');putenv('OFFICE_TEST_STOCK_ENABLED=enabled');
        putenv('OFFICE_TEST_STOCK_SCHEMA_VERIFIED=enabled');putenv('OFFICE_TEST_STOCK_PLANNING_ENABLED=disabled');
        stockReject(fn()=>$schedule->forProject(23,10),'Planning feature is opt-in');
        putenv('OFFICE_TEST_STOCK_PLANNING_ENABLED=enabled');
        $before=$counts();
        $view=$schedule->forProject(23,10);
        stockExpect(count($view['rows'])===3&&!$view['schedule_complete']&&!$view['automatic_purchase_allowed'],'Every material row once, not labour or arbitrary work package duplication');
        stockExpect($row($view,2301)['state']==='missing_assignment'&&$row($view,2301)['needed_on']===null,'No guessed need date for unmapped material');
        stockExpect($row($view,2303)['state']==='invalid_material','Unrepresentable fourth decimal is not rounded');
        stockReject(fn()=>$schedule->forProject(23,32),'No read without project membership');
        stockReject(fn()=>$schedule->assign(23,31,2301,2301,1,0,'Onbevoegd'),'Read-only member cannot assign');
        stockReject(fn()=>$schedule->assign(23,10,2301,2401,1,0,'Verkeerd project'),'Cross-project activity denied');
        stockReject(fn()=>$schedule->assign(23,10,2401,2301,1,0,'Andere begroting'),'Cross-project material denied');
        stockReject(fn()=>$schedule->assign(23,10,2303,2301,1,0,'Precisie'),'No assignment for unrepresentable material');
        stockReject(fn()=>$schedule->assign(23,10,2304,2301,1,0,'Arbeid'),'Labour cannot be allocated as material');
        stockReject(fn()=>$schedule->assign(23,10,2301,2304,1,0,'Afgerond'),'Closed activity cannot accept new assignment');
        stockReject(fn()=>$schedule->assign(23,10,2301,2301,2,0,'Verouderde bron'),'Expected current native plan revision mandatory');
        $a=$schedule->assign(23,10,2301,2301,1,0,'Volledige begrotingsregel aan montage A');
        stockExpect($a['revision']===1&&$a['needed_on']==='2027-03-22'&&!$a['technical_release_verified'],'Draft planning date comes from native activity, not invented release');
        stockReject(fn()=>$schedule->assign(23,10,2301,2302,1,0,'Verouderde koppeling'),'Stale assignment revision cannot overwrite');
        $schedule->assign(23,10,2302,2302,1,0,'Volledige regel aan montage B');
        $view=$schedule->forProject(23,31);
        stockExpect($row($view,2301)['state']==='draft_planning'&&$row($view,2301)['material']['quantity_milli']===20000,'Draft need date visible to read-only member but not released');
        stockExpect($row($view,2302)['state']==='scheduled'&&$row($view,2302)['material']['quantity_milli']===12500,'Exact other line linked to second activity');
        stockExpect(!$row($view,2302)['automatic_purchase_allowed'],'Planning review alone cannot order');
        // Use the actual native planning writer, not a copied date in stock.
        $writer=new OfficeProjectPlanningWriter($db);
        $revision=$writer->updateDraft(23,2301,1,10,true,['starts_at'=>'2027-03-26 07:00:00','ends_at'=>'2027-03-26 16:00:00']);
        stockExpect($revision===2,'Canonical planning writer changes dates and revision');
        $r=$row($schedule->forProject(23,10),2301);
        stockExpect($r['needed_on']==='2027-03-26'&&$r['revision_changed']&&$r['state']==='review_required','Live reschedule moves forecast date and requires fresh confirmation');
        stockReject(fn()=>$schedule->assign(23,10,2301,2301,1,1,'Oude datum'),'Old activity revision cannot be confirmed');
        $a=$schedule->assign(23,10,2301,2301,2,1,'Verschoven montage gecontroleerd');
        stockExpect($a['revision']===2&&$a['needed_on']==='2027-03-26','Reconfirmation records revised native plan');
        $schedule->assign(23,10,2301,2303,1,2,'Nog in te plannen');
        $r=$row($schedule->forProject(23,10),2301);
        stockExpect($r['state']==='missing_dates'&&$r['needed_on']===null,'Missing native dates remain unknown');
        $schedule->assign(23,10,2301,2302,1,3,'Nieuwe planning');
        stockExpect((int)$db->query('SELECT COUNT(*) FROM office_stock_material_plan_assignments WHERE baseline_line_id=2301')->fetchColumn()===1,'Whole line never allocated to two activities');
        stockExpect((int)$db->query('SELECT COUNT(*) FROM office_stock_material_plan_events WHERE baseline_line_id=2301')->fetchColumn()===4,'Every explicit assignment change audited');
        $db->exec("CREATE TRIGGER fixture_fail_material_plan BEFORE INSERT ON office_stock_material_plan_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture plan audit failure'");
        $failed=false;
        try{$schedule->assign(23,10,2301,2301,2,4,'Audit moet slagen');}catch(PDOException $e){$failed=true;}
        $db->exec('DROP TRIGGER fixture_fail_material_plan');
        stockExpect($failed&&(int)$db->query('SELECT activity_id FROM office_stock_material_plan_assignments WHERE baseline_line_id=2301')->fetchColumn()===2302,'Audit failure rolls back assignment');
        $db->exec("UPDATE office_project_plan_activities SET status='cancelled',revision=revision+1 WHERE id=2302");
        $r=$row($schedule->forProject(23,10),2301);
        stockExpect($r['state']==='closed_activity'&&$r['needed_on']===null,'Cancelled activity no longer supplies an actionable need date');
        $schedule->assign(13,10,13,1301,1,0,'Bestaande inkoop aan werkpakket gekoppeld');
        $r=$row($schedule->forProject(13,10),13);
        stockExpect($r['has_existing_purchase']&&$r['has_existing_stock_allocation'],'Existing order and reservation explicitly visible');
        stockReject(fn()=>$schedule->assign(13,10,13,1302,1,1,'Verplaatsing zonder reconciliatie'),'Covered material cannot be moved to another activity silently');
        $db->exec("UPDATE office_project_plan_activities SET starts_at='2027-03-24 07:00:00',ends_at='2027-03-24 16:00:00',revision=2 WHERE id=1301");
        $r=$row($schedule->forProject(13,10),13);
        stockExpect($r['needed_on']==='2027-03-24'&&$r['state']==='review_required'&&$r['has_existing_purchase'],'Reschedule warns with existing order intact');
        $db->exec("INSERT INTO office_module_permissions VALUES('10','stock','read')");
        putenv('OFFICE_TEST_STOCK_PROCUREMENT_CONTROL_ENABLED=enabled');
        $auto=(int)$db->query('SELECT order_id FROM office_stock_procurement_actions WHERE project_id=13 AND order_id IS NOT NULL')->fetchColumn();
        $findDelivery=static function(array $row,int $id):array{
            foreach($row['deliveries'] as $s)if($s['order_id']===$id)return $s;
            throw new RuntimeException('Missing canonical material delivery');
        };
        $r=$row($schedule->forProject(13,10),13);
        $s=$findDelivery($r,$auto);
        stockExpect($r['delivery_scope_complete']&&$s['open_milli']===49000&&$s['expected_on']==='2027-03-25'
            &&$s['risk']==='after_needed_date'&&$s['late_days']===1,'Supplier-confirmed remaining quantity and late arrival read directly into planning');
        stockExpect(!array_key_exists('unit_price_cents',$s)&&!array_key_exists('last_evidence',$s),'Resources sees no price or supplier evidence');
        $r=$row($schedule->forProject(13,31),13);
        stockExpect($findDelivery($r,$auto)['expected_on']==='2027-03-25','Read-only authorized project and Resources user sees operational date');
        $r=$row($schedule->forProject(13,30),13);
        stockExpect(!$r['delivery_scope_complete']&&$r['deliveries']===[],'Project access alone does not disclose Resources delivery data');
        $db->exec("UPDATE office_project_plan_activities SET starts_at='2027-03-26 07:00:00',ends_at='2027-03-26 16:00:00',revision=3 WHERE id=1301");
        $r=$row($schedule->forProject(13,10),13);
        stockExpect($findDelivery($r,$auto)['risk']==='expected_by_need'&&$r['state']==='review_required','Reschedule updates delivery risk without mutating supplier promise');
        $db->exec("UPDATE office_project_plan_activities SET starts_at='2027-03-24 07:00:00',ends_at='2027-03-24 16:00:00',revision=4 WHERE id=1301");
        stockExpect($findDelivery($row($schedule->forProject(13,10),13),$auto)['risk']==='after_needed_date','Earlier execution date restores late delivery warning');
        stockExpect($counts()===$before,'Planning changes do not write stock movements, order, receipt or budget');
        $db->exec("INSERT INTO office_calc_work_budget_baselines VALUES(25,23,NULL,2)");
        stockReject(fn()=>$schedule->forProject(23,10),'Newest unlocked budget blocks fallback to old planning basis');
        $db->exec("UPDATE office_calc_work_budget_baselines SET locked_at='2026-12-12 09:00:00' WHERE id=25");
        $db->exec("INSERT INTO office_calc_work_budget_lines VALUES(2501,25,'material',1,20.0000)");
        $db->exec("INSERT INTO office_work_budget_material_identity(baseline_line_id,article_code,specification,unit) VALUES(2501,'KIT-01','300 ml','st')");
        $view=$schedule->forProject(23,10);
        stockExpect($view['baseline_id']===25&&count($view['rows'])===1&&$row($view,2501)['state']==='missing_assignment','New locked budget needs fresh material mapping; old source is not copied');
        stockReject(fn()=>$schedule->assign(23,10,2301,2301,2,4,'Oude begroting'),'Old locked line cannot be newly assigned');
        $d=ProjectMaterialSchedule::deadlines('2027-03-22',7,3,2,'2027-03-10');
        stockExpect($d['deliver_by']==='2027-03-19'&&$d['order_by']==='2027-03-12'&&$d['review_by']==='2027-03-10'&&$d['review_due']&&!$d['order_overdue'],'Backward scheduling includes receipt buffer, supplier lead and review');
        $d=ProjectMaterialSchedule::deadlines('2027-03-26',7,3,2,'2027-03-10');
        stockExpect($d['order_by']==='2027-03-16'&&$d['review_by']==='2027-03-14','Reschedule recalculates dates; no order mutation');
        stockExpect(ProjectMaterialSchedule::deadlines('2027-03-22',7,3,2,'2027-03-13')['order_overdue'],'Missed deadline visibly flagged');
        stockExpect(ProjectMaterialSchedule::deadlines('2028-03-01',1,0,0,'2028-02-28')['order_by']==='2028-02-29','Calendar date arithmetic handles leap day');
        stockReject(fn()=>ProjectMaterialSchedule::deadlines('2027-02-30',7,0,0,'2027-02-01'),'Invalid calendar date rejected');
        stockReject(fn()=>ProjectMaterialSchedule::deadlines('2027-03-22',-1,0,0,'2027-03-10'),'Negative lead time rejected');
        echo "OFFICE_STOCK_MATERIAL_PLANNING=PASS\n";
        $beforeHttp=$GLOBALS['checks'];
        stockMaterialPlanningHttpFixture($db);
        echo "OFFICE_STOCK_MATERIAL_PLANNING_HTTP_CHECKS=".($GLOBALS['checks']-$beforeHttp)."\n";
    }finally{
        foreach($prior as $key=>$value)putenv($value===false?$key:$key.'='.$value);
    }
}

/** Existing Resources route, actual Office session and separate project ACL. */
function stockMaterialPlanningHttpFixture(PDO $db):void
{
    $db->exec("INSERT IGNORE INTO office_module_permissions VALUES('10','stock','read'),('30','stock','read')");
    $db->exec("INSERT INTO office_project_memberships VALUES(24,31,'read')");
    $dir=sys_get_temp_dir().'/stock-planning-http-'.bin2hex(random_bytes(6));
    if(!mkdir($dir,0700))throw new RuntimeException('Cannot create planning HTTP fixture.');
    $router=$dir.'/router.php';$target=realpath(dirname(__DIR__).'/public/office-stock.php');
    file_put_contents($router,"<?php\n\$_SERVER['HTTPS']='on';require ".var_export($target,true).";\n");
    $server=stream_socket_server('tcp://127.0.0.1:0',$err,$message);
    if($server===false)throw new RuntimeException('Cannot allocate local port.');
    $address=stream_socket_get_name($server,false);fclose($server);
    $secret=hash('sha256','fixture-stock-planning-csrf');$env=getenv();
    foreach([
        'OFFICE_BASE_PATH'=>'/office-test','OFFICE_PUBLIC_HOST'=>'stock.test',
        'OFFICE_TEST_STOCK_ENABLED'=>'enabled','OFFICE_TEST_STOCK_SCHEMA_VERIFIED'=>'enabled','OFFICE_STOCK_HTTP_FIXTURE'=>'enabled',
        'OFFICE_TEST_STOCK_CSRF_SECRET'=>$secret,'OFFICE_TEST_STOCK_PLANNING_ENABLED'=>'enabled','OFFICE_TEST_STOCK_PROCUREMENT_CONTROL_ENABLED'=>'enabled',
        'OFFICE_INTAKE_PDO_DSN'=>getenv('OFFICE_STOCK_CI_DSN'),'OFFICE_INTAKE_DB_USER'=>getenv('OFFICE_STOCK_CI_USER'),'OFFICE_INTAKE_DB_PASSWORD'=>getenv('OFFICE_STOCK_CI_PASSWORD'),
    ] as $key=>$value)$env[$key]=(string)$value;
    $process=proc_open([PHP_BINARY,'-S',$address,$router],[0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']],$pipes,null,$env);
    if(!is_resource($process))throw new RuntimeException('Cannot launch planning HTTP fixture.');
    fclose($pipes[0]);$path='/office-test/resources/voorraad';$detail=$path.'?view=planning&planning_project=24&plan_line=2401';
    $send=static function(?int $actor,string $route,?array $post=null,?string $origin='https://stock.test')use($address,$secret):array{
        $headers=['Host: stock.test'];
        $token=$actor===null?null:hash('sha256','stock-fixture-token-'.$actor);
        if($token!==null)$headers[]='Cookie: office_test_session='.$token;
        if($post!==null){
            $headers[]='Content-Type: application/x-www-form-urlencoded';
            if($origin!==null)$headers[]='Origin: '.$origin;
            if($token!==null&&!array_key_exists('csrf',$post))$post['csrf']=hash_hmac('sha256','stock:'.parse_url($route,PHP_URL_PATH).':'.hash('sha256',$token),$secret);
        }
        $context=stream_context_create(['http'=>['method'=>$post===null?'GET':'POST','header'=>implode("\r\n",$headers),
            'content'=>$post===null?'':http_build_query($post),'ignore_errors'=>true,'follow_location'=>0,'timeout'=>5]]);
        $body=@file_get_contents('http://'.$address.$route,false,$context);
        $response=$http_response_header??[];
        if($body===false||!isset($response[0])||!preg_match('/\s([0-9]{3})\s/',$response[0],$m))throw new RuntimeException('Planning HTTP fixture request failed.');
        return [(int)$m[1],$body,$response];
    };
    try{
        $ready=false;
        for($i=0;$i<80;$i++){if(($sock=@stream_socket_client('tcp://'.$address,$e,$s,.1))!==false){fclose($sock);$ready=true;break;}usleep(25000);}
        if(!$ready)throw new RuntimeException('Planning HTTP fixture did not start.');
        stockExpect($send(null,$detail)[0]===401,'Anonymous planning denied');
        stockExpect($send(32,$detail)[0]===403,'Stock read required');
        stockExpect($send(30,$detail)[0]===403,'Stock read without project membership cannot disclose material lines');
        [$status,$body]=$send(10,$detail);
        stockExpect($status===200&&str_contains($body,'Materiaalplanning per project')&&str_contains($body,'Nog koppelen')
            &&str_contains($body,'Koppeling opslaan')&&str_contains($body,'2401:1'),'Existing Resources route shows native project activity and exact assignment form');
        [$status,$body]=$send(31,$detail);
        stockExpect($status===200&&!str_contains($body,'Koppeling opslaan'),'Read-only project member sees no assignment form');
        $post=['action'=>'assign_planning','planning_project'=>24,'baseline_line'=>2401,'assignment_revision'=>0,'activity_binding'=>'2401:1','reason'=>'Beoordeelde projectactiviteit'];
        stockExpect($send(31,$path,$post)[0]===403,'Read-only member cannot assign by POST');
        stockExpect($send(10,$path,$post+['csrf'=>'invalid'])[0]===403,'Planning CSRF enforced');
        stockExpect($send(10,$path,$post,'https://other.test')[0]===403,'Planning origin enforced');
        stockExpect($send(10,'/office-test/instellingen/voorraad',$post)[0]===403,'Beheer cannot write operational planning assignment');
        stockExpect($send(10,$path,array_replace($post,['activity_binding'=>'1301:2']))[0]===422,'Cross-project activity rejected in Resources');
        stockExpect($send(10,$path,array_replace($post,['activity_binding'=>'2401:2']))[0]===422,'Stale plan revision rejected');
        stockExpect($send(10,$path,$post)[0]===303,'Project manager saves exact line assignment');
        stockExpect($send(10,$path,$post)[0]===422,'Stale assignment POST cannot duplicate or overwrite');
        [$status,$body]=$send(31,$path.'?view=planning&planning_project=24');
        stockExpect($status===200&&str_contains($body,'2027-03-22')&&str_contains($body,'Gepland')&&str_contains($body,'Dit scherm plaatst geen bestelling'),'Live need date is visible without order action');
        stockExpect((int)$db->query('SELECT COUNT(*) FROM office_stock_material_plan_events WHERE baseline_line_id=2401')->fetchColumn()===1,'One audit for successful assignment');
        stockExpect((int)$db->query('SELECT COUNT(*) FROM office_work_budget_purchase_orders WHERE project_id=24')->fetchColumn()===0,'Planning form does not create purchase');
        [$status,$body]=$send(31,$path.'?view=planning&planning_project=13');
        stockExpect($status===200&&str_contains($body,'Te laat voor planning: 2027-03-25')
            &&!str_contains($body,'Leverancier bevestiging L2'),'Resources renders actual late delivery without exposing supplier evidence');
        echo "OFFICE_STOCK_MATERIAL_PLANNING_HTTP=PASS\n";
    }catch(Throwable $e){
        if(is_file($dir.'/server.log'))fwrite(STDERR,substr((string)file_get_contents($dir.'/server.log'),-8000));throw $e;
    }finally{
        proc_terminate($process);proc_close($process);
        @unlink($router);@unlink($dir.'/server.log');@rmdir($dir);
    }
}
