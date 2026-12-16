<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
// Same-origin HTML form POSTs need a real Origin; cross-origin referrers stay suppressed.
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$fail=static function(int $code,string $message): never {
    http_response_code($code); exit($message);
};
$method=$_SERVER['REQUEST_METHOD']??'';
if (!in_array($method,['GET','POST'],true)) { header('Allow: GET, POST'); $fail(405,'Methode niet toegestaan.'); }
if (getenv('OFFICE_BASE_PATH')!=='/office-test' ||
    getenv('OFFICE_TEST_ONSITE_WORKPACKAGES_ENABLED')!=='enabled' ||
    getenv('OFFICE_TEST_ONSITE_WORKPACKAGES_SCHEMA_VERIFIED')!=='enabled' ||
    getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')!=='enabled' ||
    getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')!=='enabled') $fail(503,'Werkpakketten zijn nog niet vrijgegeven.');
if (getenv('OFFICE_PUBLIC_HOST')!=='office-test.brebobv.nl' ||
    ($_SERVER['HTTP_HOST']??'')!=='office-test.brebobv.nl' || ($_SERVER['HTTPS']??'')!=='on') $fail(403,'Ongeldige omgeving.');
if ($method==='POST' && ($_SERVER['HTTP_ORIGIN']??'')!=='https://office-test.brebobv.nl') $fail(403,'Ongeldige oorsprong.');
$id=static function(mixed $value,bool $zero=false): int {
    if ((!is_string($value)&&!is_int($value)) || !preg_match($zero?'/^(?:0|[1-9][0-9]{0,18})$/D':'/^[1-9][0-9]{0,18}$/D',(string)$value)
        || (string)(int)$value!==(string)$value) throw new InvalidArgumentException('invalid_id');
    return (int)$value;
};
$h=static fn(mixed $value): string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$categories=['drawing'=>'Tekening','detail'=>'Detail','product_sheet'=>'Productblad','instruction'=>'Werkinstructie',
    'order_form'=>'Bestelformulier','safety'=>'Veiligheid','quality'=>'Kwaliteit','other'=>'Overig'];
try {
    foreach (['OfficeMount','WebsiteCrmOperatorContext','WebsiteCrmOperatorSessionProviderInterface',
        'WebsiteOfficeCrmSessionRepository','WebsiteOfficeCrmCookieSessionProvider'] as $name)
        require_once dirname(__DIR__).'/src/Intake/'.$name.'.php';
    foreach (['OnSiteDeviceTokenRepository','OnSiteWorkPackageRepository'] as $name)
        require_once dirname(__DIR__).'/src/Inzet/'.$name.'.php';
    $dsn=getenv('OFFICE_INTAKE_PDO_DSN');
    if (!is_string($dsn)||!str_starts_with($dsn,'mysql:')) throw new RuntimeException('database_unavailable');
    $db=new PDO($dsn,getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false
    ]);
    if ($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test') throw new RuntimeException('invalid_database_scope');
    $sessions=new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
        new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time());
    $operator=$sessions->currentOperator();
    if ($operator===null) { header('Location: /office-test/inloggen',true,302); exit; }
    $operatorId=$id($operator->operatorId);
    $projectId=$id($_GET['id']??null);
    $secret=getenv('OFFICE_TEST_INZET_CSRF_SECRET');
    if (!is_string($secret)||strlen($secret)<32||!preg_match('/^[a-f0-9]{64}$/D',$operator->sessionId))
        throw new RuntimeException('csrf_configuration_missing');
    $csrf=hash_hmac('sha256','office-onsite-work-package:v1:'.$operator->sessionId,$secret);
    $repo=new \Brebo\Office\Inzet\OnSiteWorkPackageRepository($db);
    // This view independently verifies native manage permissions.
    $view=$repo->managementView($operatorId,$projectId);
    $nodeId=isset($_GET['node'])?$id($_GET['node']):null;
    $node=null;
    foreach ($view['nodes'] as $item) if ((int)$item['id']===$nodeId) $node=$item;
    if ($nodeId!==null && $node===null) $fail(404,'Werkpakket niet gevonden.');
    if ($method==='POST') {
        if ($node===null || !is_string($_POST['csrf']??null) || !hash_equals($csrf,$_POST['csrf'])
            || ($_POST['action']??null)!=='release') $fail(403,'Formulier niet toegestaan.');
        if ((int)($_SERVER['CONTENT_LENGTH']??0)>100000) $fail(413,'Formulier te groot.');
        $people=$_POST['recipients']??[]; $docs=$_POST['documents']??[];
        $instructions=$_POST['instructions']??null;
        if (!is_array($people)||!is_array($docs)||!is_string($instructions)) throw new InvalidArgumentException('invalid_release');
        $recipients=array_map(static fn($v)=>$id($v),array_values($people));
        if ($recipients===[] && ($_POST['confirm_unpublish']??'')!=='yes')
            $fail(422,'Selecteer medewerkers of bevestig dat het pakket wordt ingetrokken.');
        $documents=[];
        foreach ($docs as $docId=>$category) {
            if ($category==='') continue;
            if (!is_string($category)||!isset($categories[$category])) throw new InvalidArgumentException('invalid_category');
            $documents[$id($docId)]=$category;
        }
        $technical=null;
        $technicalRow=$_POST['technical_row']??'';$technicalDoc=$_POST['technical_document']??'';$technicalConfirm=$_POST['technical_confirm']??'';
        if(!is_string($technicalRow)||!is_string($technicalDoc)||!is_string($technicalConfirm))throw new InvalidArgumentException('invalid_technical_review');
        if($technicalRow!==''||$technicalDoc!==''||$technicalConfirm!==''){
            if($technicalConfirm!=='yes'||!preg_match('/^([1-9][0-9]{0,18}):([1-9][0-9]{0,18}):([a-f0-9]{64})$/D',$technicalRow,$source)
                ||!preg_match('/^([1-9][0-9]{0,18}):([a-f0-9]{64})$/D',$technicalDoc,$file))
                throw new DomainException('technical_review_invalid');
            $docId=$id($file[1]);
            if(isset($documents[$docId])&&$documents[$docId]!=='instruction')throw new DomainException('technical_review_document_category');
            $documents[$docId]='instruction';
            $technical=['confirmed'=>true,'baseline_id'=>$id($source[1]),'source_row_id'=>$source[2],
                'source_sha256'=>$source[3],'document_id'=>$docId,'document_sha256'=>$file[2]];
        }
        // Every revision is an explicit, complete release. The service rechecks
        // live membership, document context and revision inside its transaction.
        $repo->release($operatorId,$projectId,$nodeId,$id($_POST['wbs_revision']??null),
            $id($_POST['release_revision']??null,true),$instructions,$recipients,$documents,$technical);
        header('Location: /office-test/projecten/werkpakketten?id='.$projectId.'&node='.$nodeId.'&saved=1',true,303);
        exit;
    }
    $url='/office-test/projecten/werkpakketten?id='.$projectId;
    echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>OnSite werkpakketten</title><link rel="stylesheet" href="/office-test/assets/office-project.css"></head><body class="office-project-page project-package-release-page"><main>';
    echo '<p><a href="/office-test/projecten/detail?id='.$projectId.'&amp;tab=wbs-rbs">Terug naar Werkpakketten</a></p><h1>OnSite-vrijgave</h1><p class="project-muted">Kies een werkpakket, stel de instructie vast en geef documenten gericht vrij aan de geselecteerde projectmedewerkers.</p>';
    if (($_GET['saved']??'')==='1') echo '<p role="status">Nieuwe revisie vrijgegeven.</p>';
    echo '<section class="project-panel project-package-select"><h2>Werkpakket kiezen</h2><form class="office-dossier-form" method="get" action="/office-test/projecten/werkpakketten"><input type="hidden" name="id" value="'.$projectId.'"><label>Werkpakket <select name="node" required><option value="">Selecteer</option>';
    foreach ($view['nodes'] as $item) echo '<option value="'.$h($item['id']).'"'.((int)$item['id']===$nodeId?' selected':'').'>'.$h($item['code'].' — '.$item['title']).'</option>';
    echo '</select></label><button type="submit">Openen</button></form></section>';
    if ($node!==null) {
        require __DIR__.'/office-onsite-material-preparation-panel.php';
        $current=(int)($node['release_revision']??0);
        $selected=array_map(static fn($p)=>(int)$p['person_id'],$node['recipients']);
        $selectedDocs=[];
        foreach ($node['documents'] as $doc) $selectedDocs[(int)$doc['document_id']]=$doc['category'];
        $releaseState=$current===0?'Concept':((int)$node['wbs_revision']!==(int)$node['revision']?'Nieuwe vrijgave nodig':($node['recipients']===[]?'Ingetrokken':'Vrijgaverevisie vastgelegd'));
        echo '<section class="project-panel project-package-release"><div class="project-section-heading"><div><h2>'.$h($node['title']).'</h2><p class="project-muted">'.$h($node['code']).' · Werkpakketrevisie '.$h($node['revision']).' · Vrijgaverevisie '.$current.'</p></div><span class="project-workspace-status">'.$h($releaseState).'</span></div>';
        if ($current>0 && (int)$node['wbs_revision']!==(int)$node['revision']) echo '<p role="alert">Het werkpakket is gewijzigd. De oude vrijgave is niet meer beschikbaar in OnSite.</p>';
        echo '<form class="office-dossier-form project-package-release-form" method="post" action="'.$h($url.'&node='.$nodeId).'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="action" value="release"><input type="hidden" name="wbs_revision" value="'.$h($node['revision']).'"><input type="hidden" name="release_revision" value="'.$current.'">';
        echo '<div class="project-package-release-grid"><div class="project-package-release-main"><h3>Werkinstructies</h3><label>Werkinstructie <textarea name="instructions" rows="8" maxlength="16000">'.$h($node['instructions']??'').'</textarea></label>';
        if(is_array($prep??null)&&$prep['materials']!==[]){
            echo '<fieldset><legend>Technische beoordeling en toewijzing stuk-/zaaglijst (optioneel)</legend><p>Selecteer één volledige geaccepteerde materiaalregel en een specifiek, afzonderlijk projectdocument. Controleer het bestand vooraf in het dossier. Office verifieert de bronidentiteit en toewijzing, niet de technische juistheid van het bestand. Een volgende vrijgaverevisie vereist opnieuw beoordeling.</p>';
            echo '<label>Materiaalregel uit werkbegroting<select name="technical_row"><option value="">Geen technische toewijzing</option>';
            foreach($prep['materials'] as $material){
                if($material['physical_quantity']===null||$material['unit']===null||bccomp($material['physical_quantity'],'0',4)<=0)continue;
                $value=$prep['baseline_id'].':'.$material['source_row_id'].':'.$prep['source_sha256'];
                echo '<option value="'.$h($value).'">'.$h($material['description'].' · '.$material['physical_quantity'].' '.$material['unit'].' · bron #'.$material['source_row_id']).'</option>';
            }
            echo '</select></label><label>Gecontroleerd document (wordt vrijgegeven als werkinstructie)<select name="technical_document"><option value="">Geen</option>';
            foreach($view['documents'] as $doc){
                if(!in_array($doc['mime_type'],\Brebo\Office\Inzet\OnSiteTechnicalDocumentReview::MIMES,true))continue;
                echo '<option value="'.$h($doc['id'].':'.$doc['sha256']).'">'.$h($doc['title'].' · '.substr($doc['sha256'],0,12)).'</option>';
            }
            echo '</select></label><label><input type="checkbox" name="technical_confirm" value="yes"> Het exacte bestand is technisch gecontroleerd (maatvoering, materiaal, bewerkingen en uitvoerbaarheid); deze volledige materiaalregel is aan dit werkpakket toegewezen. Geen automatische bestelling.</label></fieldset>';
        }
        echo '</div><div class="project-package-release-side"><fieldset><legend>Toegewezen medewerkers</legend>';
        if ($view['people']===[]) echo '<p>Geen actieve projectmedewerkers toegewezen.</p>';
        foreach ($view['people'] as $person) {
            $pid=(int)$person['id'];
            echo '<p><label><input type="checkbox" name="recipients[]" value="'.$pid.'"'.(in_array($pid,$selected,true)?' checked':'').'> '.$h($person['display_name']).' — '.$h($person['role_label']??'').'</label></p>';
        }
        echo '</fieldset></div><div class="project-package-release-docs"><fieldset><legend>Bijlagen vrijgeven</legend><p>Kies een categorie voor ieder document dat de ontvangers mogen openen. Documenten met andere beveiligde contexten zijn uitgesloten.</p>';
        if ($view['documents']===[]) echo '<p>Geen geschikte projectdocumenten.</p>';
        foreach ($view['documents'] as $doc) {
            $did=(int)$doc['id'];
            echo '<label>'.$h($doc['title']).' <select name="documents['.$did.']"><option value="">Niet vrijgeven</option>';
            foreach ($categories as $key=>$label) echo '<option value="'.$h($key).'"'.(($selectedDocs[$did]??'')===$key?' selected':'').'>'.$h($label).'</option>';
            echo '</select></label>';
        }
        echo '</fieldset></div></div><div class="project-package-release-actions"><label><input type="checkbox" name="confirm_unpublish" value="yes"> Zonder ontvangers de huidige vrijgave intrekken</label><button type="submit">Vrijgeven aan OnSite (nieuwe revisie)</button></div></form></section>';
        echo '<section class="project-panel"><h2>Leesbevestigingen huidige revisie</h2>';
        if ($node['recipients']===[]) echo '<p>Geen ontvangers.</p>';
        else {
            echo '<table><thead><tr><th>Medewerker</th><th>Bevestigd</th></tr></thead><tbody>';
            foreach ($node['recipients'] as $person) echo '<tr><td>'.$h($person['display_name']).'</td><td>'.$h($person['acknowledged_at']??'Nog niet bevestigd').'</td></tr>';
            echo '</tbody></table>';
        }
        echo '</section>';
    }
    echo '</main></body></html>';
} catch (InvalidArgumentException $e) { $fail(422,'Ongeldige werkpakketgegevens.'); }
catch (DomainException $e) {
    if(str_starts_with($e->getMessage(),'technical_review_'))$fail(409,'Technische vrijgave geweigerd. Controleer de actuele werkbegroting, volledige materiaaltoewijzing, exact document, ontvangers en herbeoordeling. Open het pakket opnieuw.');
    $fail($e->getMessage()==='package_manage_denied'?403:409,'Geen toegang of gewijzigde werkpakketgegevens. Open het pakket opnieuw.');
} catch (Throwable $e) {
    error_log('Office work package release failed: '.$e::class);
    $fail(503,'Werkpakketten tijdelijk niet beschikbaar.');
}
