<?php
declare(strict_types=1);

use Brebo\Office\Documents\{OfficeAiKnowledgeAccess,OfficeAiKnowledgeStore,OfficeAiKnowledgeView,OfficeAiKnowledgeReview};
use Brebo\Office\Intake\{OfficeMount,WebsiteOfficeCrmCookieSessionProvider,WebsiteOfficeCrmSessionRepository};

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$path='/office-test/beheer/ai-kennis';
if (parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)!==$path
    || getenv('OFFICE_BASE_PATH')!=='/office-test'
    || getenv('OFFICE_TEST_AI_KNOWLEDGE_ENABLED')!=='enabled'
    || getenv('OFFICE_TEST_AI_KNOWLEDGE_SCHEMA_VERIFIED')!=='enabled'
    || getenv('OFFICE_NATIVE_PROJECTS_ENABLED')!=='enabled'
    || getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')!=='enabled') {
    http_response_code(404);exit('Kennismodel niet beschikbaar.');
}
$host=getenv('OFFICE_PUBLIC_HOST');$method=$_SERVER['REQUEST_METHOD']??'';
if (!is_string($host)||$host===''||!hash_equals($host,(string)($_SERVER['HTTP_HOST']??''))
    || empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off') {http_response_code(403);exit;}
if (!in_array($method,['GET','POST'],true)) {header('Allow: GET, POST');http_response_code(405);exit;}
if ($method==='POST' && (!hash_equals('https://'.$host,(string)($_SERVER['HTTP_ORIGIN']??''))
    || (int)($_SERVER['CONTENT_LENGTH']??0)>16384)) {http_response_code(403);exit;}
try {
    $src=dirname(__DIR__).'/src/';
    foreach (['OfficeMount','WebsiteCrmOperatorContext','WebsiteCrmOperatorSessionProviderInterface','WebsiteOfficeCrmSessionRepository','WebsiteOfficeCrmCookieSessionProvider'] as $name) require_once $src.'Intake/'.$name.'.php';
    require_once $src.'Project/OfficeNativeProjectAccess.php';
    foreach (['OfficeAiKnowledgeAccess','OfficeAiKnowledgeStore','OfficeAiKnowledgeView','OfficeAiKnowledgeReview'] as $name) require_once $src.'Documents/'.$name.'.php';
    $db=new PDO((string)getenv('OFFICE_INTAKE_PDO_DSN'),getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $operator=(new WebsiteOfficeCrmCookieSessionProvider(new WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
    if ($operator===null) {
        if($method==='POST'){http_response_code(401);exit('Sessie verlopen.');}
        header('Location: '.OfficeMount::route('inloggen'),true,302);exit;
    }
    $actor=(string)$operator->operatorId;
    $access=new OfficeAiKnowledgeAccess($db);
    $project=$_GET['project_id']??'';$domain=$_GET['domain']??'inspection';$id=$_GET['knowledge_id']??'';$status=$_GET['status']??'all';$offset=$_GET['offset']??'0';
    if (!is_string($project)||($project!==''&&(!preg_match('/^[1-9][0-9]{0,18}$/D',$project)||(string)(int)$project!==$project))
        || !is_string($domain)||!isset(OfficeAiKnowledgeView::DOMAINS[$domain])
        || !is_string($id)||($id!==''&&!preg_match('/^[a-f0-9]{32}$/D',$id))
        || !is_string($status)||!in_array($status,['all','draft','approved','withdrawn'],true)
        || !is_string($offset)||!preg_match('/^(0|[1-9][0-9]{0,5})$/D',$offset)||(int)$offset>100000
        || ($project===''&&($id!==''||$method==='POST'))) {
        http_response_code(400);exit('Ongeldige kennisselectie.');
    }
    if ($project!==''&&!$access($actor,'project',$project,'read')) {http_response_code(403);exit('Geen toegang tot projectkennis.');}
    $store=new OfficeAiKnowledgeStore($db,Closure::fromCallable($access));
    $secret=getenv('OFFICE_CL204_CSRF_SECRET');
    $withdrawError='';$retryReason='';$revisionError='';$retryFields=[];$actualsPanel='';
    $normPanel='';$glassSupplierPanel='';
    if($project!==''&&$domain==='calculation'){
        require_once $src.'Calculation/OfficeCalcKnowledgeNorm.php';
        $canCreateNorm=$id===''&&is_string($secret)&&strlen($secret)>=32&&$access($actor,'project',$project,'create');
        require_once $src.'Calculation/OfficeGlassSupplierKnowledge.php';
        $glassKnowledge=\Brebo\Office\Calculation\OfficeGlassSupplierKnowledge::class;
        if($method==='POST'&&($_POST['action']??null)==='create_glass_supplier_reference'){
            if(!$canCreateNorm||!is_string($_POST['csrf']??null)
                ||!hash_equals($glassKnowledge::token($operator->sessionId,$secret,$project),$_POST['csrf'])
                ||($_POST['glass_confirm']??null)!=='yes'){
                http_response_code(403);exit('Leverancierskennisconcept niet toegestaan.');
            }
            // Reuse the existing reference rather than creating duplicate drafts on a repeated submission.
            $newId=$store->createReferenceOnce($actor,'project',$project,'calculation',$glassKnowledge::TITLE,$glassKnowledge::content(),$glassKnowledge::SOURCE);
            header('Location: '.$path.'?'.http_build_query(['project_id'=>$project,'domain'=>'calculation','knowledge_id'=>$newId]),true,303);exit;
        }
        if($method==='GET'){
            $glassSupplierPanel=$glassKnowledge::render();
            if($canCreateNorm){
                $glassToken=htmlspecialchars($glassKnowledge::token($operator->sessionId,$secret,$project),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                $glassSupplierPanel.='<form method="post" class="office-dossier-form"><input type="hidden" name="action" value="create_glass_supplier_reference"><input type="hidden" name="csrf" value="'.$glassToken.'"><label><input type="checkbox" name="glass_confirm" value="yes" required> Vastleggen als historische bron; geen actuele prijs of uitvoerbare norm.</label><button type="submit">Vandaglas-bron aan projectkennis toevoegen</button></form>';
            }
        }
        if($method==='POST'&&($_POST['action']??null)==='create_calc_norm_draft'){
            if(!$canCreateNorm||!is_string($_POST['csrf']??null)
                ||!hash_equals(\Brebo\Office\Calculation\OfficeCalcKnowledgeNorm::createToken($operator->sessionId,$secret,$project),$_POST['csrf'])
                ||($_POST['norm_confirm']??null)!=='yes'){
                http_response_code(403);exit('Kennisnormconcept niet toegestaan.');
            }
            $title=$_POST['norm_title']??null;$evidence=$_POST['norm_evidence']??null;
            if(!is_string($title)||trim($title)===''||strlen($title)>255||!is_string($evidence)||trim($evidence)===''||strlen($evidence)>1000){
                http_response_code(400);exit('Vul de normomschrijving en een controleerbare bronverwijzing in.');
            }
            try{
                $content=\Brebo\Office\Calculation\OfficeCalcKnowledgeNorm::content([
                    'cost_type'=>$_POST['norm_cost_type']??null,'basis_unit'=>$_POST['norm_basis_unit']??null,
                    'unit'=>$_POST['norm_unit']??null,'factor'=>$_POST['norm_factor']??null
                ]);
                $newId=$store->create($actor,'project',$project,'calculation',trim($title),$content,trim($evidence));
            }catch(DomainException $error){http_response_code(400);exit('Controleer de norm, meetbasis en verbruikseenheid.');}
            header('Location: '.$path.'?'.http_build_query(['project_id'=>$project,'domain'=>'calculation','knowledge_id'=>$newId]),true,303);exit;
        }
        if($method==='GET'){
            $escapeNorm=static fn(string $v):string=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            if($canCreateNorm){
                $normCsrf=\Brebo\Office\Calculation\OfficeCalcKnowledgeNorm::createToken($operator->sessionId,$secret,$project);
                $units='<option value="">Kies eenheid</option>';
                foreach(['st','m','m2','m²','m3','m³','kg','uur','dag','l','set'] as $unit)$units.='<option value="'.$escapeNorm($unit).'">'.$escapeNorm($unit).'</option>';
                $normPanel='<details><summary>Calculatienorm als kennisconcept vastleggen</summary><p>Leg uitsluitend een onderbouwde verbruiksfactor of arbeidsnorm per bronmeeteenheid vast. Dit is nog geen goedgekeurde norm en bevat geen prijs.</p><form method="post" class="office-dossier-form"><input type="hidden" name="action" value="create_calc_norm_draft"><input type="hidden" name="csrf" value="'.$escapeNorm($normCsrf).'"><label>Omschrijving<input name="norm_title" maxlength="255" required></label><label>Controleerbare bron en revisie<input name="norm_evidence" maxlength="1000" required></label><label>Kostensoort<select name="norm_cost_type"><option value="labor">Arbeid</option><option value="material">Materiaal</option></select></label><label>Bronmeeteenheid<select name="norm_basis_unit" required>'.$units.'</select></label><label>Verbruikseenheid (arbeid: uur)<select name="norm_unit" required>'.$units.'</select></label><label>Factor per bronmeeteenheid<input name="norm_factor" inputmode="decimal" maxlength="13" required></label><label><input type="checkbox" name="norm_confirm" value="yes" required> Ik geef deze onderbouwde invoer ter beoordeling vrij, niet als direct uitvoerbare norm.</label><button type="submit">Opslaan als kennisconcept</button></form></details>';
            }
            if($id!==''){
                try{
                    $row=$store->approvedSelected($actor,'project',$project,'calculation',[$id])[0];
                    $reference=\Brebo\Office\Calculation\OfficeCalcKnowledgeNorm::reference($project,$row);
                    $norm=\Brebo\Office\Calculation\OfficeCalcKnowledgeNorm::parse($row['content']);
                    $normPanel='<section><h2>Goedgekeurde calculatienorm</h2><p>'.$escapeNorm($norm['factor'].' '.$norm['unit'].' per '.$norm['basis_unit']).' · revisie '.$escapeNorm((string)$row['revision']).'</p><label>Exacte normreferentie voor het recept<input readonly value="'.$escapeNorm($reference).'"></label><p>Kopieer de referentie in Normbron / aanname op de receptregel; kies Bronhoeveelheid, dezelfde factor en eenheid en een actuele catalogusprijs of arbeidstarief. Wijzigingen in deze kennisbron vereisen opnieuw selecteren.</p></section>';
                }catch(DomainException|RuntimeException){/* Ordinary knowledge or unapproved item is not a usable norm. */}
            }
        }
    }
    $actualsRequested=($_GET['actuals']??null)==='1';
    if($actualsRequested&&$project!==''&&$domain==='calculation'&&$id===''){
        require_once $src.'WorkingBudget/ProjectActualsKnowledge.php';
        $actualsService=new \Brebo\Office\WorkingBudget\ProjectActualsKnowledge($db);
        $actualsDate=(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
        if($method==='POST'&&($_POST['action']??null)==='create_actuals_draft'){
            if(!is_string($secret)||strlen($secret)<32||!is_string($_POST['actuals_hash']??null)||!is_string($_POST['csrf']??null)){
                http_response_code(403);exit('Nacalculatieconcept niet toegestaan.');
            }
            try{
                $newId=$actualsService->save($actor,(int)$project,$actualsDate,$operator->sessionId,$secret,
                    $_POST['actuals_hash'],$_POST['csrf'],($_POST['actuals_confirm']??null)==='yes');
            }catch(DomainException $error){
                $conflict=in_array($error->getMessage(),['actuals_knowledge_stale','actuals_knowledge_duplicate_source'],true);
                http_response_code($conflict?409:403);
                exit($conflict?'Bron of peildatum gewijzigd. Open de waarneming opnieuw.':'Nacalculatieconcept niet toegestaan.');
            }
            header('Location: '.$path.'?'.http_build_query(['project_id'=>$project,'domain'=>'calculation','knowledge_id'=>$newId]),true,303);exit;
        }
        if($method==='GET'){
            try{
                $observation=$actualsService->prepare($actor,(int)$project,$actualsDate);
                if($observation===null||!is_string($secret)||strlen($secret)<32){
                    $actualsPanel='<p>Geen volledig vergelijkbare vastgelegde urenbasis en beoordeelde netto kloktijd beschikbaar.</p>';
                }else{
                    $escapeActuals=static fn(string $v):string=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                    $actualsCsrf=\Brebo\Office\WorkingBudget\ProjectActualsKnowledge::token($operator->sessionId,$secret,(int)$project,$observation['hash']);
                    $actualsPanel='<section><h2>Projectwaarneming uit nacalculatie</h2><p>Geen nieuwe norm. Controleer de feitelijke broninhoud; opslaan maakt uitsluitend een concept voor onafhankelijke beoordeling.</p><pre>'.$escapeActuals($observation['content']).'</pre><form method="post"><input type="hidden" name="action" value="create_actuals_draft"><input type="hidden" name="actuals_hash" value="'.$escapeActuals($observation['hash']).'"><input type="hidden" name="csrf" value="'.$escapeActuals($actualsCsrf).'"><label><input type="checkbox" required name="actuals_confirm" value="yes"> Deze projectwaarneming aanbieden voor beoordeling, niet als arbeidsnorm.</label><button type="submit">Opslaan als kennisconcept</button></form></section>';
                }
            }catch(DomainException){$actualsPanel='<p>Nacalculatieconcept niet beschikbaar of onvoldoende rechten.</p>';}
            catch(Throwable $error){error_log('Office actuals knowledge unavailable: '.$error::class);$actualsPanel='<p>Nacalculatiebron tijdelijk niet beschikbaar.</p>';}
        }
    }
    if($method==='POST'){
        $action=$_POST['action']??null;
        if(!is_string($action)||!in_array($action,['approve','approve_own','withdraw','revise'],true)){http_response_code(400);exit('Ongeldige kennisactie.');}
        $permission=match($action){'approve'=>'review','approve_own'=>'approve_own','withdraw'=>'withdraw','revise'=>'create'};
        if ($id===''||!is_string($secret)||strlen($secret)<32||!$access($actor,'project',$project,$permission)) {http_response_code(403);exit('Kennisactie niet toegestaan.');}
        $service=new OfficeAiKnowledgeReview($store);
        try {
            if($action==='approve'||$action==='approve_own')$service->approve($actor,$operator->sessionId,$secret,$project,$domain,$id,$_POST);
            elseif($action==='withdraw')$service->withdraw($actor,$operator->sessionId,$secret,$project,$domain,$id,$_POST);
            else $service->revise($actor,$operator->sessionId,$secret,$project,$domain,$id,$_POST);
        } catch(InvalidArgumentException $e){http_response_code(400);exit('Ongeldig of onvolledig beoordelingsformulier.');}
        catch(RuntimeException $e){
            if(in_array($e->getMessage(),['knowledge_access_denied','knowledge_csrf_denied'],true)){http_response_code(403);exit('Kennisactie niet toegestaan.');}
            if(in_array($e->getMessage(),['knowledge_approval_denied','knowledge_approval_conflict','knowledge_revision_conflict','knowledge_withdrawal_conflict','knowledge_source_unavailable'],true)){http_response_code(409);exit('De bron of revisie is gewijzigd, of de actie is niet mogelijk. Open de bron opnieuw.');}
            if($action==='withdraw'&&$e->getMessage()==='knowledge_withdrawal_reason_required'){
                // Only a valid, authorized withdrawal envelope reaches this case.
                // Recheck identity below before restoring input; never rebase stale actions.
                $withdrawError='Vul een geldige reden voor intrekking in (maximaal 1000 bytes).';
                $retryReason=is_string($_POST['reason']??null)?$_POST['reason']:'';
                http_response_code(422);
            } elseif($action==='revise'&&$e->getMessage()==='knowledge_revision_input_invalid'){
                $revisionError='Controleer de bron, maatregel, cyclus, eenheid en eventuele bronraming met prijspeil.';
                $retryFields=$_POST['knowledge_rule'];
                http_response_code(422);
            } else throw $e;
        }
        if($withdrawError===''&&$revisionError===''){
            $notice=match($action){'approve','approve_own'=>'approved','withdraw'=>'withdrawn','revise'=>'revised'};
            header('Location: '.$path.'?'.http_build_query(['project_id'=>$project,'domain'=>$domain,'knowledge_id'=>$id,$notice=>'1']),true,303);exit;
        }
    }
    $q=$db->prepare("SELECT DISTINCT p.id,p.code,p.title FROM office_projects p JOIN office_project_memberships m ON m.project_id=p.id WHERE m.operator_id=? AND m.permission IN ('read','manage') ORDER BY p.code,p.id");
    $q->execute([$actor]);$projects=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $p) if($access($actor,'project',(string)$p['id'],'read')) $projects[]=$p;
    if(!$projects){http_response_code(403);exit('Geen toegankelijke projectkennis.');}
    $rows=[];$history=[];$panel='';$hasMore=false;
    if($project!==''){
        $page=$store->cataloguePage($actor,'project',$project,$domain,(int)$offset);
        $rows=$page['rows'];$hasMore=$page['has_more'];
        if($id!==''){
            $history=$store->history($actor,'project',$project,$id);
            if(!$history||$history[0]['domain_code']!==$domain){http_response_code(404);exit('Kennisbron niet gevonden.');}
            $csrf='';$withdrawCsrf='';$latest=$history[0];
            $validContext=is_string($secret) && strlen($secret)>=32
                && preg_match('/^[a-f0-9]{64}$/D',(string)$latest['content_sha256'])
                && hash_equals((string)$latest['content_sha256'],hash('sha256',(string)$latest['content']));
            $own=(string)$latest['authored_by']===$actor;
            $mayReview=$validContext && $latest['status']==='draft'
                && (!$own || array_key_exists('self_approved',$latest))
                && $access($actor,'project',$project,$own?'approve_own':'review');
            if($mayReview)$csrf=OfficeAiKnowledgeReview::token($operator->sessionId,$secret,$project,$domain,$id,(string)$latest['revision'],(string)$latest['content_sha256'],$own);
            if($validContext&&in_array($latest['status'],['draft','approved'],true)&&$access($actor,'project',$project,'withdraw'))
                $withdrawCsrf=OfficeAiKnowledgeReview::withdrawalToken($operator->sessionId,$secret,$project,$domain,$id,(string)$latest['revision'],(string)$latest['content_sha256'],(string)$latest['status']);
            if($withdrawError!==''&&($withdrawCsrf===''||(string)$latest['revision']!==($_POST['revision']??null)
                ||$latest['status']!==($_POST['expected_status']??null)||!hash_equals($withdrawCsrf,(string)($_POST['csrf']??'')))){
                http_response_code(409);exit('Kennisbron gewijzigd. Open de bron opnieuw.');
            }
            $revisionForm=[];
            if($validContext&&(int)$latest['revision']<4294967295&&in_array($latest['status'],['draft','approved','withdrawn'],true)
                &&$access($actor,'project',$project,'create')&&($fields=OfficeAiKnowledgeReview::revisionFields($latest))!==null){
                $revisionCsrf=OfficeAiKnowledgeReview::revisionToken($operator->sessionId,$secret,$project,$domain,$id,(string)$latest['revision'],(string)$latest['content_sha256'],(string)$latest['status']);
                if($revisionError!==''&&(!hash_equals($revisionCsrf,(string)($_POST['csrf']??'')))){
                    http_response_code(409);exit('Kennisbron gewijzigd. Open de bron opnieuw.');
                }
                $revisionForm=['csrf'=>$revisionCsrf,'fields'=>$revisionError!==''?$retryFields:$fields,'retry'=>$revisionError!==''];
            }
            if($revisionError!==''&&!$revisionForm){http_response_code(409);exit('Kennisbron gewijzigd. Open de bron opnieuw.');}
            $panel=OfficeAiKnowledgeView::reviewPanel($history,$actor,$csrf,$mayReview,$withdrawCsrf,$retryReason,$withdrawError!=='',$revisionForm,$own && $mayReview);
        }
    }
    $e=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Kennismodel — CompanyControl</title></head><body><main>';
    echo '<h1>AI &amp; Kennismodel</h1><p>Beoordeel bestaande projectkennis. Concepten worden nooit automatisch goedgekeurd.</p>'
        .'<form class="office-dossier-form" method="get" action="'.$path.'"><label>Project<select required name="project_id"><option value="">Kies project</option>';
    foreach($projects as $p)echo '<option value="'.(int)$p['id'].'"'.((string)$p['id']===$project?' selected':'').'>'.$e((string)$p['code'].' · '.(string)$p['title']).'</option>';
    echo '</select></label><label>Kennisgebied<select name="domain">';
    foreach(OfficeAiKnowledgeView::DOMAINS as $k=>$label) echo '<option value="'.$e($k).'"'.($domain===$k?' selected':'').'>'.$e($label).'</option>';
    echo '</select></label><button type="submit">Kennis openen</button></form>';
    if($project!==''){
        echo $actualsPanel;
        echo $normPanel;
        echo $glassSupplierPanel;
        echo OfficeAiKnowledgeView::render($rows,$domain,$project,$status,true);
        if(!$rows)echo '<p>Geen kennisregels op deze pagina.</p>';
        $pageQuery=['project_id'=>$project,'domain'=>$domain,'status'=>$status];
        if((int)$offset>0)echo '<p><a href="'.$e($path.'?'.http_build_query($pageQuery+['offset'=>max(0,(int)$offset-100)])).'">Vorige 100 regels</a></p>';
        if($hasMore)echo '<p><a href="'.$e($path.'?'.http_build_query($pageQuery+['offset'=>(int)$offset+100])).'">Volgende 100 regels</a></p>';
        if(($_GET['approved']??null)==='1'&&$history&&$history[0]['status']==='approved')echo '<p role="status">Revisie is goedgekeurd.</p>';
        if(($_GET['withdrawn']??null)==='1'&&$history&&$history[0]['status']==='withdrawn')echo '<p role="status">Revisie is ingetrokken.</p>';
        if(($_GET['revised']??null)==='1'&&$history&&$history[0]['status']==='draft')echo '<p role="status">Nieuwe conceptrevisie opgeslagen; goedkeuring is nog nodig.</p>';
        if($withdrawError!=='')echo '<p role="alert">'.$e($withdrawError).'</p>';
        if($revisionError!=='')echo '<p role="alert">'.$e($revisionError).'</p>';
        echo $panel;
    }
    echo '</main></body></html>';
}catch(Throwable $e){error_log('Office knowledge review unavailable: '.$e::class);http_response_code(503);echo 'Kennismodel tijdelijk niet beschikbaar.';}
