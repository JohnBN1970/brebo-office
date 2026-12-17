<?php
declare(strict_types=1);

/** Real Inzet handlers, session cookies and MariaDB; run before the report fixture bootstrap. */
require_once __DIR__.'/OfficeReportTestDatabase.php';
require_once __DIR__.'/../src/Buildings/OfficeBuildingSchema.php';
require_once __DIR__.'/../src/Buildings/OfficeBuildingZoneSchema.php';
require_once __DIR__.'/../src/Inzet/OfficeApprovedHoursDecisionSchema.php';
require_once __DIR__.'/../src/Inzet/OfficeApprovedHoursSchema.php';
require_once __DIR__.'/../src/Inzet/OfficeOnSiteRejectionReasonSchema.php';
require_once __DIR__.'/../src/Inzet/OfficeOnSiteReviewPresentation.php';

$database = OfficeReportTestDatabase::name();
if (getenv('OFFICE_REPORT_TEST_DB_HOST') !== '127.0.0.1'
    || !preg_match('/^brebo_report_studio_ci_[a-zA-Z0-9_]+$/D', $database)) {
    throw new RuntimeException('An explicit loopback CI database is required');
}
$db = OfficeReportTestDatabase::connect();
if ((int)$db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn() !== 0) {
    throw new RuntimeException('Inzet HTTP fixture requires an empty CI database');
}
$root = dirname(__DIR__);
$dir = sys_get_temp_dir().'/office-inzet-http-'.bin2hex(random_bytes(8));
if (!mkdir($dir, 0700)) throw new RuntimeException('Cannot create HTTP fixture directory');
$created = [];
$process = null;
$must = static function (bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
};
try {
    $schemas = [
        'office_operator_accounts' => 'CREATE TABLE office_operator_accounts (id VARCHAR(128) PRIMARY KEY,active TINYINT,can_edit_crm TINYINT)',
        'office_operator_sessions' => 'CREATE TABLE office_operator_sessions (token_hash CHAR(64) PRIMARY KEY,operator_id VARCHAR(128),expires_at DATETIME,revoked_at DATETIME NULL)',
        'office_projects' => 'CREATE TABLE office_projects (id BIGINT UNSIGNED PRIMARY KEY,code VARCHAR(32),title VARCHAR(255),status VARCHAR(32))',
        'office_project_memberships' => 'CREATE TABLE office_project_memberships (operator_id VARCHAR(128),project_id BIGINT UNSIGNED,permission VARCHAR(16))',
        'office_module_permissions' => 'CREATE TABLE office_module_permissions (operator_id VARCHAR(128),module VARCHAR(32),permission VARCHAR(32))',
        'office_onsite_event_inbox' => 'CREATE TABLE office_onsite_event_inbox (event_id VARCHAR(128) PRIMARY KEY,person_id BIGINT,project_id VARCHAR(128),zone_id VARCHAR(128),event_kind VARCHAR(8),occurred_at_utc VARCHAR(40))',
        'office_risks' => 'CREATE TABLE office_risks (id BIGINT UNSIGNED PRIMARY KEY)',
    ];
    $buildingSchema = \Brebo\Office\Buildings\OfficeBuildingSchema::statements();
    $schemas['office_buildings'] = $buildingSchema[0];
    $schemas['office_project_buildings'] = $buildingSchema[1];
    $schemas['office_building_zones'] = \Brebo\Office\Buildings\OfficeBuildingZoneSchema::statements()[0];
    foreach ($schemas as $table => $sql) {
        $db->exec($sql);
        $created[] = $table;
    }
    foreach (['deployment/hostinger/sql/office-project-wbs-rbs.sql','schema/office-project-planning.sql','schema/office-project-planning-events.sql'] as $schema) {
        $sql = preg_replace('/^--[^\n]*$/m', '', file_get_contents($root.'/'.$schema));
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $must(preg_match('/\ACREATE TABLE IF NOT EXISTS (office_project_[a-z_]+) /', $statement, $match)===1, 'Unexpected planning fixture DDL');
            $db->exec($statement);
            $created[] = $match[1];
        }
    }
    $db->exec("INSERT INTO office_operator_accounts VALUES ('17',1,0),('18',1,0),('19',1,0),('20',1,0),('017',1,0),('17x',1,0)");
    $db->exec("INSERT INTO office_projects VALUES (101,'FICT-101','Fictief Inzetproject','active'),(102,'FICT-102','Ander project','active')");
    $db->exec("INSERT INTO office_project_memberships VALUES ('17',101,'manage'),('18',101,'read'),('19',102,'manage'),('20',101,'manage')");
    $db->exec("INSERT INTO office_project_wbs_nodes(id,project_id,code,title) VALUES (51,101,'WP51','Montage testgebouw'),(52,102,'WP52','Andere projectscope')");
    $db->exec("INSERT INTO office_buildings (id,building_name,street_address,postal_code,city,latitude,longitude) VALUES
        (11,'Eerste testgebouw','Teststraat 11','1234 AB','Testplaats',51.5,4.3),
        (12,'Tweede testgebouw','Teststraat 12','1234 AB','Testplaats',52.25,5.25),
        (13,'Ander gebouw','Teststraat 13','1234 AB','Testplaats',53.5,6.5)");
    $db->exec('INSERT INTO office_project_buildings VALUES (101,11),(101,12),(102,13)');
    $insertEvent = $db->prepare('INSERT INTO office_onsite_event_inbox VALUES (?,?,?,?,?,?)');
    foreach ([
        ['visible-in',301,'101','zone-11','in','2026-11-16T08:00:00Z'],
        ['visible-out',301,'101','zone-11','out','2026-11-16T10:00:00Z'],
        ['long-in',301,'101','zone-11','in','2026-12-12T23:57:00Z'],
        ['long-out',301,'101','zone-11','out','2026-12-14T05:32:00Z'],
        ['hidden-in',999,'102','zone-13','in','2026-11-17T06:00:00Z'],
        ['hidden-out',999,'102','zone-13','out','2026-11-17T11:00:00Z'],
    ] as $event) $insertEvent->execute($event);
    $tokens = [];
    $insertSession = $db->prepare('INSERT INTO office_operator_sessions VALUES (?,?,?,NULL)');
    foreach (['17','18','19','20','017','17x'] as $operator) {
        $tokens[$operator] = bin2hex(random_bytes(32));
        $insertSession->execute([hash('sha256', $tokens[$operator]), $operator, gmdate('Y-m-d H:i:s', time()+3600)]);
    }

    // Load the actual public scripts. Only HTTPS termination is supplied by the loopback router.
    $router = '<?php $_SERVER["HTTPS"]="on"; $path=parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH); '
        .'$routes=["/office-test/projecten/detail"=>"office-project.php",'
        .'"/office-test/inzet/projectkaart"=>"office-onsite-project-map.php",'
        .'"/office-test/inzet/onsite/uren-beoordelen"=>"office-onsite-presence-review.php",'
        .'"/office-test/inzet/zone/aanmaken"=>"office-onsite-zone-create.php"]; '
        .'if(!isset($routes[$path])){http_response_code(404);exit;} '
        .'require '.var_export($root.'/public/', true).'.$routes[$path];';
    file_put_contents($dir.'/router.php', $router);
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    $must(is_resource($listener), 'Cannot reserve fixture listener');
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $env = getenv();
    foreach (array_keys($env) as $key) {
        if (str_starts_with($key, 'OFFICE_')) unset($env[$key]);
    }
    $env = array_merge($env, [
        'OFFICE_BASE_PATH'=>'/office-test', 'OFFICE_PUBLIC_HOST'=>$address, 'OFFICE_PRIVATE_ROOT'=>$root,
        'OFFICE_CRM_SESSION_MODE'=>'enabled',
        'OFFICE_ONSITE_SCHEMA_VERIFIED'=>'enabled', 'OFFICE_TEST_PRESENCE_REVIEW_ENABLED'=>'enabled',
        'OFFICE_TEST_ONSITE_HOURS_APPROVAL_ENABLED'=>'enabled','OFFICE_TEST_ONSITE_REJECTION_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_TEST_ONSITE_FOUR_EYES_REQUIRED'=>'enabled',
        'OFFICE_NATIVE_PROJECTS_ENABLED'=>'enabled', 'OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_TEST_PROJECT_MAP_COORDINATES_VERIFIED'=>'enabled', 'OFFICE_TEST_ZONE_WRITE_ENABLED'=>'enabled',
        'OFFICE_TEST_PROJECT_PLANNING_ENABLED'=>'enabled', 'OFFICE_TEST_WBS_RBS_ENABLED'=>'enabled',
        'OFFICE_INTAKE_PDO_DSN'=>'mysql:host=127.0.0.1;dbname='.$database.';charset=utf8mb4',
        'OFFICE_INTAKE_DB_USER'=>(string)getenv('OFFICE_REPORT_TEST_DB_USER'),
        'OFFICE_INTAKE_DB_PASSWORD'=>(string)getenv('OFFICE_REPORT_TEST_DB_PASSWORD'),
    ]);
    $process = proc_open([PHP_BINARY, '-S', $address, $dir.'/router.php'],
        [0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']], $pipes, $root, $env);
    $must(is_resource($process), 'Cannot start Inzet HTTP fixture');
    fclose($pipes[0]);
    $ready = false;
    for ($attempt=0; $attempt<100; $attempt++) {
        $connection = @stream_socket_client('tcp://'.$address, $errno, $error, 0.1);
        if ($connection !== false) { fclose($connection); $ready=true; break; }
        usleep(50000);
    }
    $must($ready, 'Inzet HTTP fixture did not start');
    $request = static function (string $path, ?string $operator, ?array $form=null, ?string $csrfCookie=null, ?string $origin=null) use ($address, $tokens): array {
        $cookies = [];
        if ($operator !== null) $cookies[] = 'office_test_session='.$tokens[$operator];
        if ($csrfCookie !== null) {
            $cookie = str_starts_with($path, '/office-test/inzet/onsite/uren-beoordelen') ? 'PHPSESSID' :
                (str_starts_with($path, '/office-test/projecten/detail') ? 'office_project_csrf' : 'office_zone_csrf');
            $cookies[] = $cookie.'='.$csrfCookie;
        }
        $headers = ['Cookie: '.implode('; ', $cookies)];
        if ($form !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            $headers[] = 'Origin: '.($origin ?? 'https://'.$address);
        }
        $options = ['method'=>$form===null?'GET':'POST', 'ignore_errors'=>true,
            'follow_location'=>0, 'timeout'=>5, 'header'=>implode("\r\n", $headers)];
        if ($form !== null) $options['content'] = http_build_query($form);
        $body = file_get_contents('http://'.$address.$path, false, stream_context_create(['http'=>$options]));
        if (!is_string($body)) throw new RuntimeException('Missing Inzet HTTP response');
        preg_match('/\s(\d{3})\s/', $http_response_header[0] ?? '', $match);
        return [(int)($match[1] ?? 0), $body, $http_response_header ?? []];
    };

    $hoursPath = '/office-test/projecten/detail?id=101&tab=arbeid-inzet&year=2026&week=47';
    foreach (['17','18'] as $operator) {
        [$status, $body] = $request($hoursPath, $operator);
        $must($status===200 && str_contains($body, '</html>'), 'Authenticated project detail did not render');
        foreach (['<td>301</td>','datetime="2026-11-16T08:00:00Z">16-11-2026 09:00</time>','datetime="2026-11-16T10:00:00Z">16-11-2026 11:00</time>','<td>2:00</td>','Beoordelingsstatus onbekend','Goedkeuren is voor dit account of deze omgeving niet beschikbaar.'] as $evidence) {
            $must(str_contains($body, $evidence), 'Authenticated hours missing expected evidence: '.$evidence);
        }
        $must(!str_contains($body, 'Urenoverzicht tijdelijk niet beschikbaar')
            && !str_contains($body, '2026-11-17T06:00:00Z')
            && !str_contains($body, '2026-12-14T05:32:00Z'), 'Hours failed, leaked another project or included an unrelated week');
    }
    [$status, $body] = $request('/office-test/projecten/detail?id=102&tab=arbeid-inzet', '17');
    $must($status===404 && !str_contains($body, '2026-11-17T06:00:00Z'), 'Forbidden project hours exposed');

    // Add only the canonical decision/reason/ledger schemas in this disposable fixture.
    $reviewSchemas=[
        'office_inzet_people'=>'CREATE TABLE office_inzet_people(id BIGINT UNSIGNED PRIMARY KEY,active TINYINT,display_name VARCHAR(120),personnel_number VARCHAR(50)) ENGINE=InnoDB',
        'office_account_personnel_links'=>'CREATE TABLE office_account_personnel_links(operator_id VARCHAR(128),person_id BIGINT UNSIGNED) ENGINE=InnoDB',
        'office_onsite_hours_decisions'=>\Brebo\Office\Inzet\OfficeApprovedHoursDecisionSchema::statements()[0],
        'office_onsite_rejection_reasons'=>\Brebo\Office\Inzet\OfficeOnSiteRejectionReasonSchema::statements()[0],
        'office_inzet_approved_hours'=>\Brebo\Office\Inzet\OfficeApprovedHoursSchema::statements()[0],
    ];
    foreach($reviewSchemas as $table=>$sql){$db->exec($sql);$created[]=$table;}
    $db->exec("INSERT INTO office_inzet_people VALUES(301,1,'Fictieve medewerker','301'),(400,1,'Fictieve beoordelaar','400')");
    $db->exec("INSERT INTO office_account_personnel_links VALUES('17',400),('20',301)");
    $hoursPath='/office-test/projecten/detail?id=101&tab=arbeid-inzet&year=2026&week=51';
    $reviewPath='/office-test/inzet/onsite/uren-beoordelen?id=101&week=2026-W51';
    $presentation=\Brebo\Office\Inzet\OfficeOnSiteReviewPresentation::class;
    $anchor=$presentation::anchor('long-in','long-out');
    [$status,$body]=$request($hoursPath,'17');
    $must($status===200 && str_contains($body,'29:35') && str_contains($body,'Afwijking: ongeldige sessieduur')
        && str_contains($body,'week=2026-W51#'.$anchor.'-actie') && !str_contains($body,'2026-11-16T08:00:00Z'),
        'Manager project must identify long session and link to correct week without other weeks');
    [$status,$body]=$request($hoursPath,'18');
    $must($status===200 && str_contains($body,'29:35') && !str_contains($body,'#'.$anchor.'-actie'),'Read-only project must not offer approval action');
    [$status]=$request($reviewPath,'18');
    $must($status===404,'Read-only member acquired review route');
    [$status,$body,$headers]=$request($reviewPath,'17');
    $must($status===200 && str_contains($body,'id="'.$anchor.'-actie"') && str_contains($body,'Afkeuren (geen uren boeken)')
        && !str_contains($body,'value="approve"'),'Long session must be rejection-only in departure week');
    $must(preg_match('/^Set-Cookie: PHPSESSID=([^;\r\n]+)/mi',implode("\n",$headers),$reviewSession)===1,'Missing review session');
    $must(preg_match('/name="csrf" value="([a-f0-9]{64})"/',$body,$reviewCsrf)===1,'Missing review token');
    $form=['id'=>'101','week'=>'2026-W51','csrf'=>$reviewCsrf[1],'in_event_id'=>'long-in','out_event_id'=>'long-out',
        'review_action'=>'reject','rejection_reason'=>'Fictieve vergeten uitklok'];
    $must($request($reviewPath,'17',$form)[0]===403,'Review accepted missing session cookie');
    $must($request($reviewPath,'17',array_replace($form,['review_action'=>'approve']),$reviewSession[1])[0]===409,'Overlong session could be approved');
    $must($request($reviewPath,'17',array_replace($form,['rejection_reason'=>'']),$reviewSession[1])[0]===400,'Rejection accepted empty reason');
    [$status,$body,$headers]=$request($reviewPath,'20');
    $must($status===200 && preg_match('/^Set-Cookie: PHPSESSID=([^;\r\n]+)/mi',implode("\n",$headers),$selfSession)===1
        && preg_match('/name="csrf" value="([a-f0-9]{64})"/',$body,$selfCsrf)===1,'Self-review fixture not available');
    $must($request($reviewPath,'20',array_replace($form,['csrf'=>$selfCsrf[1]]),$selfSession[1])[0]===409,'Self-review was not blocked');
    $must((int)$db->query('SELECT COUNT(*) FROM office_onsite_hours_decisions')->fetchColumn()===0,'Denied review wrote a decision');
    [$status]=$request($reviewPath,'17',$form,$reviewSession[1]);
    $must($status===303,'Authorized long-session rejection failed');
    $decision=$db->query("SELECT d.status,d.reviewed_seconds,r.reason FROM office_onsite_hours_decisions d JOIN office_onsite_rejection_reasons r ON r.decision_reference=d.decision_reference WHERE d.in_event_id='long-in'")->fetch(PDO::FETCH_ASSOC);
    $must(is_array($decision) && $decision['status']==='rejected' && (int)$decision['reviewed_seconds']===0
        && $decision['reason']==='Fictieve vergeten uitklok','Rejection or audit reason missing');
    $must((int)$db->query('SELECT COUNT(*) FROM office_inzet_approved_hours')->fetchColumn()===0,'Rejection booked hours');
    $must($request($reviewPath,'17',$form,$reviewSession[1])[0]===409,'Duplicate rejection accepted');
    $must((int)$db->query("SELECT COUNT(*) FROM office_onsite_event_inbox WHERE event_id IN ('long-in','long-out')")->fetchColumn()===2,'Original clock events changed');
    [$status,$body]=$request($hoursPath,'17');
    $must($status===200 && str_contains($body,'Afgekeurd') && !str_contains($body,'#'.$anchor.'-actie'),'Persisted rejected state not reflected on project');
    echo "ONSITE_LONG_SESSION_REJECTION_HTTP=PASS\n";

    $planningPath = '/office-test/projecten/detail?id=101&tab=planning';
    [$status, $body, $headers] = $request($planningPath, '17');
    $must($status===200 && str_contains($body, 'value="create_draft"') && str_contains($body, 'Montage testgebouw')
        && !str_contains($body, 'Andere projectscope'), 'Planning form missing or WBS scope leaked');
    $must(preg_match('/^Set-Cookie: office_project_csrf=([a-f0-9]{64})/mi', implode("\n", $headers), $csrfMatch)===1, 'Planning did not issue CSRF cookie');
    $planningCsrf = $csrfMatch[1];
    $activity = ['planning_action'=>'create_draft', 'csrf'=>$planningCsrf, 'wbs_node_id'=>51, 'code'=>'ACT-51',
        'title'=>'Fictieve montagecontrole', 'starts_at'=>'2027-01-04T08:00', 'ends_at'=>'2027-01-04T10:00', 'planned_minutes'=>120];
    $must($request($planningPath, '18', $activity, $planningCsrf)[0]===403, 'Read-only operator can write planning');
    $must($request($planningPath, '17', $activity)[0]===403, 'Planning accepts absent CSRF cookie');
    $must($request($planningPath, '17', array_replace($activity, ['wbs_node_id'=>52]), $planningCsrf)[0]===422, 'Planning accepts another project WBS');
    $must($request($planningPath, '17', $activity, $planningCsrf)[0]===303, 'Planning create failed');
    $must($request($planningPath, '17', $activity, $planningCsrf)[0]===422, 'Repeated activity code accepted');
    [$status, $body] = $request($planningPath, '18');
    $must($status===200 && str_contains($body, 'Fictieve montagecontrole') && !str_contains($body, 'value="create_draft"'), 'Read-only planning missed saved activity or rendered write controls');
    $must((int)$db->query("SELECT COUNT(*) FROM office_project_plan_events WHERE event_type='draft_created' AND revision_after=1")->fetchColumn()===1, 'Planning create history missing or duplicated');
    [$status, $body] = $request('/office-test/projecten/detail?id=101&tab=overzicht&demo=1', '17');
    $must($status===200 && str_contains($body, 'WBS-planningsactiviteiten') && !str_contains($body, '€ 4.850.000'), 'Obsolete demo parameter replaced real project data');

    $packagePath = '/office-test/projecten/detail?id=101&tab=wbs-rbs';
    [$status, $body] = $request($packagePath, '17');
    $must($status===200 && str_contains($body, 'value="update_wbs"'), 'Work package edit form missing');
    $update = ['breakdown_action'=>'update_wbs', 'csrf'=>$planningCsrf, 'node_id'=>51, 'revision'=>1,
        'title'=>'Gewijzigde pakketnaam','description'=>'Fictieve werkomschrijving'];
    $must($request($packagePath, '18', $update, $planningCsrf)[0]===403, 'Work package edit allowed read-only operator');
    $must($request($packagePath, '17', $update, $planningCsrf)[0]===303, 'Work package edit failed');
    $must($request($packagePath, '17', $update, $planningCsrf)[0]===422, 'Work package edit accepted stale version');
    $must(str_contains($request($packagePath, '18')[1], 'Gewijzigde pakketnaam'), 'Saved work package edit not visible');

    $mapPath = '/office-test/inzet/projectkaart?id=101';
    [$status, $body] = $request($mapPath, '17');
    $must($status===200 && str_contains($body, 'lat:51.5,lng:4.3'), 'Manager map lost first building coordinates');
    [$status, $body, $headers] = $request($mapPath.'&building_id=12', '17');
    $must($status===200 && str_contains($body, 'lat:52.25,lng:5.25'), 'Manager map lost selected building coordinates');
    $must(preg_match('/^Set-Cookie: office_zone_csrf=([a-f0-9]{64})/mi', implode("\n", $headers), $csrfMatch)===1, 'Map did not issue zone CSRF cookie');
    $csrf = $csrfMatch[1];
    foreach (['18','19','017','17x'] as $operator) {
        [$status] = $request($mapPath, $operator);
        $must($status===404, 'Non-manager or noncanonical identity acquired map access: '.$operator);
    }
    [$status, $body] = $request($mapPath.'&building_id=13', '17');
    $must($status===422 && !str_contains($body, 'lat:53.5'), 'Map accepted unrelated building');

    $zonePath = '/office-test/inzet/zone/aanmaken';
    $form = ['project_id'=>'101','building_id'=>'12','zone_name'=>'Fictieve HTTP-zone',
        'latitude'=>'52.25','longitude'=>'5.25','radius_metres'=>'100','csrf'=>$csrf];
    foreach (['18','19','017','17x',null] as $operator) {
        [$status] = $request($zonePath, $operator, $form, $csrf);
        $must($status===403, 'Untrusted identity acquired zone write access');
    }
    foreach ([array_replace($form, ['building_id'=>'13']), array_replace($form, ['csrf'=>str_repeat('0',64)])] as $denied) {
        [$status] = $request($zonePath, '17', $denied, $csrf);
        $must($status===403, 'Zone write bypassed building ownership or CSRF');
    }
    [$status] = $request($zonePath, '17', $form, $csrf, 'https://invalid.example');
    $must($status===403, 'Zone write accepted another origin');
    $must((int)$db->query('SELECT COUNT(*) FROM office_building_zones')->fetchColumn()===0, 'Rejected zone request wrote data');

    [$status, $body, $headers] = $request($zonePath, '17', $form, $csrf);
    $must($status===303, 'Authorized native identity could not create a zone');
    $zones = $db->query('SELECT id,building_id,zone_name,radius_metres FROM office_building_zones')->fetchAll(PDO::FETCH_ASSOC);
    $must(count($zones)===1 && (int)$zones[0]['building_id']===12
        && $zones[0]['zone_name']==='Fictieve HTTP-zone' && (float)$zones[0]['radius_metres']===100.0, 'Authorized zone was not persisted in the selected building');
    $must(preg_match('/^Location: ([^\r\n]+)/mi', implode("\n", $headers), $location)===1, 'Zone create did not redirect');
    [$status, $body] = $request($location[1], '17');
    $must($status===200 && str_contains($body, 'Fictieve HTTP-zone opgeslagen en teruggelezen'), 'Created zone did not roundtrip through the map');

    foreach ([$hoursPath, $mapPath] as $path) {
        [$status] = $request($path, null);
        $must($status===302, 'Anonymous Inzet request did not return to login');
    }
    $db->exec("UPDATE office_operator_accounts SET active=0 WHERE id='17'");
    foreach ([$hoursPath, $mapPath] as $path) {
        [$status] = $request($path, '17');
        $must($status===302, 'Inactive account retained Inzet access');
    }
    [$status] = $request($zonePath, '17', $form, $csrf);
    $must($status===403 && (int)$db->query('SELECT COUNT(*) FROM office_building_zones')->fetchColumn()===1, 'Inactive account wrote a zone');
    echo "Office Inzet authenticated HTTP identity, hours, map and zone roundtrip OK\n";
} catch (Throwable $error) {
    if (is_file($dir.'/server.log')) fwrite(STDERR, (string)file_get_contents($dir.'/server.log'));
    throw $error;
} finally {
    if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    // DDL commits implicitly: drop only the fixed fixture tables successfully created above.
    foreach (array_reverse($created) as $table) $db->exec('DROP TABLE `'.$table.'`');
    foreach (glob($dir.'/*') ?: [] as $file) unlink($file);
    rmdir($dir);
}
