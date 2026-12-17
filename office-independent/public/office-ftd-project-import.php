<?php
declare(strict_types=1);

use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider;
use Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository;
use Brebo\Office\Approval\OfficeTestSiteAdministratorAccess;
use Brebo\Office\Project\OfficeFtdProjectTransfer;
use Brebo\Office\Inzet\OfficeFtdWeekSource;
use Brebo\Office\Inzet\OfficeFtdPersonLinkStore;

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
$method=$_SERVER['REQUEST_METHOD']??'';
if(!in_array($method,['GET','POST'],true)) {header('Allow: GET, POST');http_response_code(405);exit;}
$src=dirname(__DIR__).'/src/';
require_once $src.'Intake/OfficeMount.php';
if(!OfficeMount::isTest() || getenv('OFFICE_TEST_FTD_IMPORT_ENABLED')!=='enabled'
    || getenv('OFFICE_NATIVE_PROJECTS_ENABLED')!=='enabled'
    || getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')!=='enabled') {http_response_code(404);exit;}
$host=getenv('OFFICE_PUBLIC_HOST');
if(!is_string($host)||$host===''||!hash_equals($host,(string)($_SERVER['HTTP_HOST']??''))
    || empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off') {http_response_code(403);exit;}
foreach(['WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php',
    'WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) require_once $src.'Intake/'.$file;
require_once $src.'Project/OfficeFtdProjectTransfer.php';
$route='/office-test/instellingen/integraties/ftd';
$h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$projectLabel=static fn(array $p):string=>($p['code']??('Office-ID '.$p['id'])).' · '.$p['title'];
$positive=static function(mixed $v):int {
    if(!is_string($v)||!preg_match('/^[1-9][0-9]{0,18}$/D',$v)||(string)(int)$v!==$v)
        throw new DomainException('Ongeldige projectidentiteit.');
    return (int)$v;
};
$error=null;$result=null;$preview=null;$targets=[];$csrf='';$canCreate=false;$sha='';
$refreshForm=null;$refreshMessage=null;
$personPreview=null;$personTargets=[];$personProject=null;$personMessage=null;$personPage=1;
$personEnabled=getenv('OFFICE_TEST_FTD_PERSON_REVIEW_ENABLED')==='enabled';
$refreshEnabled=getenv('OFFICE_TEST_FTD_WEEK_REFRESH_ENABLED')==='enabled';
try {
    $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',
        getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if(!OfficeFtdProjectTransfer::allowsRuntimeDatabase($db->query('SELECT DATABASE()')->fetchColumn())) throw new RuntimeException('Wrong database');
    $operator=(new WebsiteOfficeCrmCookieSessionProvider(new WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
    if($operator===null) {header('Location: '.OfficeMount::route('inloggen'),true,302);exit;}
    if(!(new OfficeTestSiteAdministratorAccess($db))->isAuthorized($operator->operatorId,true)) {http_response_code(403);exit;}
    $actor=$positive($operator->operatorId);
    if(getenv('OFFICE_TEST_FTD_PROJECT_MAPPING_SCHEMA_VERIFIED')!=='enabled') throw new RuntimeException('Schema unavailable');
    $checksum=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $checksum->execute(['ftd-project-links-20261212-v1']);
    $installed=$checksum->fetchColumn();
    if(!is_string($installed)||!hash_equals($installed,(string)hash_file('sha256',dirname(__DIR__).'/schema/office-ftd-project-links.sql')))
        throw new RuntimeException('Schema ledger unavailable');
    $instance=getenv('OFFICE_TEST_FTD_SOURCE_INSTANCE');
    $root=getenv('OFFICE_TEST_FTD_IMPORT_ROOT');
    $root=is_string($root)?realpath($root):false;
    $documentRoot=realpath((string)($_SERVER['DOCUMENT_ROOT']??''));
    $secret=getenv('OFFICE_TEST_FTD_IMPORT_CSRF_KEY');
    if(!is_string($instance)||!is_string($secret)||strlen($secret)<32||$root===false||!is_dir($root)
        ||$documentRoot===false||$root===$documentRoot||str_starts_with($root,$documentRoot.'/'))
        throw new RuntimeException('Private source configuration unavailable');
    $file=$root.'/ftd-projects.json';
    if(is_link($file)||!is_file($file)||!is_readable($file)||((int)fileperms($file)&0007)!==0)
        throw new RuntimeException('Private source unavailable');
    $stream=fopen($file,'rb');
    if($stream===false) throw new RuntimeException('Source unavailable');
    try {$json=stream_get_contents($stream,8*1024*1024+1);} finally {fclose($stream);}
    if(!is_string($json)||strlen($json)>8*1024*1024) throw new RuntimeException('Source exceeds bound');
    $sha=hash('sha256',$json);
    $csrf=hash_hmac('sha256','ftd-project-import:'.$operator->sessionId.':'.$sha,$secret);
    $service=new OfficeFtdProjectTransfer($db);
    if($method==='POST'&&($_POST['action']??null)==='link_person') {
        if(!$personEnabled){http_response_code(404);exit;}
        require_once $src.'Inzet/OfficeFtdWeekSource.php';
        $project=$positive($_POST['person_project']??null);
        $sourceId=$positive($_POST['source_id']??null);$generation=$positive($_POST['generation']??null);
        $fingerprint=$_POST['source_sha256']??null;$token=$_POST['csrf']??null;$reason=$_POST['reason']??null;
        $origin=$_SERVER['HTTP_ORIGIN']??null;
        if(!is_string($fingerprint)||!preg_match('/^[a-f0-9]{64}$/D',$fingerprint)||!is_string($token)||!is_string($reason)
            ||!hash_equals(OfficeFtdPersonLinkStore::linkToken($secret,$operator->sessionId,$project,$fingerprint,$sourceId,$generation),$token)
            ||($origin!==null&&$origin!=='https://'.$host)||($_POST['confirmed']??null)!=='yes'){
            http_response_code(403);exit('Medewerkerskoppeling niet bevestigd of formulier gewijzigd.');
        }
        $inventory=OfficeFtdWeekSource::personInventory();
        (new OfficeFtdPersonLinkStore($db))->link($actor,$project,$inventory['json'],$inventory['instance'],$fingerprint,
            $sourceId,$generation,$positive($_POST['target_id']??null),$reason,time(),$inventory['maxAge']);
        header('Location: '.$route.'?person_project='.$project.'&person_saved=1',true,303);exit;
    }
    if($method==='POST'&&($_POST['action']??null)==='refresh_hours') {
        if(!$refreshEnabled){http_response_code(404);exit;}
        require_once $src.'Inzet/OfficeFtdWeekSource.php';
        $year=$positive($_POST['year']??null);$week=$positive($_POST['week']??null);
        $fingerprint=$_POST['scope_fingerprint']??null;$token=$_POST['csrf']??null;
        $origin=$_SERVER['HTTP_ORIGIN']??null;
        if(!is_string($fingerprint)||!preg_match('/^[a-f0-9]{64}$/D',$fingerprint)||!is_string($token)
            ||!hash_equals(OfficeFtdWeekSource::refreshToken($secret,$operator->sessionId,$year,$week,$fingerprint),$token)
            ||($origin!==null&&$origin!=='https://'.$host)||($_POST['confirmed']??null)!=='yes'){
            http_response_code(403);exit('Verversing niet bevestigd of formulier gewijzigd.');
        }
        $ids=array_column($service->projects($actor,true),'id');
        $receipt=OfficeFtdWeekSource::refresh($db,$operator->operatorId,$ids,$year,$week,$fingerprint);
        error_log('[FTD source refresh] operator='.$actor.' period='.$year.'-W'.$week.' revision='.$receipt['revision']);
        header('Location: '.$route.'?hours_refreshed=1&year='.$year.'&week='.$week,true,303);exit;
    }
    if($method==='POST') {
        $submitted=$_POST['csrf']??null;$fingerprint=$_POST['source_sha256']??null;
        $origin=$_SERVER['HTTP_ORIGIN']??null;
        if(!is_string($submitted)||!hash_equals($csrf,$submitted)||!is_string($fingerprint)||!hash_equals($sha,$fingerprint)
            ||($origin!==null&&$origin!=='https://'.$host)) {http_response_code(403);exit('Formulier of bron gewijzigd. Vernieuw de pagina.');}
        if(($_POST['confirmed']??null)!=='yes') throw new DomainException('Bevestig de projectoverdracht.');
        $action=$_POST['action']??null;$reason=$_POST['reason']??null;
        if(!is_string($action)||!is_string($reason)) throw new DomainException('Ongeldige aanvraag.');
        $target=$action==='link'?$positive($_POST['target_id']??null):null;
        $project=$service->transfer($actor,$json,$instance,$fingerprint,$positive($_POST['source_id']??null),
            $positive($_POST['generation']??null),$action,$target,$reason);
        header('Location: '.$route.'?saved=1',true,303);exit;
    }
    if(($_GET['saved']??null)==='1') {$result='Projectoverdracht verwerkt. Controleer de actuele koppeling hieronder.';}
    $preview=$service->preview($actor,$json,$instance);
    $targets=$service->projects($actor,true);
    $canCreate=$service->canCreate($actor);
    if($personEnabled&&isset($_GET['person_project'])){
        require_once $src.'Inzet/OfficeFtdWeekSource.php';
        try{
            $personProject=$positive($_GET['person_project']);
            if(!in_array($personProject,array_column($targets,'id'),true))throw new DomainException('Beheerrecht op beoordelingsproject vereist.');
            $inventory=OfficeFtdWeekSource::personInventory();
            $personStore=new OfficeFtdPersonLinkStore($db);
            $personPreview=$personStore->preview($actor,$personProject,$inventory['json'],$inventory['instance'],time(),$inventory['maxAge']);
            $personTargets=$personStore->reviewTargets($actor,$personProject);
            $personPage=filter_var($_GET['person_page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>500]])?:1;
            if(($_GET['person_saved']??null)==='1')$personMessage='Controleer de actuele beoordeelde koppeling hieronder.';
        }catch(Throwable $e){
            $personPreview=null;$personTargets=[];
            error_log('FTD person review unavailable: '.get_class($e));
            $personMessage='Medewerkersbron niet beschikbaar voor dit project. Controleer rechten, schema en private inventaris.';
        }
    }
    if($refreshEnabled){
        require_once $src.'Inzet/OfficeFtdWeekSource.php';
        $date=new DateTimeImmutable('now',new DateTimeZone('Europe/Brussels'));
        $year=filter_var($_GET['year']??$date->format('o'),FILTER_VALIDATE_INT);
        $week=filter_var($_GET['week']??$date->format('W'),FILTER_VALIDATE_INT);
        try{
            if(!is_int($year)||!is_int($week))throw new DomainException('Ongeldige week.');
            $fingerprint=OfficeFtdWeekSource::prepareRefresh($db,$operator->operatorId,array_column($targets,'id'),$year,$week,time());
            $refreshForm=['year'=>$year,'week'=>$week,'fingerprint'=>$fingerprint,
                'token'=>OfficeFtdWeekSource::refreshToken($secret,$operator->sessionId,$year,$week,$fingerprint)];
            if(($_GET['hours_refreshed']??null)==='1')$refreshMessage='Verversing aangevraagd. Controleer het actuele bronbewijs in de weekplanning.';
        }catch(Throwable $e){
            error_log('FTD week refresh preparation unavailable: '.get_class($e));
            $refreshMessage='Urenbron nog niet vrijgegeven voor deze week. Controleer koppelingen, scope en bronversheid.';
        }
    }
} catch(DomainException|InvalidArgumentException|JsonException $e) {
    $error=$e instanceof DomainException?$e->getMessage():'FTD-export of koppeling is ongeldig.';
    http_response_code(422);
} catch(Throwable $e) {
    error_log('FTD project import unavailable: '.get_class($e));
    $error='FTD-import tijdelijk niet beschikbaar. Controleer de private export, configuratie en schemavrijgave.';
    http_response_code(503);
}
$labels=['linked'=>'Gekoppeld','linked_historical'=>'Historisch gekoppeld','candidate_review'=>'Bestaand project mogelijk',
    'new_project_review'=>'Nieuw project beoordelen','historical_review'=>'Historisch werk beoordelen',
    'identity_reused_review'=>'Bron-ID opnieuw gebruikt','mapping_target_unavailable'=>'Doel niet toegankelijk'];
$page=filter_var($_GET['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>500]])?:1;
?><!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>FTD-projectoverdracht · CompanyControl</title></head><body><main>
<p><a href="/office-test/instellingen">Instellingen</a> / FTD-projectoverdracht</p>
<h1>FTD-projectoverdracht</h1>
<p>Eenmalige gecontroleerde overname. CompanyControl beheert het project; FTD blijft bron van geschreven uren. Geen facturen of uren worden hier gewijzigd.</p>
<?php if($error!==null): ?><p role="alert"><?= $h($error) ?></p><p><a href="<?= $route ?>">Opnieuw openen</a></p><?php endif; ?>
<?php if($result!==null): ?><p role="status"><?= $h($result) ?></p><?php endif; ?>
<?php if($preview!==null): ?>
<?php if($personEnabled): ?>
<section class="card"><h2>FTD-medewerkers koppelen</h2>
<p>Koppel uitsluitend een gecontroleerde bronidentiteit aan een bestaand actief teamlid. Geen nieuwe medewerker, account, teamtoewijzing of toegangsrecht.</p>
<form method="get" action="<?= $route ?>"><label>Beoordelingsproject <select name="person_project" required>
<option value="">Kies beheerd project</option>
<?php foreach($targets as $target): ?><option value="<?= $h($target['id']) ?>"<?= $personProject===$target['id']?' selected':'' ?>><?= $h($projectLabel($target)) ?></option><?php endforeach; ?>
</select></label><button type="submit">Medewerkers controleren</button></form>
<?php if($personMessage!==null): ?><p role="status"><?= $h($personMessage) ?></p><?php endif; ?>
<?php if($personPreview!==null): ?>
<p><?= $h($personPreview['person_count']) ?> bronmedewerkers · export <?= $h($personPreview['exported_at']) ?><?= $personPreview['fresh']?'':' · verlopen, geen koppeling toegestaan' ?></p>
<datalist id="ftd-person-targets"><?php foreach($personTargets as $person): ?><option value="<?= $h($person['id']) ?>" label="<?= $h($person['display_name']) ?>"></option><?php endforeach; ?></datalist>
<?php foreach(array_slice($personPreview['people'],($personPage-1)*20,20) as $personRow): ?>
<article><h3><?= $h($personRow['name']) ?></h3>
<p>Bron-ID <?= $h($personRow['source_id']) ?> / <?= $h($personRow['source_generation']) ?> · <?= $h(match($personRow['state']){
'linked'=>'Gekoppeld','linked_historical'=>'Historische koppeling','candidate_review'=>'Naamkandidaat beoordelen','missing_mapping_review'=>'Koppeling ontbreekt','historical_review'=>'Historische bron beoordelen','identity_reused_review'=>'Bron-ID opnieuw gebruikt','mapping_target_unavailable'=>'Doel niet toegankelijk',default=>'Beoordeling vereist'}) ?></p>
<?php if($personRow['office_person']!==null): ?><p>Office: <?= $h($personRow['office_person']['display_name']) ?> (#<?= $h($personRow['office_person']['id']) ?>)</p><?php endif; ?>
<?php if($personPreview['fresh']&&$personTargets!==[]&&in_array($personRow['state'],['candidate_review','missing_mapping_review'],true)&&!$personRow['archived']): ?>
<?php if($personRow['candidates']!==[]): ?><p>Naamkandidaten (geen automatische match): <?php foreach($personRow['candidates'] as $candidate): ?><?= $h($candidate['display_name'].' (#'.$candidate['id'].')') ?> · <?php endforeach; ?></p><?php endif; ?>
<form method="post" action="<?= $route ?>">
<input type="hidden" name="action" value="link_person">
<input type="hidden" name="person_project" value="<?= $h($personProject) ?>">
<input type="hidden" name="source_id" value="<?= $h($personRow['source_id']) ?>">
<input type="hidden" name="generation" value="<?= $h($personRow['source_generation']) ?>">
<input type="hidden" name="source_sha256" value="<?= $h($personPreview['source_sha256']) ?>">
<input type="hidden" name="csrf" value="<?= $h(OfficeFtdPersonLinkStore::linkToken($secret,$operator->sessionId,$personProject,$personPreview['source_sha256'],$personRow['source_id'],$personRow['source_generation'])) ?>">
<label>Actief Office-teamlid (ID) <input name="target_id" list="ftd-person-targets" inputmode="numeric" pattern="[0-9]+" required></label>
<label>Reden / gecontroleerde herkomst <input name="reason" required maxlength="500"></label>
<label><input type="checkbox" name="confirmed" value="yes" required> Identiteit gecontroleerd; bevestig uitsluitend deze medewerker.</label>
<button type="submit">Medewerker koppelen</button></form>
<?php endif; ?></article>
<?php endforeach; ?>
<nav aria-label="Medewerkerspaginering"><?php if($personPage>1): ?><a href="<?= $route ?>?person_project=<?= $h($personProject) ?>&amp;person_page=<?= $h($personPage-1) ?>">Vorige</a> <?php endif; ?>
<span>Pagina <?= $h($personPage) ?></span><?php if($personPage*20<$personPreview['person_count']): ?> <a href="<?= $route ?>?person_project=<?= $h($personProject) ?>&amp;person_page=<?= $h($personPage+1) ?>">Volgende</a><?php endif; ?></nav>
<?php endif; ?></section>
<?php endif; ?>
<?php if($refreshEnabled): ?>
<section class="card"><h2>FTD-urenbron verversen</h2>
<p>Alleen de private bronmomentopname wordt bijgewerkt. Geen uren goedkeuren, boeken of verwijderen.</p>
<form method="get" action="<?= $route ?>"><label>ISO-jaar <input type="number" name="year" min="2020" max="2100" value="<?= $h($year??'') ?>" required></label>
<label>Week <input type="number" name="week" min="1" max="53" value="<?= $h($week??'') ?>" required></label>
<button type="submit">Week controleren</button></form>
<?php if($refreshMessage!==null): ?><p role="status"><?= $h($refreshMessage) ?></p><?php endif; ?>
<?php if($refreshForm!==null): ?>
<form method="post" action="<?= $route ?>">
<input type="hidden" name="action" value="refresh_hours">
<input type="hidden" name="year" value="<?= $h($refreshForm['year']) ?>">
<input type="hidden" name="week" value="<?= $h($refreshForm['week']) ?>">
<input type="hidden" name="scope_fingerprint" value="<?= $h($refreshForm['fingerprint']) ?>">
<input type="hidden" name="csrf" value="<?= $h($refreshForm['token']) ?>">
<label><input type="checkbox" name="confirmed" value="yes" required> Bevestig verversing van de gecontroleerde volledige weekscope.</label>
<button type="submit">Urenbron verversen</button>
</form>
<p><a href="/office-test/projecten?view=inzet&amp;tab=planning&amp;year=<?= $h($refreshForm['year']) ?>&amp;week=<?= $h($refreshForm['week']) ?>">Open weekplanning</a></p>
<?php endif; ?></section>
<?php endif; ?>
<section class="card"><h2>Broninventaris</h2><p><?= $h($preview['project_count']) ?> projecten · export <?= $h($preview['exported_at']) ?></p>
<p><?php foreach($preview['counts'] as $state=>$count): ?><?= $h($labels[$state]??$state) ?>: <?= $h($count) ?> · <?php endforeach; ?></p>
<?php if(!$preview['customer_source_available']): ?><p>Klantbron niet beschikbaar; geen klantgegevens aanvullen op basis van aannames.</p><?php endif; ?>
</section>
<datalist id="ftd-targets"><?php foreach($targets as $target): ?><option value="<?= $h($target['id']) ?>" label="<?= $h($projectLabel($target)) ?>"></option><?php endforeach; ?></datalist>
<?php foreach(array_slice($preview['projects'],($page-1)*20,20) as $row): ?>
<section class="card"><h2><?= $h($row['name']) ?></h2>
<p><?= $h($labels[$row['state']]??$row['state']) ?> · FTD <?= $h($row['source_id']) ?> / <?= $h($row['source_generation']) ?><?= $row['archived']?' · Gearchiveerd':'' ?></p>
<?php if($row['customer']!==null): ?><p>FTD-klant: <?= $h($row['customer']['name']) ?><?= $row['customer']['archived']?' (gearchiveerd)':'' ?> · alleen bronreferentie</p><?php endif; ?>
<?php if($row['office_project']!==null): ?><p>Office: <?= $h($projectLabel($row['office_project'])) ?></p>
<?php elseif($row['state']==='mapping_target_unavailable'): ?><p>Geen wijziging mogelijk zonder controle van de bestaande koppeling.</p>
<?php else: ?>
<?php if($row['candidates']!==[]): ?><p>Mogelijke bestaande projecten:</p><ul><?php foreach($row['candidates'] as $candidate): ?><li><?= $h($projectLabel($candidate).($candidate['code']===null?'':' (ID '.$candidate['id'].')')) ?></li><?php endforeach; ?></ul><?php endif; ?>
<form method="post" action="<?= $route ?>">
<input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="source_sha256" value="<?= $h($sha) ?>">
<input type="hidden" name="source_id" value="<?= $h($row['source_id']) ?>"><input type="hidden" name="generation" value="<?= $h($row['source_generation']) ?>">
<label>Actie <select name="action"><option value="link">Bestaand project koppelen</option><?php if($canCreate&&$row['state']==='new_project_review'&&!$row['archived']): ?><option value="create">Nieuw project in voorbereiding aanmaken</option><?php endif; ?></select></label>
<label>Office-project-ID (alleen bij koppelen) <input name="target_id" list="ftd-targets" inputmode="numeric" pattern="[0-9]+"></label>
<label>Reden / gecontroleerde herkomst <input name="reason" required maxlength="500"></label>
<label><input type="checkbox" name="confirmed" value="yes" required> Identiteit gecontroleerd; bevestig uitsluitend dit project.</label>
<button type="submit">Overdracht bevestigen</button>
</form>
<?php endif; ?></section>
<?php endforeach; ?>
<nav aria-label="Paginering"><?php if($page>1): ?><a href="<?= $route ?>?page=<?= $page-1 ?>">Vorige</a> <?php endif; ?><span>Pagina <?= $page ?></span><?php if($page*20<$preview['project_count']): ?> <a href="<?= $route ?>?page=<?= $page+1 ?>">Volgende</a><?php endif; ?></nav>
<?php endif; ?></main></body></html>
