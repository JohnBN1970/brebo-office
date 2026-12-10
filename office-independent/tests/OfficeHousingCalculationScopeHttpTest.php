<?php
declare(strict_types=1);

/** Real project route, native session, CSRF, revision and MariaDB scope persistence. */
require_once __DIR__.'/OfficeReportTestDatabase.php';
require_once __DIR__.'/OfficeHousingScopeFixture.php';
$database = OfficeReportTestDatabase::name();
if (getenv('OFFICE_REPORT_TEST_DB_HOST') !== '127.0.0.1'
    || !preg_match('/^brebo_report_studio_ci_[a-zA-Z0-9_]+$/D', $database)) {
    throw new RuntimeException('An explicit loopback CI database is required');
}
$db = OfficeReportTestDatabase::connect();
if ((int)$db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn() !== 0) {
    throw new RuntimeException('Housing scope HTTP fixture requires an empty CI database');
}
$root = dirname(__DIR__);
$dir = sys_get_temp_dir().'/office-housing-scope-http-'.bin2hex(random_bytes(8));
if (!mkdir($dir,0700)) throw new RuntimeException('Cannot create HTTP fixture directory');
$created = []; $process = null;
$assert = static function(bool $ok, string $reason): void { if (!$ok) throw new RuntimeException($reason); };
try {
    $created = OfficeHousingScopeFixture::create($db);
    $financial = OfficeHousingScopeFixture::financialSnapshot($db);
    $tokens = [];
    $session = $db->prepare('INSERT INTO office_operator_sessions VALUES (?,?,?,NULL)');
    foreach (['17','18','19','20','21','017','17x'] as $actor) {
        $tokens[$actor] = bin2hex(random_bytes(32));
        $session->execute([hash('sha256',$tokens[$actor]),$actor,gmdate('Y-m-d H:i:s',time()+3600)]);
    }
    file_put_contents($dir.'/router.php', '<?php $_SERVER["HTTPS"]="on"; require '.var_export($root.'/public/office-project.php',true).';');
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    $assert(is_resource($listener),'Cannot reserve HTTP listener');
    $address = stream_socket_get_name($listener,false); fclose($listener);
    $env = getenv();
    foreach (array_keys($env) as $key) if (str_starts_with($key,'OFFICE_')) unset($env[$key]);
    $env = array_merge($env,[
        'OFFICE_BASE_PATH'=>'/office-test','OFFICE_PUBLIC_HOST'=>$address,'OFFICE_PRIVATE_ROOT'=>$root,
        'OFFICE_CRM_SESSION_MODE'=>'enabled','OFFICE_NATIVE_PROJECTS_ENABLED'=>'enabled','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_HOUSING_TYPE_WRITE_ENABLED'=>'enabled','OFFICE_CALC_HOUSING_LINK_ENABLED'=>'enabled','OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_INTAKE_PDO_DSN'=>'mysql:host=127.0.0.1;dbname='.$database.';charset=utf8mb4',
        'OFFICE_INTAKE_DB_USER'=>(string)getenv('OFFICE_REPORT_TEST_DB_USER'),
        'OFFICE_INTAKE_DB_PASSWORD'=>(string)getenv('OFFICE_REPORT_TEST_DB_PASSWORD'),
    ]);
    $command = [PHP_BINARY];
    if (php_ini_loaded_file() !== false) array_push($command,'-c',php_ini_loaded_file());
    array_push($command,'-S',$address,$dir.'/router.php');
    $process = proc_open($command,[0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']],$pipes,$root,$env);
    $assert(is_resource($process),'Cannot start housing scope HTTP fixture'); fclose($pipes[0]);
    $ready = false;
    for ($attempt=0;$attempt<100;$attempt++) {
        $connection = @stream_socket_client('tcp://'.$address,$errno,$error,0.1);
        if ($connection !== false) { fclose($connection); $ready=true; break; }
        usleep(50000);
    }
    $assert($ready,'Housing scope HTTP fixture did not start');
    $request = static function(?string $actor, ?array $form=null, ?string $csrf=null, int $project=1) use ($address,$tokens): array {
        $cookies = [];
        if ($actor !== null) $cookies[]='office_test_session='.$tokens[$actor];
        if ($csrf !== null) $cookies[]='office_project_csrf='.$csrf;
        $headers = ['Cookie: '.implode('; ',$cookies)];
        if ($form !== null) $headers[]='Content-Type: application/x-www-form-urlencoded';
        $options=['method'=>$form===null?'GET':'POST','ignore_errors'=>true,'follow_location'=>0,'timeout'=>5,'header'=>implode("\r\n",$headers)];
        if ($form !== null) $options['content']=http_build_query($form);
        $body=file_get_contents('http://'.$address.'/office-test/projecten/detail?id='.$project.'&tab=gebouwen',false,stream_context_create(['http'=>$options]));
        if (!is_string($body)) throw new RuntimeException('Missing scope HTTP response');
        preg_match('/\s(\d{3})\s/',$http_response_header[0]??'',$match);
        return [(int)($match[1]??0),$body,$http_response_header??[]];
    };
    $counts = static fn(): array => [(int)$db->query('SELECT COUNT(*) FROM office_project_calculation_scopes')->fetchColumn(),(int)$db->query('SELECT COUNT(*) FROM office_building_audit_events')->fetchColumn()];
    $extractRevision = static function(string $body) use ($assert): string {
        $assert(preg_match('/name="scope_revision" value="([a-f0-9]{64})"/',$body,$match)===1,'Rendered scope form lacks revision');
        return $match[1];
    };
    $post = static function(int $expected, ?string $actor, array $form, string $csrf) use ($request,$assert): void {
        [$status,$body]=$request($actor,$form,$csrf);
        $assert($status===$expected,'Housing scope POST expected '.$expected.', got '.$status.': '.substr($body,0,180));
    };

    [$status] = $request(null); $assert($status===302,'Anonymous project request must return to login');
    [$status,$body] = $request('18');
    $assert($status===200 && !str_contains($body,'name="scope_revision"'),'Read-only project user must not receive writable scope forms');
    [$status,$body,$headers] = $request('17');
    $assert($status===200 && str_contains($body,'</html>') && str_contains($body,'Woning &lt;A&gt;'),'Real project page must render escaped housing types');
    $assert(preg_match('/^Set-Cookie: office_project_csrf=([a-f0-9]{64})/mi',implode("\n",$headers),$csrfMatch)===1,'Project page must issue CSRF cookie');
    $csrf=$csrfMatch[1]; $revision=$extractRevision($body);
    $form=['action'=>'bulk_create_housing_scopes','housing_type_ids'=>[1001,1002],'csrf'=>$csrf,'scope_revision'=>$revision];
    foreach (['18'=>403,'19'=>404,'20'=>302,'017'=>403,'17x'=>403] as $actor=>$status) $post($status,(string)$actor,$form,$csrf);
    $post(302,null,$form,$csrf);
    $post(403,'17',array_replace($form,['csrf'=>str_repeat('0',64)]),$csrf);
    $post(409,'17',array_replace($form,['scope_revision'=>'']),$csrf);
    $post(422,'17',array_replace($form,['housing_type_ids'=>[1011,2001]]),$csrf);
    $post(422,'17',array_replace($form,['housing_type_ids'=>[1021]]),$csrf);
    $assert($counts()===[0,0],'Rejected real HTTP preparation must leave no partial scope or audit');
    $post(303,'17',$form,$csrf);
    $assert($counts()===[2,2],'Native bulk POST did not persist both scopes and audits');
    $assert(OfficeHousingScopeFixture::financialSnapshot($db)===$financial,'Preparation must preserve existing financial/source records');
    $preparedScope=(int)$db->query('SELECT id FROM office_project_calculation_scopes WHERE housing_type_id=1001')->fetchColumn();
    $db->prepare("INSERT INTO office_scope_quantity_lines VALUES (1,?,'Aa','Fictief kozijn','st',1.1250,123.45)")->execute([$preparedScope]);
    $financial['office_scope_quantity_lines']=$db->query('SELECT * FROM office_scope_quantity_lines')->fetchAll(PDO::FETCH_ASSOC);
    [$status,$body]=$request('17',null,$csrf); $current=$extractRevision($body);
    $assert($status===200 && $current!==$revision && str_contains($body,'Voorbereid'),'Prepared scopes must roundtrip with a new revision');
    $post(409,'17',array_replace($form,['housing_type_ids'=>[1011]]),$csrf);
    $link=['action'=>'link_housing_calculation','housing_type_id'=>1001,'calculation_id'=>9001,'csrf'=>$csrf,'scope_revision'=>$current];
    foreach ([41,9003,9004,9005] as $denied) $post(403,'17',array_replace($link,['calculation_id'=>$denied]),$csrf);
    $post(403,'21',$link,$csrf);
    $post(422,'17',array_replace($link,['housing_type_id'=>1011,'calculation_id'=>9002]),$csrf);
    $assert($counts()===[2,2],'Local Calc ID, missing explicit grant or unprepared scope bypassed the route');
    $post(303,'17',$link,$csrf);
    $stored=$db->query('SELECT calc_calculation_id FROM office_project_calculation_scopes WHERE housing_type_id=1001')->fetchColumn();
    $assert((int)$stored===9001 && $counts()===[2,3],'Link must persist exact Office identity 9001, not local calculations.id 41');
    [$status,$body]=$request('17',null,$csrf); $current=$extractRevision($body);
    $assert($status===200 && str_contains($body,'Gekoppeld; openen nog niet beschikbaar'),'Persisted link must render without claiming unsupported launch');
    $post(409,'17',$link,$csrf);
    $link['scope_revision']=$current;
    $post(303,'17',$link,$csrf);
    $post(422,'17',array_replace($link,['calculation_id'=>9002]),$csrf);
    $post(422,'17',array_replace($link,['housing_type_id'=>1002]),$csrf);
    $assert($counts()===[2,3],'Idempotent/rejected links must not duplicate audit or overwrite identity');
    $db->exec("UPDATE office_calc_project_access SET permission='read' WHERE calculation_id=9002 AND operator_id=17");
    $post(403,'17',array_replace($link,['housing_type_id'=>1002,'calculation_id'=>9002]),$csrf);
    $db->exec("UPDATE office_calc_project_access SET permission='manage' WHERE calculation_id=9002 AND operator_id=17");
    $db->exec("UPDATE office_project_memberships SET permission='read' WHERE project_id=1 AND operator_id='17'");
    $post(403,'17',$link,$csrf);
    $db->exec("UPDATE office_project_memberships SET permission='manage' WHERE project_id=1 AND operator_id='17'");
    $db->exec("CREATE TRIGGER reject_housing_audit BEFORE INSERT ON office_building_audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fictitious audit failure'");
    $post(503,'17',array_replace($link,['housing_type_id'=>1002,'calculation_id'=>9002]),$csrf);
    $db->exec('DROP TRIGGER reject_housing_audit');
    $assert($db->query('SELECT calc_calculation_id FROM office_project_calculation_scopes WHERE housing_type_id=1002')->fetchColumn()===null
        && $counts()===[2,3],'MariaDB audit failure must roll back the scope link');
    $assert(OfficeHousingScopeFixture::financialSnapshot($db)===$financial,'HTTP scope chain changed calculation/source identities, grants, quantities or financial rows');
    [$status]=$request('17',null,$csrf,2); $assert($status===404,'Project scope must not grant access to another project');
    echo "OFFICE_HOUSING_CALCULATION_SCOPE_HTTP_PASS\n";
} catch (Throwable $error) {
    if (is_file($dir.'/server.log')) fwrite(STDERR,(string)file_get_contents($dir.'/server.log'));
    throw $error;
} finally {
    if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    foreach (array_reverse($created) as $table) $db->exec('DROP TABLE `'.$table.'`');
    foreach (glob($dir.'/*')?:[] as $file) unlink($file);
    rmdir($dir);
}
