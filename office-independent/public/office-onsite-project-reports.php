<?php
declare(strict_types=1);

use Brebo\Office\Inzet\OnSiteProjectReportRuntime as Runtime;
use Brebo\Office\Inzet\OnSiteEmployeeLanguageClient;
use Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider;
use Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$fail=static function(int $code,string $message): never {http_response_code($code);exit($message);};
$method=$_SERVER['REQUEST_METHOD']??'';
if(!in_array($method,['GET','POST'],true)){header('Allow: GET, POST');$fail(405,'Methode niet toegestaan.');}
require_once dirname(__DIR__).'/src/Inzet/OnSiteProjectReportRuntime.php';
require_once dirname(__DIR__).'/src/Inzet/OnSiteEmployeeLanguageClient.php';
if(!Runtime::enabled())$fail(503,'OnSite-meldingen nog niet vrijgegeven.');
if(!Runtime::correctHost())$fail(403,'Ongeldige omgeving.');
if($method==='POST'&&($_SERVER['HTTP_ORIGIN']??'')!=='https://office-test.brebobv.nl')$fail(403,'Ongeldige oorsprong.');
$id=static function(mixed $v): int {
    if((!is_string($v)&&!is_int($v))||!preg_match('/^[1-9][0-9]{0,18}$/D',(string)$v)||(string)(int)$v!==(string)$v)
        throw new InvalidArgumentException('invalid_id');
    return (int)$v;
};
$h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$kinds=['progress'=>'Voortgang','question'=>'Vraag','defect'=>'Gebrek','safety'=>'Veiligheid',
    'material_request'=>'Materiaalaanvraag','ready'=>'Gereedmelding'];
