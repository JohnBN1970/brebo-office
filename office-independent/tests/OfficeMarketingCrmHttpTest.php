<?php
declare(strict_types=1);

/** Real CRM handlers with isolated sessions/data; no mail, live database or external services. */
$dir = sys_get_temp_dir().'/office-marketing-crm-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$dsn = getenv('OFFICE_MARKETING_CRM_HTTP_DSN') ?: 'sqlite:'.$dir.'/fixture.sqlite';
$dbUser = null;
$dbPassword = null;
$mysql = !str_starts_with($dsn,'sqlite:');
if (!$mysql && $dsn !== 'sqlite:'.$dir.'/fixture.sqlite') throw new RuntimeException('Only the generated SQLite fixture is allowed');
if ($mysql) {
    $dbUser = getenv('OFFICE_MARKETING_CRM_HTTP_USER');
    $dbPassword = getenv('OFFICE_MARKETING_CRM_HTTP_PASSWORD');
    if ($dsn !== 'mysql:host=127.0.0.1;port=3307;dbname=office_marketing_crm_ci;charset=utf8mb4'
        || $dbUser !== 'marketing_ci' || !is_string($dbPassword)) {
        throw new RuntimeException('Dedicated loopback Marketing CRM fixture required');
    }
}
$db = new PDO($dsn,$dbUser,$dbPassword,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if ($mysql && $db->query('SELECT DATABASE()')->fetchColumn() !== 'office_marketing_crm_ci') throw new RuntimeException('Wrong Marketing CRM fixture database');
$schema = "CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,username TEXT,active INTEGER,can_edit_crm INTEGER);
CREATE TABLE office_module_permissions(operator_id INTEGER,module VARCHAR(32),permission VARCHAR(32));
INSERT INTO office_module_permissions VALUES (17,'crm','read_all'),(17,'crm','edit'),(17,'crm','assign');
CREATE TABLE office_operator_sessions(token_hash VARCHAR(64) PRIMARY KEY,operator_id TEXT,expires_at TEXT,revoked_at TEXT);
CREATE TABLE office_crm_lead_sources(id INTEGER PRIMARY KEY,code TEXT,label TEXT,active INTEGER);
CREATE TABLE office_crm_relations(id INTEGER PRIMARY KEY,display_name TEXT,email TEXT,status TEXT);
CREATE TABLE office_crm_leads(id INTEGER PRIMARY KEY,source_id INTEGER,title TEXT,description TEXT,source_detail TEXT,campaign TEXT,received_at TEXT,owner_operator_id TEXT,relation_id INTEGER,contact_name TEXT,contact_email TEXT,converted_at TEXT,converted_opportunity_id INTEGER,stage TEXT,status TEXT,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE office_crm_lead_events(id INTEGER PRIMARY KEY,lead_id INTEGER,old_stage TEXT,new_stage TEXT,created_at DATETIME DEFAULT CURRENT_TIMESTAMP,actor_operator_id TEXT,event_type VARCHAR(48),note TEXT);
CREATE TABLE office_crm_opportunities(id INTEGER PRIMARY KEY,title TEXT,description TEXT,stage TEXT,status TEXT,revision INTEGER,relation_id INTEGER,contact_id INTEGER,expected_value TEXT,expected_close_date TEXT,next_action TEXT,next_action_at TEXT,currency TEXT);
CREATE TABLE office_intake_requests(id INTEGER PRIMARY KEY,source TEXT,source_request_id TEXT,relation_id INTEGER);
CREATE TABLE office_intake_attribution(request_id INTEGER PRIMARY KEY,campaign_id INTEGER,campaign_source_code TEXT,first_touch_channel TEXT,captured_at TEXT);
CREATE TABLE office_intake_lead_links(intake_id INTEGER PRIMARY KEY,lead_id INTEGER,verified_by TEXT,verified_at TEXT);
INSERT INTO office_operator_accounts VALUES(17,'Fictieve medewerker',1,1),(18,'Fictieve lezer',1,0);
INSERT INTO office_crm_lead_sources VALUES(1,'website','Website',1),(2,'social_media','Social media',1),(3,'oude_bron','Oude bron',0);
INSERT INTO office_crm_relations VALUES(71,'Fictieve klant','fixture@example.invalid','active');
INSERT INTO office_crm_opportunities VALUES(701,'Fictieve deal','Scope','prospect','open',1,71,NULL,'100.00',NULL,NULL,NULL,'EUR');
INSERT INTO office_intake_requests VALUES(201,'website','WEB-1 <script>',71),(202,'website','OTHER-LEAD',71),(203,'website','UNVERIFIED',71),(204,'email','MAIL-PLAIN',71),(205,'website','INCOMPLETE-ACTOR',71),(206,'website','INCOMPLETE-DATE',71);
INSERT INTO office_intake_attribution VALUES(201,12,'winter_2026','website','2026-01-02'),(202,77,'other_lead_only','email','2026-01-02'),(203,12,'unverified_only','website','2026-01-02'),(205,12,'incomplete_actor','website','2026-01-02'),(206,12,'incomplete_date','website','2026-01-02');
INSERT INTO office_intake_lead_links VALUES(201,101,'17','2026-01-03'),(202,103,'17','2026-01-03'),(204,101,'17','2026-01-04'),(205,101,' ','2026-01-03'),(206,101,'17',NULL);";
if ($mysql) $schema=str_replace('INTEGER PRIMARY KEY','INTEGER AUTO_INCREMENT PRIMARY KEY',$schema);
$db->exec($schema);
$insert = $db->prepare('INSERT INTO office_crm_leads(id,source_id,title,description,source_detail,campaign,received_at,owner_operator_id,relation_id,contact_name,contact_email,converted_at,converted_opportunity_id,stage,status) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
foreach ([
    [101,1,'Exacte lead <script>','Winter & Groei',2026,'17','qualified','active',null],
    [102,1,'Andere campagnenaam','Winter & Groei vervolg',2026,'17','qualified','active',null],
    [103,2,'Andere bron','Winter & Groei',2026,'17','qualified','active',null],
    [104,1,'Vorig jaar','Winter & Groei',2025,'17','qualified','active',null],
    [105,1,'Andere eigenaar','Winter & Groei',2026,'18','qualified','active',null],
    [106,1,'Andere fase','Winter & Groei',2026,'17','contacted','active',null],
    [107,1,'Omgezette lead <test>','Winter & Groei',2025,'17','converted','converted',701],
    [108,1,'Letterlijke tekens','50%_Korting',2026,'17','new','active',null],
    [109,1,'Geen wildcardmatch','50XXKorting',2026,'','new','active',null],
    [110,1,'Gearchiveerde lead','Winter & Groei',2025,'17','rejected','archived',null],
    [111,1,'Andere hoofdletters','winter & groei',2026,'17','qualified','active',null],
    [112,1,'Naam met eindspatie','Winter & Groei ',2026,'17','qualified','active',null],
    [113,999,'Historische lead zonder bron','Historische campagne',2024,'17','qualified','active',null],
    [114,1,'Alleen spaties','   ',2026,'17','qualified','active',null],
] as [$id,$source,$title,$campaign,$year,$owner,$stage,$status,$deal]) {
    $insert->execute([$id,$source,$title,'Fictieve omschrijving','Testbron',$campaign,$year.'-01-02 10:00:00',$owner,71,'Fictief contact','contact@example.invalid',$deal===null?null:'2026-02-01',$deal,$stage,$status]);
}
$token = bin2hex(random_bytes(32));
$session = $db->prepare('INSERT INTO office_operator_sessions VALUES(?,?,?,NULL)');
$session->execute([hash('sha256',$token),'17',gmdate('Y-m-d H:i:s',time()+3600)]);
$root = realpath(__DIR__.'/..');
file_put_contents($dir.'/flags.json','{}');
file_put_contents($dir.'/router.php','<?php $_SERVER["HTTPS"]="on"; '
    .'foreach(json_decode(file_get_contents(__DIR__."/flags.json"),true,512,JSON_THROW_ON_ERROR) as $key=>$value)putenv($key."=".$value); '
    .'$routes=["/office-test/crm/aanvragen"=>"crm-new-requests.php","/office-test/crm/aanvragen/detail"=>"crm-new-requests.php","/office-test/crm/aanvragen/nieuw"=>"office-crm-lead-create.php","/office-test/crm/aanvragen/bewerken"=>"office-crm-lead-edit.php","/office-test/crm/aanvragen/intake-koppelen"=>"office-crm-intake-lead-link.php","/office-test/crm/verkoopkansen/fase"=>"office-crm-opportunity-transition.php"]; '
    .'$path=parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH); if(!isset($routes[$path])){http_response_code(404);exit;} require '.var_export($root.'/public/',true).'.$routes[$path];');
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket,false);
fclose($socket);
$env = array_merge(getenv(),[
    'OFFICE_BASE_PATH'=>'/office-test','OFFICE_PUBLIC_HOST'=>$address,
    'OFFICE_INTAKE_PDO_DSN'=>$dsn,'OFFICE_INTAKE_DB_USER'=>$dbUser??'','OFFICE_INTAKE_DB_PASSWORD'=>$dbPassword??'',
    'OFFICE_TEST_CRM_ENABLED'=>'enabled','OFFICE_CRM_AUTH_MODE'=>'session_only','OFFICE_CRM_SESSION_MODE'=>'enabled','OFFICE_LOGIN_ENABLED'=>'enabled',
    'OFFICE_CRM_LEADS_SCHEMA_VERIFIED'=>'enabled','OFFICE_CRM_LEADS_WRITE_ENABLED'=>'enabled','OFFICE_TEST_MARKETING_ENABLED'=>'enabled',
    'OFFICE_INTAKE_LEAD_LINK_SCHEMA_VERIFIED'=>'enabled','OFFICE_CRM_OPPORTUNITIES_SCHEMA_VERIFIED'=>'enabled','OFFICE_CRM_OPPORTUNITIES_WRITE_ENABLED'=>'enabled',
    'OFFICE_CRM_LEAD_BUILDINGS_SCHEMA_VERIFIED'=>'disabled','OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED'=>'disabled',
    'OFFICE_TEST_FR201_SCHEMA_VERIFIED'=>'disabled','OFFICE_TEST_FR201_READINESS_ENABLED'=>'disabled','OFFICE_TEST_MAIL_CONTEXT_LINKS_ENABLED'=>'disabled',
    'OFFICE_CRM_DEAL_MULTI_BUILDINGS_SCHEMA_VERIFIED'=>'disabled','OFFICE_CRM_DEAL_FORMAL_REVISION_SCHEMA_VERIFIED'=>'disabled',
    'OFFICE_CRM_DEAL_EVALUATION_SCHEMA_VERIFIED'=>'disabled','OFFICE_CRM_DEAL_MUTATION_HISTORY_SCHEMA_VERIFIED'=>'disabled','OFFICE_CRM_DEAL_STAGE_HISTORY_SCHEMA_VERIFIED'=>'disabled',
    'OFFICE_TEST_CRM_DIRECT_PROJECT_TRANSFER_ENABLED'=>'disabled',
]);
$process = proc_open([PHP_BINARY,'-d','session.save_path='.$dir,'-S',$address,$dir.'/router.php'],
    [0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']],$pipes,$root,$env);
if (!is_resource($process)) throw new RuntimeException('Cannot start CRM fixture server');
$must = static function(bool $ok,string $why):void { if (!$ok) throw new RuntimeException($why); };
try {
    fclose($pipes[0]);
    for ($i=0;$i<100;$i++) {
        $connection=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1);
        if ($connection) { fclose($connection); break; }
        usleep(50000);
    }
    $cookies=[];
    $request=static function(string $path,?array $post=null,bool $authenticated=true)use($address,$token,&$cookies):array {
        $jar=$cookies;
        if ($authenticated) $jar['office_test_session']=$token;
        $headers=['Cookie: '.implode('; ',array_map(static fn(string $name,string $value):string=>$name.'='.$value,array_keys($jar),array_values($jar)))];
        if ($post!==null) $headers[]='Content-Type: application/x-www-form-urlencoded';
        $context=stream_context_create(['http'=>['ignore_errors'=>true,'follow_location'=>0,'timeout'=>5,'method'=>$post===null?'GET':'POST',
            'header'=>implode("\r\n",$headers),'content'=>$post===null?'':http_build_query($post)]]);
        $body=file_get_contents('http://'.$address.$path,false,$context);
        foreach($http_response_header??[] as $header) if(preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i',$header,$match)) $cookies[$match[1]]=$match[2];
        preg_match('/\s(\d{3})\s/',$http_response_header[0]??'',$match);
        return [(int)($match[1]??0),(string)$body,$http_response_header??[]];
    };
    $xpath=static function(string $html):DOMXPath {
        $dom=new DOMDocument();libxml_use_internal_errors(true);$dom->loadHTML($html,LIBXML_NONET);
        return new DOMXPath($dom);
    };
    $flags=static function(array $changes)use($dir):void {file_put_contents($dir.'/flags.json',json_encode($changes,JSON_THROW_ON_ERROR));};
    $campaign='Winter & Groei';
    $query=http_build_query(['campagne'=>$campaign,'bron'=>'website','jaar'=>'2026','fase'=>'qualified','eigenaar'=>'17']);
    [$status,$body]=$request('/office-test/crm/aanvragen?'.$query);
    $must($status===200 && str_contains($body,'</html>'),'Filtered lead list did not render');
    $xp=$xpath($body);
    $rows=$xp->query('//table/tbody/tr');
    $must($rows->length===1 && str_contains($rows->item(0)->textContent,'Exacte lead <script>'),'Campaign/source/year/stage/owner did not intersect exactly');
    $must(!str_contains($body,'<script>') && $xp->query('//input[@name="campagne"]')->item(0)->getAttribute('value')===$campaign,'Campaign form escaping/retention failed');
    $switch=$xp->query('//nav[@aria-label="Weergave"]/a[contains(@href,"kanban")]')->item(0)->getAttribute('href');
    parse_str((string)parse_url($switch,PHP_URL_QUERY),$retained);
    foreach(['campagne'=>$campaign,'bron'=>'website','jaar'=>'2026','fase'=>'qualified','eigenaar'=>'17'] as $name=>$value) $must(($retained[$name]??null)===$value,'View switch lost '.$name);
    [$status,$board]=$request($switch);
    $must($status===200 && $xpath($board)->query('//article[@data-lead-id]')->length===1,'Kanban lost filtered cohort');
    [$status,$literal]=$request('/office-test/crm/aanvragen?campagne='.rawurlencode('50%_Korting'));
    $must($status===200 && str_contains($literal,'Letterlijke tekens') && !str_contains($literal,'Geen wildcardmatch'),'Campaign interpreted SQL wildcard characters');
    [$status,$spaces]=$request('/office-test/crm/aanvragen?campagne=%20%20%20');
    $must($status===200 && $xpath($spaces)->query('//table/tbody/tr')->length===1 && str_contains($spaces,'Alleen spaties'),'Space-only campaign bypassed exact filter');
    [$status,$orphan]=$request('/office-test/crm/aanvragen?jaar=2024&resultaten=alle');
    $must($status===200 && $xpath($orphan)->query('//table/tbody/tr')->length===1 && str_contains($orphan,'Onbekende bron'),'Unknown-source lead disappeared from cohort');
    [$status,$orphanDetail]=$request('/office-test/crm/aanvragen/detail?id=113');
    $must($status===200 && str_contains($orphanDetail,'Historische lead zonder bron') && str_contains($orphanDetail,'Onbekende bron'),'Unknown-source lead dossier became unavailable');
    [$status,$allOwners]=$request('/office-test/crm/aanvragen?'.http_build_query(['campagne'=>$campaign,'bron'=>'website','jaar'=>'2026','fase'=>'qualified','eigenaar'=>'alle']));
    $must($status===200 && $xpath($allOwners)->query('//table/tbody/tr')->length===2,'All-owner selection filtered to unassigned leads');
    [$status,$unassigned]=$request('/office-test/crm/aanvragen?eigenaar=');
    $must($status===200 && $xpath($unassigned)->query('//table/tbody/tr')->length===1 && str_contains($unassigned,'Geen wildcardmatch'),'Existing unassigned-owner filter changed');
    $cohortQuery=http_build_query(['campagne'=>$campaign,'bron'=>'website','jaar'=>'2025']);
    [$status,$work]=$request('/office-test/crm/aanvragen?'.$cohortQuery);
    $must($status===200 && $xpath($work)->query('//table/tbody/tr')->length===1 && !str_contains($work,'Gearchiveerde lead') && !str_contains($work,'Omgezette lead'),'Default worklist includes archived or converted leads');
    [$status,$allResults]=$request('/office-test/crm/aanvragen?'.$cohortQuery.'&resultaten=alle&weergave=kanban');
    $resultXp=$xpath($allResults);
    $must($status===200 && $resultXp->query('//table/tbody/tr')->length===3 && str_contains($allResults,'Gearchiveerd')
        && str_contains($allResults,'href="/office-test/crm/verkoopkansen/fase?id=701"'),'All-results cohort lost converted or archived outcome');
    $must($resultXp->query('//*[@draggable or @data-lead-id]')->length===0 && $resultXp->query('//script')->length===0
        && !str_contains($allResults,'lead-move-button') && !str_contains($allResults,'+ Nieuwe lead'),'All-results view advertises a mutation or loads drag handling');
    $must($resultXp->query('//input[@name="weergave"]')->item(0)->getAttribute('value')==='lijst'
        && $resultXp->query('//select[@name="resultaten"]/option[@selected]')->item(0)->getAttribute('value')==='alle','All-results view did not force list or retain mode');
    $resultLink=$resultXp->query('//nav[@aria-label="Weergave"]/a')->item(0)->getAttribute('href');
    parse_str((string)parse_url($resultLink,PHP_URL_QUERY),$resultFilters);
    $must(($resultFilters['resultaten']??null)==='alle' && ($resultFilters['jaar']??null)==='2025'
        && ($resultFilters['campagne']??null)===$campaign && ($resultFilters['bron']??null)==='website','All-results link lost cohort context');
    foreach(['campagne[]=x','campagne='.rawurlencode(str_repeat('é',256)),'campagne=%0A','campagne=%FF','jaar[]=2026','jaar=1899','jaar=9999','jaar=2026.0','bron[]=website','resultaten[]=alle','resultaten=unknown'] as $invalid) {
        [$status]=$request('/office-test/crm/aanvragen?'.$invalid);$must($status===400,'Unsafe lead filter accepted: '.$invalid);
    }
    [$status,$detail]=$request('/office-test/crm/aanvragen/detail?id=101');
    $must($status===200 && str_contains($detail,'winter_2026') && str_contains($detail,'MAIL-PLAIN'),'Verified origins not shown');
    $must(!str_contains($detail,'other_lead_only') && !str_contains($detail,'unverified_only')
        && !str_contains($detail,'incomplete_actor') && !str_contains($detail,'incomplete_date'),'Attribution leaked across incomplete, unverified or other-lead links');
    $must(str_contains($detail,'WEB-1 &lt;script&gt;') && !str_contains($detail,'WEB-1 <script>'),'Source request was not escaped');
    $must(str_contains($detail,'intake-koppelen?lead_id=101'),'Lead lost contextual intake action');
    $detailXp=$xpath($detail);
    $must($detailXp->query('//style|//*[@style]')->length===0,'Lead dossier rendered inline CSS');
    $must($detailXp->query('//body[contains(@class,"office-lead-detail")]')->length===1
        && $detailXp->query('//nav[@aria-label="Leadwerkruimte"]/a[@aria-current="page"]')->length===1
        && $detailXp->query('//div[@aria-label="Leadfasen"]/span[@aria-current="step"]')->length===1
        && str_contains($detail,'/office-test/assets/office-forms.css')
        && !str_contains($detail,'/crm/aanvragen/stijl.css'),'Lead dossier lost the shared theme, tabs or source phase');
    $must($detailXp->query('//nav[@aria-label="Leadwerkruimte"]/a')->length===2
        && $detailXp->query('//nav[@aria-label="Leadwerkruimte"]/a[normalize-space(.)="Documenten"]')->length===1,
        'Documenten tab missing or disabled optional tabs advertised');
    [$docsStatus,$docsPage]=$request('/office-test/crm/aanvragen/detail?id=101&tab=documenten');
    $must($docsStatus===200 && str_contains($docsPage,'Documenten van deze lead')
        && !str_contains($docsPage,'data-provider-document-id'),'Unavailable source documents exposed or tab failed');
    [$fallbackStatus,$fallback]=$request('/office-test/crm/aanvragen/detail?id=101&tab=kwalificatie');
    $must($fallbackStatus===200 && str_contains($fallback,'winter_2026'),'Unavailable lead tab did not fall back to overview');
    $marketing=$detailXp->query('//a[normalize-space(.)="← Marketingresultaten"]')->item(0)->getAttribute('href');
    parse_str((string)parse_url($marketing,PHP_URL_QUERY),$back);
    $must($back===['bron'=>'website','campagne'=>$campaign,'jaar'=>'2026'],'Lead Marketing return context lost');
    [$status,$converted]=$request('/office-test/crm/aanvragen/detail?id=107');
    $must($status===200 && str_contains($converted,'href="/office-test/crm/verkoopkansen/fase?id=701"'),'Converted lead has no actionable Deal link');
    [$status,$deal]=$request('/office-test/crm/verkoopkansen/fase?id=701&tab=historie');
    $must($status===200 && str_contains($deal,'href="/office-test/crm/aanvragen/detail?id=107"') && str_contains($deal,'jaar=2025'),'Deal original lead/Marketing context lost');
    $must(!str_contains($deal,'Omgezette lead <test>'),'Deal origin title not escaped');
    $dealXp=$xpath($deal);
    $must($dealXp->query('//style|//*[@style]')->length===0
        && $dealXp->query('//body[contains(@class,"office-deal-detail")]')->length===1
        && $dealXp->query('//link[@rel="stylesheet"][@href="/office-test/assets/office-forms.css"]')->length===1,
        'Deal dossier must use only central external CSS');

    [$status,$new]=$request('/office-test/crm/aanvragen/nieuw?'.http_build_query(['campagne'=>$campaign,'bron'=>'social_media']));
    $newXp=$xpath($new);
    $must($status===200 && $newXp->query('//input[@name="campaign"]')->item(0)->getAttribute('value')===$campaign,'New lead campaign not prefilled');
    $must($newXp->query('//select[@name="source_id"]/option[@selected]')->item(0)->getAttribute('value')==='2','New lead source did not resolve active code');
    $csrf=$newXp->query('//input[@name="csrf"]')->item(0)->getAttribute('value');
    [$status,$invalidPost]=$request('/office-test/crm/aanvragen/nieuw?campagne=Do%20not%20override&bron=website',['csrf'=>$csrf,'source_id'=>'2','title'=>'','campaign'=>'Eigen invoer']);
    $postXp=$xpath($invalidPost);
    $must($status===200 && $postXp->query('//input[@name="campaign"]')->item(0)->getAttribute('value')==='Eigen invoer','Query prefill overwrote invalid POST retention');
    $must($postXp->query('//select[@name="source_id"]/option[@selected]')->item(0)->getAttribute('value')==='2','Query source overwrote POST');
    foreach(['campagne[]=x','campagne='.str_repeat('x',256),'bron[]=website','bron=missing','bron=oude_bron'] as $invalid) {
        [$status]=$request('/office-test/crm/aanvragen/nieuw?'.$invalid);$must($status===400,'Unsafe or inactive lead prefill accepted');
    }

    $linkPath='/office-test/crm/aanvragen/intake-koppelen?lead_id=101&intake_id=201';
    [$status,$link]=$request($linkPath);
    $linkXp=$xpath($link);
    $must($status===200 && $linkXp->query('//input[@name="lead_id"]')->item(0)->getAttribute('value')==='101'
        && $linkXp->query('//input[@name="intake_id"]')->item(0)->getAttribute('value')==='201','Verified candidates not prefilled');
    $must($linkXp->query('//input[@name="identity_verified"][@checked]')->length===0,'GET prefill asserted identity');
    $must($linkXp->query('//style')->length===0 && str_contains($link,'/office-test/assets/office-forms.css'),'Intake form lost shared external styling');
    $linkCsrf=$linkXp->query('//input[@name="csrf"]')->item(0)->getAttribute('value');
    foreach([['lead_id'=>'103','intake_id'=>'201','identity_verified'=>'yes'],['lead_id'=>'101','intake_id'=>'202','identity_verified'=>'yes'],['lead_id'=>'101','intake_id'=>'201']] as $invalid) {
        [$status]=$request($linkPath,['csrf'=>$linkCsrf]+$invalid);$must($status===400,'Context substitution or unverified identity reached linking');
    }
    [$status]=$request($linkPath,['csrf'=>'invalid','lead_id'=>'101','intake_id'=>'201','identity_verified'=>'yes']);
    $must($status===403,'Invalid link CSRF accepted');
    foreach(['lead_id[]=101','lead_id=0','lead_id=01','lead_id=1e2','intake_id[]=201','intake_id='.str_repeat('9',19)] as $invalid) {
        [$status]=$request('/office-test/crm/aanvragen/intake-koppelen?'.$invalid);$must($status===400,'Malformed intake-link context accepted');
    }
    foreach(['lead_id=999','lead_id=107','intake_id=999'] as $missing) {
        [$status]=$request('/office-test/crm/aanvragen/intake-koppelen?'.$missing);$must($status===404,'Missing/inactive candidate accepted');
    }
    [$status,$intakeOnly]=$request('/office-test/crm/aanvragen/intake-koppelen?intake_id=201');
    $must($status===200 && $xpath($intakeOnly)->query('//input[@name="lead_id"]')->item(0)->getAttribute('value')==='','Intake-only context inferred a lead');
    $must((int)$db->query('SELECT COUNT(*) FROM office_intake_lead_links')->fetchColumn()===5,'Read/prefill/error request mutated links');
    $must((int)$db->query('SELECT COUNT(*) FROM office_crm_leads')->fetchColumn()===14,'Read/prefill/error request created leads');

    // Exact campaign values survive actual creation; MySQL also exercises the existing locking edit path.
    foreach (['0','Winter & Groei '] as $savedCampaign) {
        [$status,$create]=$request('/office-test/crm/aanvragen/nieuw?'.http_build_query(['campagne'=>$savedCampaign,'bron'=>'website']));
        $createXp=$xpath($create);
        $createCsrf=$createXp->query('//input[@name="csrf"]')->item(0)->getAttribute('value');
        [$status,,$headers]=$request('/office-test/crm/aanvragen/nieuw',['csrf'=>$createCsrf,'source_id'=>'1','title'=>'Fictieve campagneproef','campaign'=>$savedCampaign]);
        $must($status===303,'Campaign create did not save');
        $savedLead=$db->query('SELECT id,campaign FROM office_crm_leads ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $must($savedLead['campaign']===$savedCampaign,'Creation normalized exact campaign value');
        if ($mysql) {
            $editPath='/office-test/crm/aanvragen/bewerken?id='.(int)$savedLead['id'];
            [$status,$edit]=$request($editPath);
            $must($status===200,'Created lead cannot be edited');
            $editXp=$xpath($edit);
            $editPost=['csrf'=>$editXp->query('//input[@name="csrf"]')->item(0)->getAttribute('value'),
                'expected_updated_at'=>$editXp->query('//input[@name="expected_updated_at"]')->item(0)->getAttribute('value'),
                'title'=>'Fictieve campagneproef bijgewerkt','source_detail'=>'','campaign'=>$savedCampaign,
                'contact_name'=>'','contact_email'=>'','description'=>'Aanvraag toegelicht','reason'=>'Fictieve regressiecontrole',
                'relation_id'=>'','owner_operator_id'=>'17'];
            [$status]=$request($editPath,$editPost);
            $must($status===303,'Exact campaign edit did not save');
            $saved=$db->prepare('SELECT campaign,title FROM office_crm_leads WHERE id=?');$saved->execute([$savedLead['id']]);$updated=$saved->fetch(PDO::FETCH_ASSOC);
            $must($updated['campaign']===$savedCampaign && $updated['title']==='Fictieve campagneproef bijgewerkt','Later edit changed exact campaign attribution');
            $event=$db->prepare("SELECT note FROM office_crm_lead_events WHERE lead_id=? AND event_type='edited' ORDER BY id DESC LIMIT 1");$event->execute([$savedLead['id']]);
            $note=json_decode((string)$event->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
            $must(isset($note['changes']['title']) && !isset($note['changes']['campaign']),'Unchanged campaign incorrectly recorded as edited');
        }
    }
    if (!$mysql) echo "Marketing CRM locking edit-save: deferred to isolated MySQL CI fixture\n";

    $flags(['OFFICE_TEST_MARKETING_ENABLED'=>'disabled','OFFICE_INTAKE_LEAD_LINK_SCHEMA_VERIFIED'=>'disabled']);
    [$status,$disabled]=$request('/office-test/crm/aanvragen/detail?id=101');
    $must($status===200 && !str_contains($disabled,'Marketingresultaten') && !str_contains($disabled,'Gecontroleerde intakeherkomst') && !str_contains($disabled,'intake-koppelen'),'Disabled modules still advertised');
    [$status]=$request($linkPath);$must($status===503,'Intake write route ignored schema gate');
    $flags([]);
    $db->exec('ALTER TABLE office_intake_attribution RENAME TO unavailable_attribution');
    [$status,$unavailable]=$request('/office-test/crm/aanvragen/detail?id=101');
    $must($status===200 && str_contains($unavailable,'Intakeherkomst tijdelijk niet beschikbaar.') && !str_contains($unavailable,'Nog geen gecontroleerde bronaanvraag'),'Missing source disguised as empty attribution');
    $db->exec('ALTER TABLE unavailable_attribution RENAME TO office_intake_attribution');
    if ($mysql) {
        // Qualification extension uses the real CRM detail/convert handler on
        // the existing loopback MariaDB acceptance fixture, not a live database.
        $db->exec("ALTER TABLE office_crm_relations ADD relation_kind VARCHAR(20), ADD legal_name VARCHAR(255), ADD chamber_of_commerce VARCHAR(20), ADD country_code VARCHAR(2), ADD phone VARCHAR(50)");
        $db->exec("UPDATE office_crm_relations SET relation_kind='company',legal_name='Fictieve BV',chamber_of_commerce='12345678',country_code='NL' WHERE id=71");
        $db->exec("CREATE TABLE office_crm_lead_fr201(lead_id INTEGER PRIMARY KEY,revision INTEGER,data_json LONGTEXT,updated_by VARCHAR(50))");
        $db->exec("CREATE TABLE office_crm_lead_fr201_events(lead_id INTEGER,revision INTEGER,actor_operator_id VARCHAR(50),reason TEXT,data_json LONGTEXT)");
        $db->exec("CREATE TABLE office_crm_deal_categories(opportunity_id INTEGER,category_code VARCHAR(50),assigned_by VARCHAR(50))");
        $db->exec("CREATE TABLE office_crm_deal_intake(opportunity_id INTEGER PRIMARY KEY,revision INTEGER,data_json LONGTEXT,updated_by INTEGER)");
        $db->exec("CREATE TABLE office_crm_deal_intake_events(opportunity_id INTEGER,revision INTEGER,actor_operator_id INTEGER,reason TEXT,data_json LONGTEXT)");
        $db->exec("ALTER TABLE office_crm_opportunities MODIFY status VARCHAR(20) DEFAULT 'open', MODIFY revision INTEGER DEFAULT 1");
        $flags(['OFFICE_TEST_FR201_SCHEMA_VERIFIED'=>'enabled','OFFICE_TEST_FR201_READINESS_ENABLED'=>'enabled','OFFICE_TEST_FR201_WRITE_ENABLED'=>'enabled','OFFICE_CRM_DEAL_CATEGORIES_SCHEMA_VERIFIED'=>'enabled','OFFICE_CRM_DEAL_INTAKE_SCHEMA_VERIFIED'=>'enabled']);
        $qualPath='/office-test/crm/aanvragen/detail?id=106&tab=kwalificatie';
        [$status,$qual]=$request($qualPath);
        $must($status===200 && str_contains($qual,'Menselijk kwalificatiebesluit'),'Qualification did not render');
        $csrf=$xpath($qual)->query('//input[@name="csrf_token"]')->item(0)->getAttribute('value');
        $post=['csrf_token'=>$csrf,'lead_id'=>'106','expected_revision'=>'0','fr201_action'=>'save_supplement','fr201_decision'=>'continue','change_reason'=>'Fictieve kwalificatie','fr201'=>['customer_type'=>'main_contractor','fit'=>'yes','qual_services'=>['montage'],'scope'=>'Fictieve montage','cir_entity'=>'yes','cir_status'=>'no_hit','cir_date'=>'2026-01-01','cir_reference'=>'Fictieve broncontrole','credit_doubt'=>'no','debtt_status'=>'unknown']];
        [$status]=$request($qualPath,array_replace($post,['csrf_token'=>'wrong']));$must($status===403,'Qualification CSRF accepted');
        [$status]=$request('/office-test/crm/aanvragen/detail?id=105&tab=kwalificatie',array_replace($post,['lead_id'=>'105']));$must($status===403,'Other owner qualification accepted');
        [$status]=$request('/office-test/crm/aanvragen/detail?id=101',['csrf_token'=>$csrf,'lead_id'=>'101','lead_action'=>'convert']);$must($status===409,'Conversion without recorded decision accepted');
        [$status]=$request($qualPath,$post);$must($status===303,'Qualification decision did not persist');
        [$status,$qual]=$request($qualPath);
        $must($status===200&&str_contains($qual,'Omzetten naar Deal')&&str_contains($qual,'Fictieve kwalificatie'),'Recorded decision and transfer action absent');
        $csrf=$xpath($qual)->query('//input[@name="csrf_token"]')->item(0)->getAttribute('value');
        [$status]=$request($qualPath,array_replace($post,['csrf_token'=>$csrf]));$must($status===409,'Stale qualification revision accepted');
        $db->exec('UPDATE office_operator_accounts SET can_edit_crm=0 WHERE id=17');
        [$status]=$request($qualPath,array_replace($post,['csrf_token'=>$csrf,'expected_revision'=>'1']));$must($status===403,'Read-only decision accepted');
        $db->exec('UPDATE office_operator_accounts SET can_edit_crm=1 WHERE id=17');
        [$status]=$request('/office-test/crm/aanvragen/detail?id=106',['csrf_token'=>$csrf,'lead_id'=>'106','lead_action'=>'convert']);$must($status===303,'Qualified lead did not transfer to Deal');
        $dealId=(int)$db->query('SELECT converted_opportunity_id FROM office_crm_leads WHERE id=106')->fetchColumn();
        $must($dealId>701&&(int)$db->query("SELECT COUNT(*) FROM office_crm_deal_categories WHERE opportunity_id=".$dealId." AND category_code='montage'")->fetchColumn()===1,'Qualification categories missing from Deal');
        $saved=json_decode((string)$db->query('SELECT data_json FROM office_crm_deal_intake WHERE opportunity_id='.$dealId)->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
        $must(($saved['scope']??'')==='Fictieve montage','Intake facts not transferred');
        [$status]=$request('/office-test/crm/aanvragen/detail?id=106',['csrf_token'=>$csrf,'lead_id'=>'106','lead_action'=>'convert']);
        $must($status===303&&(int)$db->query('SELECT converted_opportunity_id FROM office_crm_leads WHERE id=106')->fetchColumn()===$dealId,'Repeated conversion duplicated Deal');
        $flags([]);
        echo "FR-201 qualification: authenticated MariaDB decision, CSRF, revision, owner, ACL and Deal transfer PASS\n";
    }
    $db->exec('UPDATE office_operator_accounts SET can_edit_crm=0 WHERE id=17');
    [$status,$readOnly]=$request('/office-test/crm/aanvragen/detail?id=101');
    $must($status===200 && str_contains($readOnly,'winter_2026') && !str_contains($readOnly,'intake-koppelen'),'Read access or edit-link visibility changed');
    [$status]=$request($linkPath,['csrf'=>$linkCsrf,'lead_id'=>'101','intake_id'=>'201','identity_verified'=>'yes']);
    $must($status===403,'Revoked CRM edit right still allowed linking');
    [$status]=$request('/office-test/crm/aanvragen/detail?id=101',null,false);$must($status===302,'Anonymous lead access accepted');
    $db->exec('UPDATE office_operator_accounts SET active=0 WHERE id=17');
    [$status]=$request('/office-test/crm/aanvragen/detail?id=101');$must($status===302,'Inactive account read Marketing-linked lead');
    echo "Marketing CRM HTTP: exact filters, cohort/context links, verified attribution, prefills and access guards PASS\n";
} catch (Throwable $e) {
    throw new RuntimeException($e->getMessage().' Server log: '.substr((string)@file_get_contents($dir.'/server.log'),-3000),0,$e);
} finally {
    proc_terminate($process);proc_close($process);
    $db=null;
    foreach(glob($dir.'/*')?:[] as $file)unlink($file);
    rmdir($dir);
}

