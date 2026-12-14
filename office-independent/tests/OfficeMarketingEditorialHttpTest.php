<?php
declare(strict_types=1);

/** Real HTTP/session/form regression; all accounts, content and observations are fictitious. */
$dir = sys_get_temp_dir().'/office-marketing-editorial-'.bin2hex(random_bytes(8));
mkdir($dir, 0700);
mkdir($dir.'/sessions', 0700);
$public = realpath(__DIR__.'/../public');
$src = realpath(__DIR__.'/../src');
$db = new PDO('sqlite:'.$dir.'/fixture.sqlite', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE office_operator_accounts (id TEXT PRIMARY KEY,username TEXT,active INTEGER,can_edit_crm INTEGER)');
$db->exec('CREATE TABLE office_operator_sessions (token_hash TEXT PRIMARY KEY,operator_id TEXT,expires_at TEXT,revoked_at TEXT)');
$db->exec('CREATE TABLE office_module_permissions (operator_id TEXT,module TEXT,permission TEXT,PRIMARY KEY(operator_id,module,permission))');
$db->exec('CREATE TABLE office_projects (id INTEGER PRIMARY KEY,code TEXT,title TEXT,status TEXT)');
$db->exec('CREATE TABLE office_project_memberships (project_id INTEGER,operator_id TEXT,permission TEXT)');
$db->exec("INSERT INTO office_operator_accounts VALUES ('7','Fictieve redacteur',1,1),('8','Fictieve beoordelaar',1,0),('9','Fictieve CRM-lezer',1,1)");
$db->exec("INSERT INTO office_projects VALUES (1,'FICTIONAL-001','Fictief project gevelonderhoud','active'),(2,'DENIED-002','AFGESCHERMD PROJECT NIET TONEN','active')");
$db->exec("INSERT INTO office_project_memberships VALUES (1,'7','manage'),(1,'8','read')");
$db->exec("INSERT INTO office_module_permissions VALUES ('7','marketing','read'),('7','marketing','edit'),('7','marketing','ai'),('7','marketing','review'),('8','marketing','read'),('8','marketing','review')");
$db->exec("CREATE TABLE office_marketing_content_revisions (
 content_id TEXT,revision INTEGER,actor_id TEXT,content_author_id TEXT,project_id INTEGER,
 action TEXT,state TEXT,draft_json TEXT,content_hash TEXT,reviewed_revision INTEGER,approved_by TEXT,note TEXT,
 created_at TEXT DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(content_id,revision),
 CHECK(revision>0),CHECK(project_id IS NULL OR project_id>0),
 CHECK(state IN ('draft','review','approved','archived')),
 CHECK(action IN ('created','edited','submit','approve','return','archive')),
 CHECK((state='approved' AND action='approve' AND approved_by IS NOT NULL AND reviewed_revision IS NOT NULL AND approved_by<>content_author_id)
    OR (state<>'approved' AND approved_by IS NULL AND reviewed_revision IS NULL)))");
$db->exec('CREATE TABLE office_crm_leads (id INTEGER PRIMARY KEY,status TEXT,stage TEXT)');
$db->exec('CREATE TABLE office_intake_requests (id INTEGER PRIMARY KEY,source TEXT,source_request_id TEXT,received_at TEXT,status TEXT)');
$db->exec('CREATE TABLE office_intake_lead_links (intake_id INTEGER PRIMARY KEY,lead_id INTEGER,verified_by TEXT,verified_at TEXT)');
$db->exec("INSERT INTO office_crm_leads VALUES(101,'active','new')");
$db->exec("INSERT INTO office_intake_requests VALUES(301,'twelvebuild','FICTIEF-12B-301','2026-12-09 10:00:00','received'),(302,'12build','FICTIEF-12B-302','2026-12-09 11:00:00','review_required')");
$db->exec("INSERT INTO office_intake_lead_links VALUES(301,101,'7','2026-12-09 10:10:00')");
$tokens=[];
$session=$db->prepare('INSERT INTO office_operator_sessions VALUES(?,?,?,NULL)');
foreach (['7','8','9'] as $actor) {
    $tokens[$actor]=bin2hex(random_bytes(32));
    $session->execute([hash('sha256',$tokens[$actor]),$actor,gmdate('Y-m-d H:i:s',time()+3600)]);
}
copy($dir.'/fixture.sqlite',$dir.'/missing.sqlite');
$missing=new PDO('sqlite:'.$dir.'/missing.sqlite');
$missing->exec('DROP TABLE office_marketing_content_revisions');
$missing=null;

// The only monitoring observation in this test is a static session fixture.
// No request in this test calls the monitoring POST or the AI provider.
$observedAt='2026-12-09T14:00:00Z';
$monitor=['checked_at'=>$observedAt,'checks'=>[
 'home'=>['state'=>'ok','http_status'=>200,'response_time_ms'=>125,'content_state'=>'available','checked_at'=>$observedAt,
    'details'=>['title'=>'Fictieve websitecontrole','meta_description'=>'Alleen een testwaarneming voor de browserfixture.',
       'h1_count'=>1,'h1_examples'=>['Fictieve startpagina'],'canonical_count'=>1,'canonical'=>'https://example.invalid/',
       'robots_meta'=>'index,follow','x_robots_tag'=>null,'noindex_found'=>false]],
 'robots'=>['state'=>'ok','http_status'=>200,'response_time_ms'=>30,'content_state'=>'available','checked_at'=>$observedAt,
    'details'=>['sitemap_declarations'=>1,'root_disallow_rules'=>0]],
 'sitemap'=>['state'=>'ok','http_status'=>200,'response_time_ms'=>40,'content_state'=>'available','checked_at'=>$observedAt,
    'details'=>['kind'=>'urlset','entry_count'=>8]],
]];
$router='<?php $_SERVER["HTTPS"]="on";'
    .'$case=is_string($_GET["_case"]??null)?$_GET["_case"]:"";'
    .'putenv("OFFICE_MARKETING_CONTENT_SCHEMA_VERIFIED=".($case==="storage-off"?"disabled":"enabled"));'
    .'if($case==="schema-missing")putenv('.var_export('OFFICE_INTAKE_PDO_DSN=sqlite:'.$dir.'/missing.sqlite',true).');'
    .'if($case==="disabled")putenv("OFFICE_TEST_MARKETING_ENABLED=disabled");'
    .'if($case==="http")$_SERVER["HTTPS"]="off";'
    .'if($case==="monitor-fixture"){session_name("COMPANYCONTROL_MARKETING");session_start();'
    .'$_SESSION["marketing_actor"]="7";$_SESSION["marketing_monitor"]='.var_export($monitor,true).';session_write_close();}'
    .'require_once '.var_export($src.'/Intake/OfficeNavigation.php',true).';'
    .'\Brebo\Office\Intake\OfficeNavigation::register();'
    .'require '.var_export($public.'/office-marketing-workspace.php',true).';';
file_put_contents($dir.'/router.php',$router);
$socket=stream_socket_server('tcp://127.0.0.1:0');
$address=stream_socket_get_name($socket,false);
fclose($socket);
$env=array_merge(getenv(),[
 'OFFICE_BASE_PATH'=>'/office-test','OFFICE_PUBLIC_HOST'=>$address,'OFFICE_PRIVATE_ROOT'=>dirname($public),
 'OFFICE_TEST_MARKETING_ENABLED'=>'enabled','OFFICE_TEST_CRM_ENABLED'=>'enabled',
 'OFFICE_CRM_AUTH_MODE'=>'session_only','OFFICE_CRM_SESSION_MODE'=>'enabled','OFFICE_LOGIN_ENABLED'=>'enabled',
 'OFFICE_CRM_LEADS_SCHEMA_VERIFIED'=>'enabled','OFFICE_CRM_LEADS_WRITE_ENABLED'=>'enabled',
 'OFFICE_INTAKE_LEAD_LINK_SCHEMA_VERIFIED'=>'enabled','OFFICE_MARKETING_CONTENT_SCHEMA_VERIFIED'=>'enabled',
 'OFFICE_NATIVE_PROJECTS_ENABLED'=>'enabled','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED'=>'enabled',
 'OFFICE_TEST_NAV_V2_ENABLED'=>'enabled','OFFICE_TEST_UI_V2_ROLLOUT_ALLOWED'=>'enabled',
 'OFFICE_TEST_AI_PROPOSALS_ENABLED'=>'disabled','OFFICE_MARKETING_AI_CONTRACT'=>'',
 'OFFICE_INTAKE_PDO_DSN'=>'sqlite:'.$dir.'/fixture.sqlite','OFFICE_INTAKE_DB_USER'=>'','OFFICE_INTAKE_DB_PASSWORD'=>'',
]);
$process=proc_open([PHP_BINARY,'-d','session.save_path='.$dir.'/sessions','-d','session.use_strict_mode=1',
    '-S',$address,$dir.'/router.php'],[0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']],$pipes,$public,$env);
if (!is_resource($process)) throw new RuntimeException('Cannot start editorial HTTP fixture');
$expect=static function(bool $ok,string $message):void { if (!$ok) throw new RuntimeException($message); };
$dom=static function(string $html):DOMXPath {
    $document=new DOMDocument();$previous=libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();libxml_use_internal_errors($previous);return new DOMXPath($document);
};
$shell=static function(string $html) use($expect,$dom):void {
    $x=$dom($html);
    $expect($x->query('//main')->length===1,'Marketing response must have exactly one main landmark');
    $expect($x->query('//div[@class="office-shell"]/main[contains(concat(" ",normalize-space(@class)," ")," office-marketing-page ")]')->length===1,'Marketing main is outside the actual navigation shell');
    $expect($x->query('//nav[@aria-label="Hoofdnavigatie"]')->length===1,'Main navigation missing or duplicated');
    $expect($x->query('//nav[@aria-label="Marketingonderdelen"]')->length===1,'Marketing sections missing or duplicated');
    $expect($x->query('//header[@class="office-app-bar"]')->length===1,'Workspace controls missing or duplicated');
    foreach(['office-navigation.css','office-theme.css'] as $asset) {
        $expect($x->query('//link[@rel="stylesheet" and @href="/office-test/assets/'.$asset.'"]')->length===1,'Missing/duplicate stylesheet: '.$asset);
    }
    foreach(['office-marketing.css'=>'link[@rel="stylesheet"]/@href','office-marketing-editor.js'=>'script/@src'] as $asset=>$selector) {
        $expected='/office-test/assets/'.$asset.'?v='.substr(hash_file('sha256',__DIR__.'/../resources/'.$asset),0,12);
        $links=$x->query('//'.$selector.'[starts-with(.,"/office-test/assets/'.$asset.'")]');
        $expect($links->length===1 && $links->item(0)?->nodeValue===$expected,'Editorial asset is missing, duplicated or has an outdated content hash: '.$asset);
    }
    $expect($x->query('//script[@src="/office-test/assets/office-theme.js"]')->length===1,'Theme script missing or duplicated');
    $expect($x->query('//style|//*[@style]')->length===0,'Editorial layout bypassed external stylesheets');
};
$form=static function(string $html,string $class='mk-editor-form') use($expect,$dom):array {
    $x=$dom($html);$forms=$x->query('//form[contains(concat(" ",normalize-space(@class)," ")," '.$class.' ")]');
    $expect($forms->length===1,'Expected one '.$class.' form');
    $node=$forms->item(0);$values=[];
    foreach($x->query('.//input[@name]|.//textarea[@name]|.//select[@name]',$node) as $control) {
        $name=$control->getAttribute('name');
        if($control->tagName==='input') {
            if(in_array($control->getAttribute('type'),['file','submit'],true)) continue;
            if(in_array($control->getAttribute('type'),['checkbox','radio'],true) && !$control->hasAttribute('checked')) continue;
            $values[$name]=$control->getAttribute('value');
        } elseif($control->tagName==='textarea') $values[$name]=$control->textContent;
        else {
            $selected=$x->query('.//option[@selected]',$control);
            $option=$selected->item(0)??$x->query('.//option',$control)->item(0);
            $values[$name]=$option?->getAttribute('value')??'';
        }
    }
    return ['action'=>$node->getAttribute('action'),'fields'=>$values];
};
$hasAction=static function(string $html,string $action) use($dom):bool {
    return $dom($html)->query('//button[@name="action" and @value="'.$action.'" and not(@disabled)]')->length>0;
};
$noReview=static function(string $html) use($expect,$dom):void {
    $expect($dom($html)->query('//form[contains(@class,"mk-review-form")]|//input[@name="review_hash"]')->length===0,
        'Unsaved/stale text received a saved-revision review action');
};
$jars=[];
foreach($tokens as $actor=>$token) $jars[$actor]=['office_test_session'=>$token];
$jars['anonymous']=[];$jars['invalid']=['office_test_session'=>str_repeat('x',64)];
$request=static function(string $actor,string $path,string $method='GET',array $fields=[],?string $upload=null,array $extraHeaders=[]) use($address,&$jars):array {
    if($method==='POST' && str_starts_with($path,'/office-test/marketing/monitoring')) throw new RuntimeException('This fixture must never run the external website monitor.');
    $headers=$extraHeaders;$body='';
    if(($jars[$actor]??[])!==[]) $headers[]='Cookie: '.implode('; ',array_map(static fn(string $key,string $value):string=>$key.'='.$value,array_keys($jars[$actor]),array_values($jars[$actor])));
    if($method==='POST') {
        if($upload===null) {
            $body=http_build_query($fields,'','&',PHP_QUERY_RFC3986);$headers[]='Content-Type: application/x-www-form-urlencoded';
        } else {
            $boundary='marketing-fixture-'.bin2hex(random_bytes(12));
            foreach($fields as $key=>$value) $body.='--'.$boundary."\r\nContent-Disposition: form-data; name=\"".$key."\"\r\n\r\n".(string)$value."\r\n";
            $body.='--'.$boundary."\r\nContent-Disposition: form-data; name=\"draft_file\"; filename=\"fictief-concept.json\"\r\nContent-Type: application/json\r\n\r\n".$upload."\r\n--".$boundary."--\r\n";
            $headers[]='Content-Type: multipart/form-data; boundary='.$boundary;
        }
        $headers[]='Content-Length: '.strlen($body);
    }
    $context=stream_context_create(['http'=>['ignore_errors'=>true,'follow_location'=>0,'timeout'=>10,
        'method'=>$method,'header'=>implode("\r\n",$headers),'content'=>$body]]);
    $html=file_get_contents('http://'.$address.$path,false,$context);$response=$http_response_header??[];
    preg_match('~HTTP/\S+\s+(\d+)~',$response[0]??'',$match);
    foreach($response as $header) {
        if(preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i',$header,$cookie)) $jars[$actor][$cookie[1]]=$cookie[2];
    }
    return ['status'=>(int)($match[1]??0),'body'=>(string)$html,'headers'=>$response];
};
$post=static function(string $actor,string $html,string $action,array $replace=[],string $class='mk-editor-form',?string $path=null) use($request,$form):array {
    $selected=$form($html,$class);$fields=array_replace($selected['fields'],$replace,['action'=>$action]);
    return $request($actor,$path??$selected['action'],'POST',$fields);
};
$latest=static function(string $id) use($db):array {
    $q=$db->prepare('SELECT * FROM office_marketing_content_revisions WHERE content_id=? ORDER BY revision DESC LIMIT 1');
    $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!is_array($row)) throw new RuntimeException('Expected persisted content revision');
    $row['draft']=json_decode($row['draft_json'],true,32,JSON_THROW_ON_ERROR);return $row;
};
$rowCount=static fn():int=>(int)$db->query('SELECT COUNT(*) FROM office_marketing_content_revisions')->fetchColumn();
$new='/office-test/marketing/content/nieuw';
$fixtures=[];
try {
    fclose($pipes[0]);
    $started=false;
    for($i=0;$i<100;$i++) { $connection=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1);if($connection){fclose($connection);$started=true;break;}usleep(50000); }
    $expect($started,'Editorial fixture server did not start');
    foreach(['anonymous','invalid'] as $actor) {
        $response=$request($actor,$new);$expect($response['status']===302 && in_array('Location: /office-test/inloggen',$response['headers'],true),'Invalid native session was not rejected');
    }
    foreach(['/office-test/marketing/content','/office-test/marketing/campagnes','/office-test/marketing/websiteprojecten',
        '/office-test/marketing/12build','/office-test/marketing/monitoring',$new] as $route) {
        $response=$request('7',$route);$expect($response['status']===200,'GET failed: '.$route.' '.$response['status'].' '.substr($response['body'],0,180));
        $shell($response['body']);
        $expect(!str_contains($response['body'],'AFGESCHERMD PROJECT NIET TONEN'),'Project outside membership leaked through an overview');
    }
    foreach(['website','website_project','google_ads','social'] as $type) {
        $response=$request('7',$new.'?type='.$type);$expect($response['status']===200,'New content type failed');
        $expect($form($response['body'])['fields']['content_type']===$type,'Requested editorial type was not selected');
    }
    $expect($request('7',$new.'?_case=http')['status']===403,'HTTPS boundary failed');
    $expect($request('7',$new,'GET',[],null,['Host: attacker.invalid'])['status']===403,'Host boundary failed');
    $expect($request('7',$new.'?_case=disabled')['status']===503,'Marketing-disabled route remained active');
    $expect($request('7','/office-test/marketing/content','POST')['status']===405,'Catalogue accepted mutations');
    $expect($request('7',$new.'?type[]=website')['status']===400,'Array content type accepted');
    $expect($request('7',$new.'?project=2')['status']===403,'Unauthorized canonical project prefill accepted');

    $page=$request('7',$new.'?type=website_project&project=1')['body'];$editor=$form($page);
    $expect(isset($jars['7']['COMPANYCONTROL_MARKETING']) && strlen($editor['fields']['csrf'])===64,'Real Marketing session/CSRF was not issued');
    $expect($editor['fields']['project_id']==='1','Authorized canonical project prefill missing');
    $payload=['title'=>'Fictieve redactieproef','campaign'=>'0','source_facts'=>'Alle aangeleverde feiten zijn fictieve fixturegegevens.',
        'source_reference'=>'fixture:editorial-source','body'=>"<script>alert(1)</script>\nFictieve publicatietekst.",
        'audience'=>'Fictief bestuur','goal'=>'Fictieve aanvraag','seo_title'=>'Fictieve gevelreferentie',
        'meta_description'=>'Fictieve samenvatting voor de tekstcontrole.','landing_url'=>'https://example.invalid/fictief',
        'cta'=>'Bekijk het fictieve voorbeeld','media_reference'=>'fixture:photo','alt_text'=>'Fictieve gevel zonder persoonsgegevens'];
    $bad=$post('7',$page,'preview',$payload+['csrf'=>'wrong']);$expect($bad['status']===403,'Invalid CSRF accepted');
    $reviewerNew=$request('8',$new)['body'];
    $bad=$post('8',$page,'preview',$payload);$expect($bad['status']===403,'Another operator could reuse the editor CSRF');
    $preview=$post('7',$page,'preview',$payload);
    $expect($preview['status']===200,'Own-input preview failed');$shell($preview['body']);
    $expect($form($preview['body'])['fields']['body']===$payload['body'],'Preview changed the entered publication text');
    $expect($dom($preview['body'])->query('//script[not(@src)]|//img[@onerror]|//*[@onclick or @onerror]')->length===0,'Preview activated supplied HTML');
    $expect($rowCount()===0,'Preview persisted a business record');$noReview($preview['body']);
    $denied=$post('7',$page,'preview',array_replace($payload,['project_id'=>'2']));
    $expect($denied['status']===403 && $rowCount()===0,'Preview bypassed project membership');
    $long=str_repeat('x',20001);$invalid=$post('7',$page,'preview',array_replace($payload,['body'=>$long]));
    $expect($invalid['status']===422 && $form($invalid['body'])['fields']['body']===$long,'Invalid input was truncated or lost');$shell($invalid['body']);
    $huge=$post('7',$page,'preview',array_replace($payload,['body'=>str_repeat('x',160001)]));
    $expect($huge['status']===413,'Request size ceiling was not enforced');
    $ai=$post('7',$page,'ai',$payload+['ai_context_confirmed'=>'yes']);
    $expect($ai['status']===403 && $rowCount()===0,'Unavailable provider was advertised or invoked as a successful AI proposal');

    $export=$post('7',$page,'export',$payload);
    $expect($export['status']===200 && str_contains(implode("\n",$export['headers']),'application/json'),'Draft export is not a JSON response');
    $document=json_decode($export['body'],true,32,JSON_THROW_ON_ERROR);
    $expect($document['status']==='concept' && $document['published']===false && $document['draft']['campaign']==='0'
        && $document['draft']['body']===$payload['body'],'Export changed content or claimed approval/publication');
    $expect(!str_contains($export['body'],'office-shell'),'HTML navigation corrupted the downloadable JSON');
    $document['status']='approved';$document['published']=true;$document['approved_by']='8';
    $importPage=$request('7',$new)['body'];$importForm=$form($importPage,'mk-import-form');
    $import=$request('7',$importForm['action'],'POST',$importForm['fields']+['action'=>'import'],json_encode($document,JSON_THROW_ON_ERROR));
    $expect($import['status']===200,'Real multipart import failed: '.$import['status'].' '.substr($import['body'],0,120));
    $imported=$form($import['body']);
    $expect($imported['fields']['body']===$payload['body'] && $imported['fields']['campaign']==='0'
        && $imported['fields']['expected_revision']==='0' && $rowCount()===0,'Imported content was changed, persisted or assigned a stored revision');
    $noReview($import['body']);$shell($import['body']);

    foreach(['storage-off','schema-missing'] as $case) {
        $off=$request('7',$new.'?_case='.$case);$expect($off['status']===200,'Missing persistence blocked a private editor');
        $expect(!$hasAction($off['body'],'save'),'Unavailable persistence advertised a save action');
        $offPreview=$post('7',$off['body'],'preview',$payload,'mk-editor-form',$new.'?_case='.$case);
        $expect($offPreview['status']===200,'Private preview incorrectly depends on storage readiness');
        $offSave=$post('7',$off['body'],'save',$payload,'mk-editor-form',$new.'?_case='.$case);
        $expect($offSave['status']===422 && $form($offSave['body'])['fields']['body']===$payload['body'] && $rowCount()===0,'Unavailable storage saved or discarded input');
    }

    $crmReader=$request('9',$new)['body'];
    $readerPreview=$post('9',$crmReader,'preview',array_replace($payload,['project_id'=>'']));
    $expect($readerPreview['status']===200,'An active CRM reader lost own-input draft preview');
    $readerSave=$post('9',$crmReader,'save',array_replace($payload,['project_id'=>'']));
    $expect($readerSave['status']===403 && $rowCount()===0,'CRM write permission escalated to private Marketing persistence');

    $saved=$post('7',$page,'save',$payload);$expect($saved['status']===303,'Create/save did not succeed: '.$saved['status'].' '.substr($saved['body'],0,100));
    $id=$editor['fields']['content_id'];$edit='/office-test/marketing/content/bewerken?id='.$id;
    $row=$latest($id);$expect((int)$row['revision']===1 && $row['state']==='draft' && $row['draft']['campaign']==='0','Initial saved revision was not exact');
    $first=$request('7',$edit);$expect($first['status']===200,'Saved draft cannot be read');$shell($first['body']);
    $expect($request('9',$edit)['status']===403,'CRM-only reader could open private content');
    $expect($request('7','/office-test/marketing/content/bewerken?id[]=invalid')['status']===400,'Malformed content ID reached storage');
    $expect($request('7','/office-test/marketing/content/bewerken?id='.str_repeat('f',32))['status']===404,'Missing content did not return 404');

    // Two browser copies of revision 1: the second edit advances storage first.
    $changedBody='NIEUWE OPGESLAGEN TEKST UIT REVISIE TWEE';
    $secondSave=$post('7',$first['body'],'save',['body'=>$changedBody,'campaign'=>'Zomer ']);
    $expect($secondSave['status']===303 && (int)$latest($id)['revision']===2,'Concurrent edit did not create revision 2');
    $staleBody='OUDE NIET OPGESLAGEN TEKST UIT REVISIE EEN';
    $stale=$post('7',$first['body'],'preview',['body'=>$staleBody]);
    $expect($stale['status']===409,'Stale preview must conflict, not refresh the revision token');$shell($stale['body']);
    $staleForm=$form($stale['body']);
    $expect($staleForm['fields']['expected_revision']==='1' && $staleForm['fields']['body']===$staleBody,'Stale preview refreshed revision or discarded the old text');
    $expect(!$hasAction($stale['body'],'save'),'Conflict response offered a fresh save action');$noReview($stale['body']);
    foreach(['save','preview'] as $action) {
        $repeated=$post('7',$stale['body'],$action);
        $expect($repeated['status']===409 && $form($repeated['body'])['fields']['expected_revision']==='1'
            && $form($repeated['body'])['fields']['body']===$staleBody,'Repeated stale '.$action.' refreshed or lost the obsolete editor copy');
        $noReview($repeated['body']);
    }
    $expect((int)$latest($id)['revision']===2 && $latest($id)['draft']['body']===$changedBody,'A stale request overwrote a newer draft');
    $current=$request('7',$edit)['body'];
    $unsaved=$post('7',$current,'preview',['body'=>'AANGEPASTE MAAR NOG NIET OPGESLAGEN TEKST']);
    $expect($unsaved['status']===200 && $form($unsaved['body'])['fields']['expected_revision']==='2','Unsaved current preview failed');
    $noReview($unsaved['body']);
    $expect($latest($id)['draft']['body']===$changedBody,'Preview modified the saved revision');

    $reviewForm=$form($current,'mk-review-form');
    $missingRevision=$reviewForm['fields'];unset($missingRevision['expected_revision']);$missingRevision['action']='submit';
    $missingRevisionResponse=$request('7',$edit,'POST',$missingRevision);
    $expect($missingRevisionResponse['status']===400,'Missing expected revision must be rejected as malformed input');
    $expect((int)$latest($id)['revision']===2,'Malformed transition changed the stored revision');
    $missingHash=$reviewForm['fields'];unset($missingHash['review_hash']);$missingHash['action']='submit';
    $expect($request('7',$edit,'POST',$missingHash)['status']===422,'Transition without exact content hash accepted');
    $wrongHash=$post('7',$current,'submit',['review_hash'=>str_repeat('0',64)],'mk-review-form');
    $expect($wrongHash['status']===422 && (int)$latest($id)['revision']===2,'Transition with different content hash accepted');
    $staleReview=$post('7',$current,'submit',['expected_revision'=>'1'],'mk-review-form');
    $expect($staleReview['status']===409,'Transition without current revision accepted');
    $submitted=$post('7',$current,'submit',[],'mk-review-form');
    $expect($submitted['status']===303 && $latest($id)['state']==='review' && (int)$latest($id)['revision']===3,'Submission failed');
    $ownReview=$request('7',$edit)['body'];
    $expect(!$hasAction($ownReview,'approve'),'Author received a self-approval action');
    $ownForm=$form($ownReview,'mk-review-form');
    $selfDenied=$request('7',$edit,'POST',$ownForm['fields']+['action'=>'approve']);
    $expect($selfDenied['status']===422 && (int)$latest($id)['revision']===3,'Forged self-approval changed the record');
    $reviewPage=$request('8',$edit)['body'];$expect($hasAction($reviewPage,'approve'),'Independent reviewer cannot review the submitted revision');
    $beforeApproval=$latest($id);
    $approved=$post('8',$reviewPage,'approve',[],'mk-review-form');
    $row=$latest($id);
    $expect($approved['status']===303 && $row['state']==='approved' && (int)$row['revision']===4
        && $row['approved_by']==='8' && (int)$row['reviewed_revision']===3 && $row['content_hash']===$beforeApproval['content_hash'],'Approval was not bound to the reviewed revision/hash');
    $approvedPage=$request('7',$edit)['body'];
    $copyUrl=$new.'?type=social&bron='.$id.'&revisie=4';
    $copy=$request('7',$copyUrl);$expect($copy['status']===200,'Exact approved source cannot be reused as a new draft');
    $copyForm=$form($copy['body']);$noReview($copy['body']);
    $expect($copyForm['fields']['content_id']!==$id && $copyForm['fields']['expected_revision']==='0'
        && $copyForm['fields']['content_type']==='social' && $copyForm['fields']['source_facts']===$row['draft']['source_facts']
        && str_contains($copyForm['fields']['source_reference'],$row['content_hash']),'Approved copy lost provenance or inherited stored approval');
    $afterApproval=$post('7',$approvedPage,'save',['body'=>'Fictieve inhoud na een nieuwe redactionele wijziging.']);
    $row=$latest($id);
    $expect($afterApproval['status']===303 && (int)$row['revision']===5 && $row['state']==='draft'
        && $row['approved_by']===null && $row['reviewed_revision']===null && $row['content_hash']!==$beforeApproval['content_hash'],'Editing retained a prior approval');
    $expect($request('7',$copyUrl)['status']===409,'An obsolete approved source revision remained reusable');

    // Rights are re-read after GET, not copied from the original form/session.
    $current=$request('7',$edit)['body'];$expect($post('7',$current,'submit',[],'mk-review-form')['status']===303,'Second submission failed');
    $reviewPage=$request('8',$edit)['body'];
    $db->exec("DELETE FROM office_module_permissions WHERE operator_id='8' AND module='marketing' AND permission='review'");
    $revoked=$post('8',$reviewPage,'approve',[],'mk-review-form');
    $expect($revoked['status']===403 && (int)$latest($id)['revision']===6,'Revoked review grant was trusted from an old form');
    $db->exec("INSERT INTO office_module_permissions VALUES('8','marketing','review')");
    $db->exec("DELETE FROM office_project_memberships WHERE operator_id='8' AND project_id=1");
    $expect($request('8',$edit)['status']===403,'Revoked project membership still permitted dossier access');
    $catalogue=$request('8','/office-test/marketing/content');
    $expect($catalogue['status']===200 && !str_contains($catalogue['body'],$id),'Catalogue leaked a dossier after membership revocation');
    $db->exec("INSERT INTO office_project_memberships VALUES(1,'8','read')");
    $reviewPage=$request('8',$edit)['body'];
    $expect($post('8',$reviewPage,'return',['note'=>'Fictieve redactionele aanpassing nodig.'],'mk-review-form')['status']===303,'Independent review return failed');
    $fresh=$request('7',$new)['body'];
    $db->exec("DELETE FROM office_module_permissions WHERE operator_id='7' AND module='marketing' AND permission='edit'");
    $before=$rowCount();$revokedSave=$post('7',$fresh,'save',$payload);
    $expect($revokedSave['status']===403 && $rowCount()===$before,'Revoked edit grant remained effective');
    $db->exec("INSERT INTO office_module_permissions VALUES('7','marketing','edit')");

    // Genuine populated responses for the existing Chromium gate.
    $clean=array_replace($payload,['body'=>"Fictief project met gevelonderhoud en een zorgvuldige voorbereiding.\n\nDit voorbeeld beschrijft uitsluitend fictieve gegevens voor de controle van de redactie.",
        'title'=>'Fictief websiteproject – gevelonderhoud','campaign'=>'Fictieve campagne 2026']);
    $fixtureNew=$request('7',$new.'?type=website_project&project=1')['body'];
    $fixturePreview=$post('7',$fixtureNew,'preview',$clean);$expect($fixturePreview['status']===200,'Editor browser fixture failed');
    $fixtures['marketing-editor']=$fixturePreview['body'];
    $adsPage=$request('7',$new.'?type=google_ads')['body'];
    $ads=array_replace($clean,['project_id'=>'','content_type'=>'google_ads','title'=>'Fictieve zoekcampagne voor gevelonderhoud',
        'headlines'=>"Fictief gevelonderhoud\nInzicht voor uw gebouw\nVraag een fictieve opname",
        'descriptions'=>"Fictieve tekst voor een onderhoudscampagne.\nFictieve uitnodiging voor een eerste gesprek.",
        'region'=>'Fictieve regio','budget_daily_eur'=>'25,50','budget_cap_eur'=>'500','start_date'=>'2026-12-10','end_date'=>'2026-12-20']);
    $expect($post('7',$adsPage,'save',$ads)['status']===303,'Campaign browser fixture could not be saved');
    foreach(['marketing-campaigns'=>'campagnes','marketing-projects'=>'websiteprojecten','marketing-12build'=>'12build','marketing-monitoring'=>'monitoring?_case=monitor-fixture'] as $name=>$route) {
        $response=$request('7','/office-test/marketing/'.$route);$expect($response['status']===200,'Browser fixture failed: '.$name);$shell($response['body']);$fixtures[$name]=$response['body'];
    }
    $expect(str_contains($fixtures['marketing-12build'],'FICTIEF-12B-301'),'12Build fixture did not read stored fictitious intake');
    $expect(str_contains($fixtures['marketing-monitoring'],'Fictieve websitecontrole'),'Monitoring fixture did not use the safe session observation');
    $expect($rowCount()===8,'Unexpected revision side effect in the editorial HTTP chain');
    $planRoute='/office-test/marketing/content?view=jaarplan';
    $expect($request('9',$planRoute)['status']===403 && $request('9',$new.'?type=annual_plan')['status']===403,'Private annual plan access leaked to CRM-only reader');
    $planPage=$request('7',$new.'?type=annual_plan');
    $expect($planPage['status']===200 && !$hasAction($planPage['body'],'ai') && !$hasAction($planPage['body'],'prompt'),'Plan editor exposed external AI');
    $planFields=['title'=>'Fictief intern plan','plan_brand'=>'Testmerk','plan_year'=>'2030','audience'=>'Testdoelgroep','goal'=>'Testdoel',
        'body'=>'Fictieve strategie','source_facts'=>'Fictieve bronfeiten','source_reference'=>'fixture:plan',
        'plan_kpis'=>'Fictieve KPI','plan_channels'=>'Fictieve kanalen','plan_owners'=>'Fictieve eigenaar',
        'plan_budget'=>"media | Fictieve ads | 100,20\nwerkzaamheden | Test | 50,01",
        'plan_campaigns'=>'2030-01-01 | 2030-03-31 | Fictieve campagne | 99,99 | Test'];
    $planId=$form($planPage['body'])['fields']['content_id'];
    $expect($post('7',$planPage['body'],'ai',$planFields)['status']===403,'Private plan was allowed into AI');
    $planPreview=$post('7',$planPage['body'],'preview',$planFields);
    $expect($planPreview['status']===200 && str_contains($planPreview['body'],'150,21') && str_contains($planPreview['body'],'0,21'),'Plan preview totals missing');
    $shell($planPreview['body']);
    $expect($post('7',$planPage['body'],'save',$planFields)['status']===303,'Plan persistence failed');
    $planEdit='/office-test/marketing/content/bewerken?id='.$planId;
    $planSaved=$request('7',$planEdit);
    $expect($planSaved['status']===200 && $latest($planId)['draft']['plan_brand']==='Testmerk','Plan did not reopen');
    $expect($request('9',$planEdit)['status']===403,'Unauthorized plan read');
    $expect($post('7',$planSaved['body'],'save',['content_type'=>'website'])['status']===403,'Plan was convertible into public content');
    $expect(!str_contains($request('7','/office-test/marketing/content')['body'],'Fictief intern plan'),'Plan appeared in public-content catalogue');
    $expect(str_contains($request('7',$planRoute)['body'],'Fictief intern plan'),'Plan missing from internal catalogue');
    $expect($post('7',$planSaved['body'],'submit',[],'mk-review-form')['status']===303,'Plan submit failed');
    $pending=$request('8',$planEdit);
    $expect($post('8',$pending['body'],'approve',[],'mk-review-form')['status']===303,'Independent plan approval failed');
    $expect($request('7',$new.'?type=website&bron='.$planId.'&revisie=3')['status']===403,'Approved internal plan was reusable as public copy');
    $approvedPlan=$request('7',$planEdit);
    $expect($approvedPlan['status']===200 && str_contains($approvedPlan['body'],'Campagnes per maand') && str_contains($approvedPlan['body'],'Werkelijke campagnegegevens uit CRM-intake'),'Approved plan lacked calendar or results');
    $expect($dom($approvedPlan['body'])->query('//table[@aria-label="Werkelijke campagneresultaten"]//td[contains(.,"Niet gekoppeld")]')->length===1,'Unassigned ID displayed results');
    $shell($approvedPlan['body']);
    $fixtures['marketing-annual-plan']=$planPreview['body'];
    if(($argv[1]??'')==='--fixtures') {
        $target=$argv[2]??'';
        if($target==='' || (!is_dir($target) && !mkdir($target,0700,true))) throw new RuntimeException('Fixture output directory unavailable');
        foreach($fixtures as $name=>$html) file_put_contents($target.'/'.$name.'.html',"<!-- COMPANYCONTROL TEST FIXTURE: fictitious editorial data; no external calls -->\n".$html);
    }
    $db->exec("UPDATE office_operator_sessions SET revoked_at='2026-01-01' WHERE operator_id='7'");
    $expect($request('7',$new)['status']===302,'Revoked native session retained Marketing access');
    $db->exec("UPDATE office_operator_accounts SET active=0 WHERE id='8'");
    $expect($request('8',$new)['status']===302,'Inactive account retained Marketing access');
    echo "MARKETING_EDITORIAL_HTTP:PASS\n";
} catch(Throwable $error) {
    fwrite(STDERR,substr((string)@file_get_contents($dir.'/server.log'),-5000)."\n");
    throw $error;
} finally {
    proc_terminate($process);proc_close($process);$db=null;
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($iterator as $entry) { if($entry->isDir()) rmdir($entry->getPathname());else unlink($entry->getPathname()); }
    rmdir($dir);
}