try{
    $db=Runtime::connect();
    foreach(['OfficeMount','WebsiteCrmOperatorContext','WebsiteCrmOperatorSessionProviderInterface',
        'WebsiteOfficeCrmSessionRepository','WebsiteOfficeCrmCookieSessionProvider'] as $name)
        require_once dirname(__DIR__).'/src/Intake/'.$name.'.php';
    $sessions=new WebsiteOfficeCrmCookieSessionProvider(new WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time());
    $operator=$sessions->currentOperator();
    if($operator===null){header('Location: /office-test/inloggen',true,302);exit;}
    $operatorId=$id($operator->operatorId);$project=$id($_GET['id']??null);
    $repo=Runtime::reports($db);
    $url='/office-test/projecten/onsite-meldingen?id='.$project;
    if($method==='GET'&&isset($_GET['event'])&&(isset($_GET['photo'])||isset($_GET['document'])||isset($_GET['voice']))){
        $types=array_intersect(['photo','document','voice'],array_keys($_GET));
        if(count($types)!==1)throw new InvalidArgumentException('invalid_attachment');
        $type=reset($types);
        $file=$type==='photo'
            ?$repo->managerPhoto($operatorId,$project,(string)$_GET['event'],$id($_GET[$type]))
            :$repo->managerAttachment($operatorId,$project,(string)$_GET['event'],$id($_GET[$type]));
        $expected=match($type){'photo'=>'image/jpeg','document'=>'application/pdf','voice'=>'audio/wav'};
        if($file['mime_type']!==$expected)throw new DomainException('invalid_attachment_type');
        header('Content-Type: '.$expected);
        header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode($file['filename']));
        header('Content-Length: '.filesize($file['path']));
        readfile($file['path']);exit;
    }
    $secret=getenv('OFFICE_TEST_INZET_CSRF_SECRET');
    if(!is_string($secret)||strlen($secret)<32||!preg_match('/^[a-f0-9]{64}$/D',$operator->sessionId))
        throw new RuntimeException('csrf_configuration_missing');
    $csrf=hash_hmac('sha256','office-onsite-project-report:v1:'.$operator->sessionId.':'.$project,$secret);
    $translation=null;$translationEvent=null;$translationError=false;
    if($method==='POST'){
        if((int)($_SERVER['CONTENT_LENGTH']??0)>16000)$fail(413,'Formulier te groot.');
        if(!is_string($_POST['csrf']??null)||!hash_equals($csrf,$_POST['csrf'])
            ||!is_string($_POST['event']??null))$fail(403,'Formulier niet toegestaan.');
        if(($_POST['action']??null)==='review'){
            if(!is_string($_POST['note']??null))$fail(403,'Formulier niet toegestaan.');
            $repo->review($operatorId,$project,$_POST['event'],$_POST['note']);
            header('Location: '.$url.'&saved=1',true,303);exit;
        }
        if(($_POST['action']??null)!=='translate'||($_POST['processing_consent']??null)!=='1')
            $fail(403,'Formulier niet toegestaan.');
        if(!OnSiteEmployeeLanguageClient::enabled())$fail(503,'Taalservice nog niet vrijgegeven.');
        $translationEvent=$_POST['event'];$selected=null;
        foreach($repo->forManager($operatorId,$project) as $candidate)
            if($candidate['event_id']===$translationEvent){$selected=$candidate;break;}
        if($selected===null)$fail(403,'Geen toegang tot deze melding.');
        try{
            $translation=(new OnSiteEmployeeLanguageClient())->translate($selected['original_text'],$selected['source_language'],'nl');
        }catch(Throwable $e){$translationError=true;}
        // Re-evaluate the exact project ACL and record after the external call.
        $rows=$repo->forManager($operatorId,$project);$stillAuthorized=false;
        foreach($rows as $candidate)
            if($candidate['event_id']===$translationEvent&&$candidate['original_text']===$selected['original_text']){$stillAuthorized=true;break;}
        if(!$stillAuthorized)$fail(403,'Geen toegang tot deze melding.');
    }else $rows=$repo->forManager($operatorId,$project);
    echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>OnSite projectmeldingen</title><link rel="stylesheet" href="/office-test/assets/office-project.css"></head><body class="office-project-page"><main><section>';
    echo '<p><a href="/office-test/projecten/detail?id='.$project.'&amp;tab=dossier">Terug naar projectdossier</a></p><h1>OnSite projectmeldingen</h1><p class="project-muted">Project '.$project.' · ontvangen berichten van medewerkers. Beoordelen is geen bestel-, kwaliteits- of opleveringsgoedkeuring.</p>';
    if(($_GET['saved']??'')==='1')echo '<p role="status">Beoordeling vastgelegd.</p>';
    if($rows===[])echo '<p>Geen meldingen ontvangen.</p>';
    foreach($rows as $row){
        echo '<article class="project-panel"><h2>'.$h($kinds[$row['kind']]??$row['kind']).' · '.$h($row['display_name']).'</h2>';
        echo '<p class="project-muted">'.$h($row['received_at']).' UTC · '.$h($row['source_language']??'Taal onbekend').' · '.$h($row['package_code']??'Algemeen project');
        if($row['release_revision']!==null)echo ' · revisie '.$h($row['release_revision']);
        echo '</p><p><strong>Originele tekst</strong></p><p>'.nl2br($h($row['original_text']),false).'</p>';
        if(OnSiteEmployeeLanguageClient::enabled()&&trim($row['original_text'])!==''){
            if($translationEvent===$row['event_id']){
                if($translationError)echo '<p role="status">Vertaling tijdelijk niet beschikbaar. De originele melding blijft behouden.</p>';
                elseif(($translation['status']??null)==='translated')echo '<p><strong>Nederlandse vertaling (AI-voorstel)</strong></p><p>'.nl2br($h($translation['translated_text']),false).'</p><p>Controleer maten, technische termen en veiligheidsinstructies aan de hand van het origineel.</p>';
                else echo '<p role="status">Taal of vertaling onzeker; laat de oorspronkelijke tekst beoordelen.</p>';
            }
            echo '<form method="post" action="'.$h($url).'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="action" value="translate"><input type="hidden" name="event" value="'.$h($row['event_id']).'"><label><input type="checkbox" name="processing_consent" value="1" required> Verwerk de originele tekst via de vrijgegeven AI-taalservice</label><button type="submit">Vertaal naar Nederlands</button></form>';
        }
        if($row['material_request']!==null){
            $m=$row['material_request'];
            echo '<dl><dt>Materiaal</dt><dd>'.$h($m['material']).'</dd><dt>Hoeveelheid</dt><dd>'.$h($m['quantity'].' '.$m['unit']).'</dd><dt>Gewenst op</dt><dd>'.$h($m['needed_on']).'</dd><dt>Afleverlocatie</dt><dd>'.$h($m['delivery_location']).'</dd></dl><p>Dit is uitsluitend een aanvraag; bevoegde inkoop behandelt deze verder.</p>';
        }
        foreach($row['photos'] as $photo){
            $link=$url.'&event='.rawurlencode($row['event_id']).'&photo='.(int)$photo['document_id'];
            echo '<p><a href="'.$h($link).'">Projectfoto '.$h($photo['position']).' openen</a></p>';
        }
        foreach($row['documents'] as $document){
            $link=$url.'&event='.rawurlencode($row['event_id']).'&document='.(int)$document['document_id'];
            echo '<p><a href="'.$h($link).'">Document: '.$h($document['original_filename']).' downloaden</a></p>';
        }
        foreach($row['voice'] as $voice){
            $link=$url.'&event='.rawurlencode($row['event_id']).'&voice='.(int)$voice['document_id'];
            echo '<p><a href="'.$h($link).'">Spraakopname downloaden (WAV)</a></p>';
        }
        if($row['reviewed_at']!==null)echo '<p><strong>Beoordeeld '.$h($row['reviewed_at']).' UTC</strong></p><p>'.nl2br($h($row['review_note']),false).'</p>';
        else echo '<form method="post" action="'.$h($url).'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="action" value="review"><input type="hidden" name="event" value="'.$h($row['event_id']).'"><label>Terugkoppeling / vervolgactie <textarea name="note" rows="3" maxlength="2000" required></textarea></label><button type="submit">Beoordeling vastleggen</button></form>';
        echo '</article>';
    }
    echo '</section></main></body></html>';
}catch(InvalidArgumentException $e){$fail(422,'Ongeldige gegevens.');}
catch(DomainException $e){$fail(403,'Geen toegang of melding reeds beoordeeld.');}
catch(Throwable $e){error_log('Office OnSite reports failure: '.$e::class);$fail(503,'OnSite-meldingen tijdelijk niet beschikbaar.');}
