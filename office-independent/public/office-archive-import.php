<?php
declare(strict_types=1);

use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Approval\OfficeTestSiteAdministratorAccess;
use Brebo\Office\Documents\OfficeArchiveUpload;

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
$nonce = base64_encode(random_bytes(24));
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-$nonce'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET','POST'], true)) { header('Allow: GET, POST'); http_response_code(405); exit; }
$src = dirname(__DIR__).'/src/';
require_once $src.'Intake/OfficeMount.php';
if (!OfficeMount::isTest()) { http_response_code(404); exit; }
foreach (['WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php',
    'WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file)
    require_once $src.'Intake/'.$file;
require_once $src.'Approval/OfficeTestSiteAdministratorAccess.php';
require_once $src.'Documents/OfficeArchiveUpload.php';
$h = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');
$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
$api = $action !== '' || $method === 'POST';
$reply = static function (array $body, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
};
$store = null;
try {
    $db = new PDO(getenv('OFFICE_INTAKE_PDO_DSN') ?: '', getenv('OFFICE_INTAKE_DB_USER') ?: '',
        getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_test') throw new RuntimeException('Wrong database');
    $sessions = new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
        new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time());
    $operator = $sessions->currentOperator();
    if ($operator === null) {
        if ($api) $reply(['ok'=>false,'error'=>'login_required'],401);
        http_response_code(401); exit('Aanmelden vereist.');
    }
    $actor = (string)$operator->operatorId;
    if (!(new OfficeTestSiteAdministratorAccess($db))->isAuthorized($actor,true)) {
        if ($api) $reply(['ok'=>false,'error'=>'forbidden'],403);
        http_response_code(403); exit('Alleen sitebeheerder.');
    }
    $enabled = getenv('OFFICE_TEST_ARCHIVE_UPLOAD_ENABLED') === 'enabled';
    require_once $src.'Documents/OfficeArchiveBuildingApply.php';
    $buildingApplyEnabled=\Brebo\Office\Documents\OfficeArchiveBuildingApply::enabled();
    $projectApplyEnabled=\Brebo\Office\Documents\OfficeArchiveBuildingApply::projectEnabled();
    require_once $src.'Documents/OfficeArchiveProjectDocumentTransfer.php';
    $documentApplyEnabled=\Brebo\Office\Documents\OfficeArchiveProjectDocumentTransfer::enabled();
    $addressEnabled=getenv('OFFICE_TEST_ARCHIVE_ADDRESS_REVIEW_ENABLED')==='enabled'
        && getenv('OFFICE_NATIVE_PROJECTS_ENABLED')==='enabled'
        && getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')==='enabled';
    if ($enabled) {
        try {
            $store = new OfficeArchiveUpload(getenv('OFFICE_ARCHIVE_UPLOAD_ROOT') ?: '');
        } catch (Throwable $e) {
            error_log('Office archive staging unavailable: '.$e::class);
        }
    }
    if (!session_start(['cookie_secure'=>true,'cookie_httponly'=>true,'cookie_samesite'=>'Strict','use_strict_mode'=>true]))
        throw new RuntimeException('Session unavailable');
    if (($_SESSION['archive_upload_actor'] ?? null) !== $actor) {
        $_SESSION['archive_upload_actor'] = $actor;
        unset($_SESSION['archive_upload_csrf']);
    }
    $csrf = $_SESSION['archive_upload_csrf'] ??= bin2hex(random_bytes(32));
    session_write_close();
    if ($api) {
        if (!$store) $reply(['ok'=>false,'error'=>'upload_not_enabled'],503);
        if ($method !== 'POST' && !in_array($action, ['list','status','address_list'],true))
            $reply(['ok'=>false,'error'=>'method_not_allowed'],405);
        if ($method === 'POST' && (!is_string($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)
            || !hash_equals($csrf, $_SERVER['HTTP_X_CSRF_TOKEN'])))
            $reply(['ok'=>false,'error'=>'csrf_invalid'],403);
        $id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
        if ($method === 'GET') {
            if ($action === 'list') $reply(['ok'=>true,'jobs'=>$store->list($actor)]);
            if ($action === 'status') $reply(['ok'=>true,'job'=>$store->status($actor,$id)]);
            if ($action === 'address_list') {
                $manifest=$_GET['manifest']??null;$offset=$_GET['offset']??'0';
                if (!is_string($manifest)||!preg_match('/^[a-f0-9]{64}$/D',$manifest)
                    ||!is_string($offset)||!preg_match('/^\d{1,4}$/D',$offset)) $reply(['ok'=>false,'error'=>'invalid_request'],400);
                $reply(['ok'=>true,'page'=>$store->addressProposals($actor,$id,$manifest,(int)$offset)]);
            }
        } elseif (in_array($action,['archive_document_list','archive_document_transfer'],true)) {
            if (!$documentApplyEnabled) $reply(['ok'=>false,'error'=>'archive_document_not_enabled'],503);
            $manifest=$_GET['manifest']??null;$proposal=$_GET['proposal']??null;
            $raw=file_get_contents('php://input',false,null,0,4097);
            if (!is_string($manifest)||!preg_match('/^[a-f0-9]{64}$/D',$manifest)
                ||!is_string($proposal)||!preg_match('/^[a-f0-9]{64}$/D',$proposal)
                ||!is_string($raw)||strlen($raw)>4096) $reply(['ok'=>false,'error'=>'invalid_request'],400);
            $input=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
            if (!is_array($input)||!is_int($input['revision']??null)
                ||!is_string($input['record_hash']??null)||!preg_match('/^[a-f0-9]{64}$/D',$input['record_hash'])
                ||!is_string($input['project_id']??null)||!preg_match('/^[1-9][0-9]{0,18}$/D',$input['project_id'])
                ||!is_string($input['fingerprint']??null)||!preg_match('/^[a-f0-9]{64}$/D',$input['fingerprint']))
                $reply(['ok'=>false,'error'=>'invalid_request'],400);
            $document=null;
            if ($action==='archive_document_transfer') {
                $document=$input['document_id']??null;
                if (($input['confirmed']??null)!==true||!is_string($document)||!preg_match('/^[a-f0-9]{64}$/D',$document))
                    $reply(['ok'=>false,'error'=>'invalid_request'],400);
            }
            $service=new \Brebo\Office\Documents\OfficeArchiveBuildingApply($db);
            $result=$store->withAddressDecision($actor,$id,$manifest,$proposal,$input['revision'],$input['record_hash'],
                static function(array $context)use($service,$db,$actor,$input,$document) {
                    return $service->projectContext((int)$actor,$context,$input['project_id'],$input['fingerprint'],
                        static function(int $project)use($context,$db,$actor,$document) {
                            if ($document===null) return ['state'=>'prepared_documents','documents'=>$context['documents'],
                                'total'=>$context['dossier']['file_count']];
                            $transfer=new \Brebo\Office\Documents\OfficeArchiveProjectDocumentTransfer($db,
                                new \Brebo\Office\Documents\OfficePrivateFileStorage((string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT')));
                            return $transfer->transfer((int)$actor,$project,$context);
                        });
                },true,$document);
            $reply(['ok'=>true,'result'=>$result]);
        } elseif (in_array($action,['archive_project_review','archive_project_confirm'],true)) {
            if (!$projectApplyEnabled) $reply(['ok'=>false,'error'=>'archive_project_not_enabled'],503);
            $manifest=$_GET['manifest']??null;$proposal=$_GET['proposal']??null;
            $raw=file_get_contents('php://input',false,null,0,4097);
            if (!is_string($manifest)||!preg_match('/^[a-f0-9]{64}$/D',$manifest)
                ||!is_string($proposal)||!preg_match('/^[a-f0-9]{64}$/D',$proposal)
                ||!is_string($raw)||strlen($raw)>4096) $reply(['ok'=>false,'error'=>'invalid_request'],400);
            $input=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
            if (!is_array($input)||!is_int($input['revision']??null)
                ||!is_string($input['record_hash']??null)||!preg_match('/^[a-f0-9]{64}$/D',$input['record_hash']))
                $reply(['ok'=>false,'error'=>'invalid_request'],400);
            $project=null;$fingerprint=null;
            if ($action==='archive_project_confirm') {
                $project=$input['project_id']??null;$fingerprint=$input['fingerprint']??null;
                if (($input['confirmed']??null)!==true||!is_string($project)||!preg_match('/^[1-9][0-9]{0,18}$/D',$project)
                    ||!is_string($fingerprint)||!preg_match('/^[a-f0-9]{64}$/D',$fingerprint)) $reply(['ok'=>false,'error'=>'invalid_request'],400);
            }
            $service=new \Brebo\Office\Documents\OfficeArchiveBuildingApply($db);
            $result=$store->withAddressDecision($actor,$id,$manifest,$proposal,$input['revision'],$input['record_hash'],
                static fn(array $context)=>$service->projectContext((int)$actor,$context,$project,$fingerprint));
            $reply(['ok'=>true,'result'=>$result]);
        } elseif ($action === 'address_apply') {
            if (!$buildingApplyEnabled) $reply(['ok'=>false,'error'=>'address_apply_not_enabled'],503);
            $manifest=$_GET['manifest']??null;$proposal=$_GET['proposal']??null;
            $raw=file_get_contents('php://input',false,null,0,4097);
            if (!is_string($manifest)||!preg_match('/^[a-f0-9]{64}$/D',$manifest)
                ||!is_string($proposal)||!preg_match('/^[a-f0-9]{64}$/D',$proposal)
                ||!is_string($raw)||strlen($raw)>4096) $reply(['ok'=>false,'error'=>'invalid_request'],400);
            $input=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
            if (!is_array($input)||($input['confirmed']??null)!==true||!is_int($input['revision']??null)
                ||!is_string($input['record_hash']??null)||!preg_match('/^[a-f0-9]{64}$/D',$input['record_hash']))
                $reply(['ok'=>false,'error'=>'invalid_request'],400);
            $service=new \Brebo\Office\Documents\OfficeArchiveBuildingApply($db);
            $result=$store->withAddressDecision($actor,$id,$manifest,$proposal,$input['revision'],$input['record_hash'],
                static fn(array $context)=>$service->apply((int)$actor,$context));
            $reply(['ok'=>true,'result'=>$result]);
        } elseif ($action === 'address_decide') {
            if (!$addressEnabled) $reply(['ok'=>false,'error'=>'address_review_not_enabled'],503);
            $manifest=$_GET['manifest']??null;$proposal=$_GET['proposal']??null;
            if (!is_string($manifest)||!preg_match('/^[a-f0-9]{64}$/D',$manifest)
                ||!is_string($proposal)||!preg_match('/^[a-f0-9]{64}$/D',$proposal)) $reply(['ok'=>false,'error'=>'invalid_request'],400);
            $raw=file_get_contents('php://input',false,null,0,4097);
            if (!is_string($raw)||strlen($raw)>4096) $reply(['ok'=>false,'error'=>'invalid_request'],400);
            $input=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
            if (!is_array($input)||!is_string($input['choice']??null)||!is_string($input['reason']??null)
                ||!is_int($input['revision']??null)||!is_bool($input['confirmed']??null)||$input['confirmed']!==true
                ||(($input['building_id']??null)!==null&&!is_string($input['building_id']))
                ||(($input['review_fingerprint']??null)!==null&&!is_string($input['review_fingerprint'])))
                $reply(['ok'=>false,'error'=>'invalid_request'],400);
            require_once $src.'Documents/OfficeArchiveAddressReview.php';
            $evidence=$store->addressProposal($actor,$id,$manifest,$proposal);
            $service=new \Brebo\Office\Documents\OfficeArchiveAddressReview($db);
            $needsReview=in_array($input['choice'],['existing_candidate','new_candidate'],true);
            $review=$needsReview?$service->review((int)$actor,$evidence):null;
            $decision=$service::decision($input['choice'],$input['building_id']??null,$input['reason'],
                $input['review_fingerprint']??null,$review);
            // Recheck active site administrator after any external address call.
            if (!(new OfficeTestSiteAdministratorAccess($db))->isAuthorized($actor,true)) $reply(['ok'=>false,'error'=>'forbidden'],403);
            $saved=$store->saveAddressDecision($actor,$id,$manifest,$evidence,$input['revision'],$decision);
            $reply(['ok'=>true,'decision'=>$saved]);
        } elseif ($action === 'address_verify') {
            if (!$addressEnabled) $reply(['ok'=>false,'error'=>'address_review_not_enabled'],503);
            $manifest=$_GET['manifest']??null;$proposal=$_GET['proposal']??null;
            if (!is_string($manifest)||!preg_match('/^[a-f0-9]{64}$/D',$manifest)
                ||!is_string($proposal)||!preg_match('/^[a-f0-9]{64}$/D',$proposal)) $reply(['ok'=>false,'error'=>'invalid_request'],400);
            $evidence=$store->addressProposal($actor,$id,$manifest,$proposal);
            require_once $src.'Documents/OfficeArchiveAddressReview.php';
            $review=(new \Brebo\Office\Documents\OfficeArchiveAddressReview($db))->review((int)$actor,$evidence);
            // Do not publish a result against a replaced or reprocessed source snapshot.
            if ($store->addressProposal($actor,$id,$manifest,$proposal)!==$evidence)
                $reply(['ok'=>false,'error'=>'address_review_snapshot_changed'],409);
            $reply(['ok'=>true,'review'=>$review,'review_fingerprint'=>\Brebo\Office\Documents\OfficeArchiveAddressReview::fingerprint($review)]);
        } elseif ($action === 'begin') {
            $raw = file_get_contents('php://input', false, null, 0, 4097);
            if (!is_string($raw) || strlen($raw) > 4096) $reply(['ok'=>false,'error'=>'invalid_request'],400);
            $input = json_decode($raw,true,8,JSON_THROW_ON_ERROR);
            if (!is_array($input) || !is_string($input['name'] ?? null) || !is_int($input['size'] ?? null))
                $reply(['ok'=>false,'error'=>'invalid_request'],400);
            $reply(['ok'=>true,'job'=>$store->begin($actor,$input['name'],$input['size'])],201);
        } elseif ($action === 'chunk') {
            $offset = $_GET['offset'] ?? null;
            $length = $_SERVER['CONTENT_LENGTH'] ?? null;
            $hash = $_SERVER['HTTP_X_CHUNK_SHA256'] ?? null;
            if (!is_string($offset) || !preg_match('/^(?:0|[1-9][0-9]{0,10})$/D',$offset)
                || !is_string($length) || !ctype_digit($length) || (int)$length < 1
                || (int)$length > OfficeArchiveUpload::CHUNK_BYTES || !is_string($hash))
                $reply(['ok'=>false,'error'=>'invalid_chunk_request'],400);
            $bytes = file_get_contents('php://input',false,null,0,OfficeArchiveUpload::CHUNK_BYTES+1);
            if (!is_string($bytes) || strlen($bytes) !== (int)$length)
                $reply(['ok'=>false,'error'=>'invalid_chunk_request'],400);
            $reply(['ok'=>true,'job'=>$store->chunk($actor,$id,(int)$offset,$bytes,$hash)]);
        } elseif ($action === 'cancel') {
            $store->cancel($actor,$id);
            $reply(['ok'=>true]);
        }
        $reply(['ok'=>false,'error'=>'invalid_action'],400);
    }
} catch (DomainException $e) {
    $reply(['ok'=>false,'error'=>$e->getMessage()],$e->getMessage()==='upload_not_found'?404:409);
} catch (JsonException $e) {
    $reply(['ok'=>false,'error'=>'invalid_request'],400);
} catch (Throwable $e) {
    error_log('Office archive import unavailable: '.$e::class);
    if ($api) $reply(['ok'=>false,'error'=>'upload_unavailable'],503);
    http_response_code(503); exit('Integratiebeheer tijdelijk niet beschikbaar.');
}
?>
<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>API &amp; Integraties · CompanyControl</title>
<style>
:root{font:15px system-ui,sans-serif;color:#20364a;background:#f1f4fa}*{box-sizing:border-box}main{max-width:1120px;margin:32px auto;padding:0 20px}a{color:#185b93}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:16px}.card{background:white;border:1px solid #dfe6ee;border-radius:12px;padding:22px;margin-bottom:16px}h1{font-size:27px}h2{font-size:19px;margin-top:0}h3{font-size:16px}.muted{color:#61758a}.tag{display:inline-block;background:#edf1f5;padding:5px 10px;border-radius:6px;font-size:13px}label{display:block;margin:10px 0}input,select,button{font:inherit;padding:8px;max-width:100%}button{cursor:pointer}progress{width:100%;height:18px}#upload_status{white-space:pre-wrap;overflow-wrap:anywhere}
</style></head><body><main>
<p><a href="/office-test/instellingen">Beheer / Instellingen</a> / API &amp; Integraties</p>
<h1>API &amp; Integraties</h1>
<p class="muted">Eén centrale importketen voor documenten, projectdossiers en kennis. Externe koppelingen worden pas na autorisatie en verificatie geactiveerd.</p>
<div class="grid">
<section class="card"><h2>Archiefimport</h2><p>ZIP, TAR en gecomprimeerde TAR; historische projectmappen.</p><span class="tag"><?= $store?'Uploadruimte beschikbaar':'Upload nog niet vrijgegeven' ?></span></section>
<section class="card"><h2>Microsoft 365</h2><p>OneDrive en SharePoint. Later: geselecteerde zakelijke bibliotheken, alleen-lezen en revisies volgen.</p><span class="tag">Niet gekoppeld</span></section>
<section class="card"><h2>Zoho WorkDrive</h2><p>Later: geselecteerde teammappen, alleen-lezen en incrementele inventarisatie.</p><span class="tag">Niet gekoppeld</span></section>
</div>
<section class="card"><h2>Intelligente archiefimport</h2>
<p>Maximaal 10 GiB per archief, 50 GiB reservering per beheerder binnen de beschikbare private serverruimte. Ontvangst betekent nog geen inhoudelijke import, kennisvrijgave of aanmaak van gebouwen.</p>
<?php if (!$store): ?>
<p role="status">Webupload is nog niet geactiveerd. De beheerder moet eerst een afgeschermde opslaglocatie, servercapaciteit en uploadroute controleren.</p>
<?php else: ?>
<label>Archiefbestand <input type="file" id="archive" accept=".zip,.tar,.tgz,.gz,.bz2,.xz"></label>
<label>Nieuwe upload of bestaande upload hervatten <select id="job"><option value="">Nieuwe upload</option></select></label>
<button id="start" type="button">Upload starten / hervatten</button>
<button id="cancel" type="button">Onvolledige upload annuleren</button>
<button id="refresh" type="button">Overzicht vernieuwen</button>
<progress id="progress" max="1" value="0"></progress>
<p id="upload_status" role="status" aria-live="polite">Kies een archiefbestand.</p>
<div id="inventory_result" aria-live="polite"></div>
<div id="address_result" aria-live="polite"></div>
<script nonce="<?= $h($nonce) ?>">
"use strict";
const csrf=<?= json_encode($csrf,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
const base="/office-test/instellingen/integraties", chunkSize=<?= OfficeArchiveUpload::CHUNK_BYTES ?>;
const sel=document.getElementById("job"),fileInput=document.getElementById("archive"),status=document.getElementById("upload_status"),progress=document.getElementById("progress");
const buttons=["start","cancel","refresh"].map(id=>document.getElementById(id));
const inventoryLabels={not_received:"onvolledig",awaiting_inventory:"wacht op inventarisatie",processing:"inventarisatie gestart",blocked:"inventarisatie geblokkeerd",inventory_ready:"inventarisatie gereed",inventory_ready_with_errors:"inventarisatie met aandachtspunten",inventory_status_unavailable:"inventarisatiestatus niet beschikbaar"};
let jobs=[];
const addressEnabled=<?= $addressEnabled?'true':'false' ?>;
const buildingApplyEnabled=<?= $buildingApplyEnabled?'true':'false' ?>;
const projectApplyEnabled=<?= $projectApplyEnabled?'true':'false' ?>;
const documentApplyEnabled=<?= $documentApplyEnabled?'true':'false' ?>;
const addressTarget=document.getElementById("address_result");
let addressEpoch=0;
function showInventory(){
    const job=jobs.find(j=>j.id===sel.value);
    const target=document.getElementById("inventory_result");
    target.replaceChildren();
    addressTarget.replaceChildren();addressEpoch++;
    if(!job)return;
    const r=job.inventory||{};
    const p=document.createElement("p");p.textContent=inventoryLabels[r.state]||"Inventarisatiestatus onbekend";
    target.append(p);
    if(r.reason){const reason=document.createElement("p");reason.textContent="Controle nodig: "+r.reason;target.append(reason)}
    if(r.state==="processing"){const note=document.createElement("p");note.textContent="Verwerking is gestart; vernieuw het overzicht voor de laatste opgeslagen status. Bij een onderbreking is een nieuwe worker-run nodig.";target.append(note)}
    if(!["inventory_ready","inventory_ready_with_errors"].includes(r.state))return;
    const totals=document.createElement("p");totals.textContent=r.files+" bestanden · "+r.directories+" mappen · "+r.calc_files+" .calc · "+r.candidates+" kandidaatdossiers · "+r.unassigned+" niet toegewezen · "+r.unreadable+" onleesbaar · "+r.distinct_content+" unieke broninhouden";
    target.append(totals);
    const evidence=document.createElement("p");
    evidence.textContent=r.content_scanned+" documenten met beperkte tekstcontrole · "+r.content_pending+" inhoud nog te beoordelen · "+r.site_address_observations+" expliciete adresaanwijzingen (geen geverifieerde gebouwen)";
    target.append(evidence);
    const list=document.createElement("ul");
    for(const c of r.candidate_preview){
        const li=document.createElement("li");li.textContent=c.name+" — "+c.files+" bestanden · "+c.site_hints+" adresaanwijzingen";
        if(c.first_site_hint){
            const hint=c.first_site_hint,where=hint.locator;
            const source=document.createElement("p");
            const labels={page:"pagina",paragraph:"alinea",text:"tekst"};
            source.textContent="Adresvoorstel: "+hint.value+" | "+hint.source_name+", "+labels[where.kind]+" "+where.number+", regel "+where.line;
            li.append(source);
        }
        list.append(li);
    }
    target.append(list);
    const note=document.createElement("p");note.textContent="Maximaal 20 mapgebaseerde samenvattingen. Tekstherkenning is begrensd; scans, CAD, foto's en overige bronnen vragen vervolgcontrole. Geen automatische gebouw-/projectaanmaak of kennisvrijgave.";target.append(note);
    if(r.address_index_sha256 && r.site_address_observations>0){
        const open=document.createElement("button");open.type="button";open.textContent="Alle adresvoorstellen beoordelen ("+r.site_address_observations+")";
        open.addEventListener("click",()=>loadAddresses(job,0));target.append(open);
    }
}
async function loadAddresses(job,offset){
    const epoch=++addressEpoch;
    addressTarget.replaceChildren();
    const text=document.createElement("p");text.textContent="Adresvoorstellen ophalen…";addressTarget.append(text);
    try{
        const result=await request("address_list",{id:job.id,manifest:job.inventory.manifest_sha256,offset:String(offset)});
        if(epoch!==addressEpoch||sel.value!==job.id)return;
        addressTarget.replaceChildren();
        const page=result.page;
        const heading=document.createElement("h3");heading.textContent="Projectadresvoorstellen · "+(page.offset+1)+"–"+Math.min(page.offset+page.rows.length,page.total)+" van "+page.total;addressTarget.append(heading);
        const counts=page.decision_counts;
        const summary=document.createElement("p");summary.textContent="Open: "+counts.unreviewed+" · Bestaand gebouw voorgesteld: "+counts.existing_candidate+" · Nieuw gebouw voorgesteld: "+counts.new_candidate+" · Handmatige review: "+counts.manual_review+" · Geen projectadres: "+counts.not_project_address;addressTarget.append(summary);
        const info=document.createElement("p");info.textContent="Een opgeslagen besluit maakt nog geen gebouw. Bij vrijgegeven gebouwverwerking kan een opgeslagen besluit afzonderlijk worden uitgevoerd. Bij een bestaand of nieuw gebouw wordt de officiële adrescontrole herhaald. Alleen toegankelijke bestaande kandidaten zijn zichtbaar.";addressTarget.append(info);
        for(const row of page.rows){
            const section=document.createElement("section");section.style.borderTop="1px solid #dfe6ee";section.style.padding="12px 0";
            const title=document.createElement("strong");title.textContent=row.value;section.append(title);
            const source=document.createElement("p");source.textContent=(row.candidate_name||"Nog geen dossier")+" · "+row.source_member+" · "+row.locator.kind+" "+row.locator.number+", regel "+row.locator.line;section.append(source);
            const button=document.createElement("button");button.type="button";button.textContent=addressEnabled?"Adres en gebouwen controleren":"Adrescontrole nog niet vrijgegeven";button.disabled=!addressEnabled;
            const output=document.createElement("div");output.setAttribute("role","status");
            const decisionLabels={existing_candidate:"Bestaand gebouw voorgesteld",new_candidate:"Nieuw gebouw voorgesteld",manual_review:"Handmatig beoordelen",not_project_address:"Geen projectadres"};
            let revision=row.decision?.revision||0;
            const saved=document.createElement("p");
            saved.textContent=row.decision?(decisionLabels[row.decision.choice]+" · revisie "+revision+" · "+row.decision.reason):"Nog geen besluit opgeslagen.";
            section.append(saved);
            if(row.decision&&["existing_candidate","new_candidate"].includes(row.decision.choice)){
                const apply=document.createElement("button");apply.type="button";
                apply.textContent=buildingApplyEnabled?(row.decision.choice==="new_candidate"?"Nieuw gebouw registreren":"Bestaand gebouw bevestigen"):"Gebouwverwerking nog niet vrijgegeven";
                apply.disabled=!buildingApplyEnabled;
                const receipt=document.createElement("p");receipt.setAttribute("role","status");
                apply.addEventListener("click",async()=>{
                    if(epoch!==addressEpoch||sel.value!==job.id||!confirm("Dit opgeslagen besluit daadwerkelijk verwerken in het centrale gebouwregister? Het adres en de rechten worden opnieuw gecontroleerd. Er ontstaat nog geen project of documentkoppeling."))return;
                    apply.disabled=true;
                    try{
                        const response=await request("address_apply",{id:job.id,manifest:job.inventory.manifest_sha256,proposal:row.id},
                            JSON.stringify({confirmed:true,revision:row.decision.revision,record_hash:row.decision.record_hash}));
                        if(epoch!==addressEpoch||sel.value!==job.id)return;
                        const result=response.result;
                        receipt.replaceChildren(document.createTextNode(result.state==="already_applied"?"Eerder verwerkt: ":result.created?"Gebouw geregistreerd: ":"Bestaand gebouw bevestigd: "));
                        const link=document.createElement("a");link.href="/office-test/gebouwen?id="+encodeURIComponent(result.building_id);link.textContent="Gebouw openen";receipt.append(link);
                    }catch(e){if(epoch===addressEpoch)receipt.textContent="Gebouw niet verwerkt: "+e.message+". Herbeoordeling kan nodig zijn."}
                    finally{apply.disabled=!buildingApplyEnabled}
                });
                section.append(apply,receipt);
                if(row.candidate_id){
                    const findProject=document.createElement("button");findProject.type="button";
                    findProject.textContent=projectApplyEnabled?"Projectdossier beoordelen":"Projectkoppeling nog niet vrijgegeven";
                    findProject.disabled=!projectApplyEnabled;
                    const projectOutput=document.createElement("div");projectOutput.setAttribute("role","status");
                    const query={id:job.id,manifest:job.inventory.manifest_sha256,proposal:row.id};
                    const sourceDecision={revision:row.decision.revision,record_hash:row.decision.record_hash};
                    findProject.addEventListener("click",async()=>{
                        if(epoch!==addressEpoch||sel.value!==job.id)return;
                        findProject.disabled=true;projectOutput.textContent="Dossier en bestaande projecten controleren…";
                        try{
                            const response=await request("archive_project_review",query,JSON.stringify(sourceDecision));
                            if(epoch!==addressEpoch||sel.value!==job.id)return;
                            const r=response.result;projectOutput.replaceChildren();
                            const heading=document.createElement("h3");heading.textContent=r.dossier.suggested_name+" — "+r.dossier.file_count+" archiefbestanden";projectOutput.append(heading);
                            const roles=document.createElement("p");roles.textContent=Object.entries(r.dossier.role_counts).map(([role,count])=>role+": "+count).join(" · ");projectOutput.append(roles);
                            const note=document.createElement("p");note.textContent="Documentrollen zijn nog voorstellen. Projecten hieronder zijn bestaande projecten bij het bevestigde gebouw; er wordt geen nieuwe opdracht gemaakt.";projectOutput.append(note);
                            if(r.association_exists){const prior=document.createElement("p");prior.textContent=r.associated_project_id?"Dossier is al aan een zichtbaar project verbonden.":"Dossier is eerder verbonden; bevoegd beheer moet dit beoordelen.";projectOutput.append(prior)}
                            if(!r.projects.length||r.match_limit_reached){const p=document.createElement("p");p.textContent=r.match_limit_reached?"Te veel kandidaten; handmatige beoordeling vereist.":"Geen toegankelijk project bij dit gebouw. Nieuw historisch project vereist een afzonderlijke beoordeling.";projectOutput.append(p)}
                            for(const project of r.projects){
                                const line=document.createElement("p");line.textContent=project.code+" · "+project.title+" · "+project.status+" ";
                                if(project.id===r.associated_project_id){
                                    line.append(document.createTextNode(" — bevestigd"));
                                    if(project.can_confirm){
                                        const docs=document.createElement("button");docs.type="button";docs.textContent=documentApplyEnabled?"Documenten beoordelen":"Documentoverdracht nog niet vrijgegeven";docs.disabled=!documentApplyEnabled;
                                        const list=document.createElement("div");
                                        docs.addEventListener("click",async()=>{
                                            if(epoch!==addressEpoch||sel.value!==job.id)return;
                                            docs.disabled=true;list.textContent="Voorbereide bronbestanden ophalen…";
                                            const payload={...sourceDecision,project_id:project.id,fingerprint:project.fingerprint};
                                            try{
                                                const answer=await request("archive_document_list",query,JSON.stringify(payload));
                                                if(epoch!==addressEpoch||sel.value!==job.id)return;
                                                list.replaceChildren();
                                                const count=document.createElement("p");count.textContent=answer.result.documents.length+" van "+answer.result.total+" bestanden voorbereid; overige bestanden blijven in het archief en vragen vervolgverwerking.";list.append(count);
                                                for(const doc of answer.result.documents){
                                                    const entry=document.createElement("p");entry.textContent=doc.source_member+" · "+doc.suggested_role+" · "+Math.ceil(doc.bytes/1024)+" KiB ";
                                                    const add=document.createElement("button");add.type="button";add.textContent="Origineel overdragen";
                                                    add.addEventListener("click",async()=>{
                                                        if(epoch!==addressEpoch||sel.value!==job.id||!confirm("Dit exacte bronbestand zichtbaar maken in het gekoppelde projectdossier?"))return;
                                                        add.disabled=true;
                                                        try{
                                                            const saved=await request("archive_document_transfer",query,JSON.stringify({...payload,document_id:doc.id,confirmed:true}));
                                                            if(epoch!==addressEpoch||sel.value!==job.id)return;
                                                            add.textContent=saved.result.state==="already_transferred"?"Al overgedragen":"Overgedragen";
                                                        }catch(e){if(epoch===addressEpoch){entry.append(document.createTextNode(" Niet overgedragen: "+e.message));add.disabled=false}}
                                                    });
                                                    entry.append(add);list.append(entry);
                                                }
                                            }catch(e){if(epoch===addressEpoch)list.textContent="Documenten niet beschikbaar: "+e.message}
                                            finally{docs.disabled=!documentApplyEnabled}
                                        });
                                        line.append(docs,list);
                                    }
                                }
                                else if(project.can_confirm&&!r.association_exists&&!r.match_limit_reached){
                                    const choose=document.createElement("button");choose.type="button";choose.textContent="Dossier aan dit project verbinden";
                                    choose.addEventListener("click",async()=>{
                                        if(epoch!==addressEpoch||sel.value!==job.id||!confirm("Deze historische projectmap verbinden met dit bestaande project? Documenten worden nog niet overgedragen."))return;
                                        choose.disabled=true;
                                        try{
                                            const answer=await request("archive_project_confirm",query,JSON.stringify({...sourceDecision,project_id:project.id,fingerprint:project.fingerprint,confirmed:true}));
                                            if(epoch!==addressEpoch||sel.value!==job.id)return;
                                            projectOutput.replaceChildren(document.createTextNode(answer.result.state==="already_associated"?"Dossier was al verbonden.":"Dossier verbonden met "+project.code+". Open Projectdossier beoordelen opnieuw om documenten te selecteren."));
                                        }catch(e){if(epoch===addressEpoch)line.append(document.createTextNode(" Niet bevestigd: "+e.message))}
                                        finally{choose.disabled=false}
                                    });
                                    line.append(choose);
                                }else if(!project.can_confirm)line.append(document.createTextNode(" — alleen lezen"));
                                projectOutput.append(line);
                            }
                        }catch(e){if(epoch===addressEpoch)projectOutput.textContent="Dossier nog niet beschikbaar: "+e.message+". Bevestig eerst het gebouw; oudere inventarisaties moeten opnieuw worden verwerkt."}
                        finally{findProject.disabled=!projectApplyEnabled}
                    });
                    section.append(findProject,projectOutput);
                }
            }
            const reason=document.createElement("textarea");reason.rows=2;reason.maxLength=150;reason.placeholder="Toelichting (verplicht bij nieuw, handmatig of afwijzen)";reason.disabled=!addressEnabled;
            const reasonLabel=document.createElement("label");reasonLabel.textContent="Motivering";reasonLabel.append(reason);section.append(reasonLabel);
            let saving=false;
            const decisionButtons=[];
            function makeDecision(label,choice,buildingId=null,fingerprint=null){
                const control=document.createElement("button");control.type="button";control.textContent=label;control.disabled=!addressEnabled;
                decisionButtons.push(control);
                control.addEventListener("click",async()=>{
                    if(saving||epoch!==addressEpoch||sel.value!==job.id)return;
                    if(!confirm("Beoordelingsbesluit opslaan? Er wordt nog niets in het gebouwregister gewijzigd."))return;
                    saving=true;button.disabled=true;decisionButtons.forEach(b=>b.disabled=true);
                    try{
                        const answer=await request("address_decide",{id:job.id,manifest:job.inventory.manifest_sha256,proposal:row.id},
                            JSON.stringify({choice,building_id:buildingId,review_fingerprint:fingerprint,revision,reason:reason.value,confirmed:true}));
                        if(epoch!==addressEpoch||sel.value!==job.id)return;
                        revision=answer.decision.revision;
                        saved.textContent=decisionLabels[answer.decision.choice]+" · revisie "+revision+" · "+answer.decision.reason;
                        await loadAddresses(job,offset);
                    }catch(e){if(epoch===addressEpoch)saved.textContent="Besluit niet opgeslagen: "+e.message+". Vernieuw indien nodig de adresvoorstellen."}
                    finally{saving=false;button.disabled=!addressEnabled;decisionButtons.forEach(b=>b.disabled=!addressEnabled)}
                });
                return control;
            }
            section.append(makeDecision("Handmatig beoordelen","manual_review"),makeDecision("Geen projectadres","not_project_address"));
            button.addEventListener("click",async()=>{
                if(!confirm("Het herkende adres controleren bij de officiële adresdienst? Er wordt geen document verzonden en geen gebouw aangemaakt."))return;
                button.disabled=true;output.textContent="Adres controleren…";
                try{
                    const answer=await request("address_verify",{id:job.id,manifest:job.inventory.manifest_sha256,proposal:row.id},"{}");
                    if(epoch!==addressEpoch||sel.value!==job.id)return;
                    const r=answer.review;output.replaceChildren();
                    const status=document.createElement("p");
                    const states={manual_address_review:"Adres onvolledig of samengesteld; handmatig beoordelen.",official_address_not_unique:"Geen unieke exacte officiële adresmatch.",official_address_changed:"Officieel adres is gewijzigd; opnieuw beoordelen.",official_address_unavailable:"Adresdienst niet beschikbaar."};
                    status.textContent=states[r.state]||"Officieel adres geverifieerd; gebouwidentiteit nog niet bevestigd.";output.append(status);
                    if(r.state==="official_address_verified"){
                        const p=document.createElement("p");p.textContent=r.address.street_address+", "+r.address.postal_code+" "+r.address.city+" · "+(r.address.source==="nl"?"BAG/PDOK":"Vlaams adresregister");output.append(p);
                        if(!r.matches.length){const n=document.createElement("p");n.textContent="Geen toegankelijke gebouwmatch gevonden. Centrale controle blijft vereist vóór nieuwe aanmaak.";output.append(n);if(!r.match_limit_reached)output.append(makeDecision("Nieuw gebouw voorstellen","new_candidate",null,answer.review_fingerprint))}
                        for(const match of r.matches){
                            const line=document.createElement("p");const link=document.createElement("a");link.href="/office-test/gebouwen?id="+encodeURIComponent(match.id);link.textContent=match.name;line.append(link,document.createTextNode(" · "+match.street_address+" · "+({same_bag_address:"zelfde BAG-adres",same_address_components:"zelfde adres",address_conflict:"adresconflict"})[match.basis]+" — beoordelen"));if(match.basis!=="address_conflict"&&!r.match_limit_reached)line.append(makeDecision("Bestaand gebouw voorstellen","existing_candidate",match.id,answer.review_fingerprint));output.append(line);
                        }
                        if(r.match_limit_reached){const p=document.createElement("p");p.textContent="Meer kandidaten aanwezig; handmatige beoordeling vereist.";output.append(p)}
                    }
                }catch(e){if(epoch===addressEpoch)output.textContent="Controle niet bevestigd: "+e.message}
                finally{button.disabled=!addressEnabled}
            });
            section.append(button,output);addressTarget.append(section);
        }
        for(const [label,next] of [["Vorige 25",offset-25],["Volgende 25",offset+25]]){
            if(next<0||next>=page.total)continue;
            const b=document.createElement("button");b.type="button";b.textContent=label;b.addEventListener("click",()=>loadAddresses(job,next));addressTarget.append(b);
        }
    }catch(e){if(epoch===addressEpoch)text.textContent="Adresvoorstellen niet beschikbaar: "+e.message}
}
sel.addEventListener("change",showInventory);
let busy=false;
function message(s){status.textContent=s}
function lock(value){busy=value;for(const button of buttons)button.disabled=value;sel.disabled=value;fileInput.disabled=value}
async function request(action,query={},body=null,hash=null){
    const headers={"X-CSRF-Token":csrf};
    if(hash!==null){headers["X-Chunk-SHA256"]=hash;headers["Content-Type"]="application/octet-stream"}
    else if(body!==null)headers["Content-Type"]="application/json";
    const response=await fetch(base+"?"+new URLSearchParams({action,...query}),{
        method:body===null?"GET":"POST",headers,body,credentials:"same-origin",cache:"no-store"});
    const result=await response.json();
    if(!response.ok||result.ok!==true)throw new Error(result.error||"upload_unavailable");
    return result;
}
async function refresh(preferred=sel.value){
    const data=await request("list");
    jobs=data.jobs;
    sel.replaceChildren(new Option("Nieuwe upload",""));
    for(const job of jobs){
        const pct=Math.floor(job.offset/job.size*100);
        sel.add(new Option(job.name+" — "+pct+"% "+(inventoryLabels[job.inventory?.state]||"status onbekend"),job.id));
    }
    if(Array.from(sel.options).some(option=>option.value===preferred))sel.value=preferred;
    showInventory();
}
async function sha(blob){
    const bytes=await blob.arrayBuffer();
    const hash=await crypto.subtle.digest("SHA-256",bytes);
    return Array.from(new Uint8Array(hash),b=>b.toString(16).padStart(2,"0")).join("");
}
async function run(operation){
    if(busy)return;
    lock(true);
    try{await operation()}catch(e){message("Upload niet bevestigd: "+e.message+". Hervat via dezelfde upload en hetzelfde bronbestand.")}
    finally{lock(false)}
}
buttons[0].addEventListener("click",()=>run(async()=>{
    const file=fileInput.files[0];
    if(!file)throw new Error("Kies eerst het archiefbestand");
    if(!globalThis.crypto?.subtle)throw new Error("Beveiligde HTTPS-verbinding vereist");
    let job;
    if(sel.value){
        job=(await request("status",{id:sel.value})).job;
        if(job.name!==file.name||job.size!==file.size)throw new Error("Kies exact hetzelfde bronbestand");
        // Verify every previously committed range locally before resuming.
        for(let i=0;i<job.hashes.length;i++){
            const start=i*chunkSize;
            if(await sha(file.slice(start,Math.min(start+chunkSize,file.size)))!==job.hashes[i])
                throw new Error("Eerder ontvangen broninhoud wijkt af");
            message("Bestaande delen controleren: "+(i+1)+" van "+job.hashes.length);
        }
    }else{
        job=(await request("begin",{},JSON.stringify({name:file.name,size:file.size}))).job;
        await refresh(job.id);
    }
    progress.max=job.size;progress.value=job.offset;
    while(job.offset<job.size){
        const offset=job.offset,blob=file.slice(offset,Math.min(offset+chunkSize,file.size));
        job=(await request("chunk",{id:job.id,offset:String(offset)},blob,await sha(blob))).job;
        if(job.offset!==offset+blob.size)throw new Error("Ontvangstvolgorde niet bevestigd");
        progress.value=job.offset;
        message("Ontvangst: "+Math.floor(job.offset/job.size*100)+"%");
    }
    await refresh(job.id);
    message("Archief ontvangen. Wacht op volledige bronhash en inhoudelijke beoordeling. Er zijn nog geen bedrijfsrecords aangemaakt.");
}));
buttons[1].addEventListener("click",()=>run(async()=>{
    if(!sel.value)throw new Error("Selecteer een onvolledige upload");
    if(!confirm("Deze onvolledige upload verwijderen? Het oorspronkelijke bestand op je computer blijft behouden."))return;
    await request("cancel",{id:sel.value},"{}");
    progress.value=0;await refresh("");message("Onvolledige upload geannuleerd.");
}));
buttons[2].addEventListener("click",()=>run(()=>refresh()));
run(()=>refresh());
</script>
<?php endif; ?>
</section>
<section class="card"><h2>Toekomstige koppel-API</h2><p>Bestandsbronnen krijgen dezelfde bronidentiteit, versie, toegangscontrole, inhoudshash en beoordelingsketen. Geen API-sleutels of OAuth-tokens invoeren voordat de betreffende server-side connector is vrijgegeven.</p><p class="muted">Microsoft Graph en Zoho WorkDrive zijn nog niet geïmplementeerd; er worden geen externe verbindingen gemaakt.</p></section>
</main></body></html>
