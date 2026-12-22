<?php
declare(strict_types=1);

use Brebo\Office\Inzet\OnSiteProjectReportRuntime as Runtime;
use Brebo\Office\Inzet\OnSiteEmployeeLanguageClient;
use Brebo\Office\Inzet\OnSiteOfficeMessages;
use Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider;
use Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
// Same-origin HTML form POSTs need a real Origin; cross-origin referrers stay suppressed.
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; media-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$fail=static function(int $code,string $message): never {http_response_code($code);exit($message);};
$method=$_SERVER['REQUEST_METHOD']??'';
if(!in_array($method,['GET','POST'],true)){header('Allow: GET, POST');$fail(405,'Methode niet toegestaan.');}
require_once dirname(__DIR__).'/src/Inzet/OnSiteProjectReportRuntime.php';
require_once dirname(__DIR__).'/src/Inzet/OnSiteEmployeeLanguageClient.php';
require_once dirname(__DIR__).'/src/Inzet/OnSiteOfficeMessages.php';
if(!Runtime::enabled())$fail(503,'OnSite-meldingen nog niet vrijgegeven.');
if(!Runtime::correctHost())$fail(403,'Ongeldige omgeving.');
if($method==='POST'&&($_SERVER['HTTP_ORIGIN']??'')!=='https://office-test.brebobv.nl')$fail(403,'Ongeldige oorsprong.');
$id=static function(mixed $v): int {
    if((!is_string($v)&&!is_int($v))||!preg_match('/^[1-9][0-9]{0,18}$/D',(string)$v)||(string)(int)$v!==(string)$v)
        throw new InvalidArgumentException('invalid_id');
    return (int)$v;
};
$h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$kinds=['review'=>'Te beoordelen','progress'=>'Voortgang','question'=>'Vraag','defect'=>'Gebrek','safety'=>'Veiligheid',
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
    $outbound=OnSiteOfficeMessages::enabled()?Runtime::messages($db):null;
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
        $disposition=in_array($type,['photo','voice'],true)&&($_GET['download']??'')!=='1'?'inline':'attachment';
        $size=filesize($file['path']);
        if($type==='voice'){
            if(!is_int($size)||$size<6444||$size>960044)throw new DomainException('invalid_voice_size');
            $bytes=file_get_contents($file['path'],false,null,0,960045);
            if(!is_string($bytes)||strlen($bytes)!==$size)throw new RuntimeException('voice_read_failed');
            // Use the same canonical PCM validation as upload; no untrusted media type.
            OnSiteEmployeeLanguageClient::wave(base64_encode($bytes));
            header('Content-Type: audio/wav');
            header("Content-Disposition: ".$disposition."; filename*=UTF-8''".rawurlencode($file['filename']));
            header('Accept-Ranges: bytes');
            $range=$_SERVER['HTTP_RANGE']??'';
            if($range!==''){
                $bounds=is_string($range)?\Brebo\Office\Inzet\OnSiteProjectReports::voiceByteRange($range,$size):null;
                if($bounds===null){http_response_code(416);header('Content-Range: bytes */'.$size);header('Content-Length: 0');exit;}
                [$start,$end]=$bounds;
                http_response_code(206);header('Content-Range: bytes '.$start.'-'.$end.'/'.$size);
                $bytes=substr($bytes,$start,$end-$start+1);
            }
            header('Content-Length: '.strlen($bytes));echo $bytes;exit;
        }
        header('Content-Type: '.$expected);
        header("Content-Disposition: ".$disposition."; filename*=UTF-8''".rawurlencode($file['filename']));
        header('Content-Length: '.$size);
        readfile($file['path']);exit;
    }
    $secret=getenv('OFFICE_TEST_INZET_CSRF_SECRET');
    if(!is_string($secret)||strlen($secret)<32||!preg_match('/^[a-f0-9]{64}$/D',$operator->sessionId))
        throw new RuntimeException('csrf_configuration_missing');
    $csrf=hash_hmac('sha256','office-onsite-project-report:v1:'.$operator->sessionId.':'.$project,$secret);
    $translation=null;$translationEvent=null;$translationError=false;
    $transcription=null;$transcriptionEvent=null;$transcriptionDocument=null;$transcriptionError=false;
    if($method==='POST'){
        if((int)($_SERVER['CONTENT_LENGTH']??0)>16000)$fail(413,'Formulier te groot.');
        if(!is_string($_POST['csrf']??null)||!hash_equals($csrf,$_POST['csrf'])
            ||!is_string($_POST['event']??null))$fail(403,'Formulier niet toegestaan.');
        if(($_POST['action']??null)==='send_office_message'){
            if($outbound===null)$fail(503,'Verzenden naar OnSite nog niet vrijgegeven.');
            if(!is_string($_POST['message_id']??null)||!is_string($_POST['body']??null)
                ||!is_array($_POST['recipients']??null)||!is_array($_POST['documents']??[]))
                $fail(422,'Kies de ontvangers en het bericht of de bijlagen.');
            $outbound->send($operatorId,$project,$_POST['message_id'],$_POST['body'],
                $_POST['recipients'],$_POST['documents']??[],$_POST['event']===''?null:$_POST['event']);
            header('Location: '.$url.'&sent=1#onsite-outbound',true,303);exit;
        }
        if(($_POST['action']??null)==='review'){
            if(!is_string($_POST['note']??null))$fail(403,'Formulier niet toegestaan.');
            $repo->review($operatorId,$project,$_POST['event'],$_POST['note']);
            header('Location: '.$url.'&saved=1',true,303);exit;
        }
        if(($_POST['action']??null)==='transcribe_voice'){
            if(($_POST['processing_consent']??null)!=='1')$fail(403,'Formulier niet toegestaan.');
            if(OnSiteEmployeeLanguageClient::readiness()!=='configured')$fail(503,'Taalservice nog niet vrijgegeven of geconfigureerd.');
            $transcriptionEvent=$_POST['event'];$transcriptionDocument=$id($_POST['voice_id']??null);
            $readVoice=static function()use($repo,$operatorId,$project,$transcriptionEvent,$transcriptionDocument):string{
                $file=$repo->managerAttachment($operatorId,$project,$transcriptionEvent,$transcriptionDocument);
                if($file['mime_type']!=='audio/wav')throw new DomainException('invalid_voice_type');
                $bytes=file_get_contents($file['path'],false,null,0,960045);
                if(!is_string($bytes))throw new RuntimeException('voice_read_failed');
                return OnSiteEmployeeLanguageClient::wave(base64_encode($bytes));
            };
            $encoded=$readVoice();
            try{$transcription=(new OnSiteEmployeeLanguageClient())->speech($encoded);}
            catch(Throwable $e){$transcriptionError=true;}
            // Re-evaluate the exact project, document and original bytes after the external call.
            if(!hash_equals(hash('sha256',$encoded),hash('sha256',$readVoice())))$fail(403,'Opname gewijzigd of niet toegankelijk.');
            $rows=$repo->forManager($operatorId,$project);
        }else{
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
        }
    }else $rows=$repo->forManager($operatorId,$project);
    echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>OnSite projectmeldingen</title><link rel="stylesheet" href="/office-test/assets/office-project.css"></head><body class="office-project-page"><main><section>';
    echo '<p><a href="/office-test/projecten/detail?id='.$project.'&amp;tab=overzicht">Terug naar project</a></p><h1>OnSite · Communicatie</h1><p class="project-muted">Project '.$project.' · ontvangen berichten van medewerkers. Beoordelen is geen bestel-, kwaliteits- of opleveringsgoedkeuring.</p>';
    if(($_GET['saved']??'')==='1')echo '<p role="status">Beoordeling vastgelegd.</p>';
    echo '<nav class="project-tool-links" aria-label="OnSite communicatie"><a href="#onsite-inbox">Inbox</a><a href="#onsite-outbound">Nieuw bericht</a><a href="#onsite-sent">Verzonden</a></nav>';
    echo '<div class="project-onsite-canvas"><aside class="project-panel" id="onsite-outbound"><h2>Verzend naar OnSite</h2>';
    if($outbound===null)echo '<p>Rechtstreeks verzenden nog niet vrijgegeven op Office-test. Werkpakketten behouden hun bestaande vrijgave.</p>';
    else {
        $mailbox=$outbound->managementView($operatorId,$project);
        if(($_GET['sent']??'')==='1')echo '<p role="status">Bericht opgeslagen en beschikbaar voor de gekozen medewerkers. Ontvangst volgt na ophalen door OnSite.</p>';
        echo '<p>Kies bewust de ontvangers en bijlagen uit het projectdossier. Een bericht is geen uren-, bestel- of opleveringsgoedkeuring. Interne beoordelingsnotities blijven intern.</p>';
        echo '<form method="post" action="'.$h($url).'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="action" value="send_office_message"><input type="hidden" name="message_id" value="'.$h(OnSiteOfficeMessages::newId()).'">';
        echo '<label>Antwoord op melding (optioneel) <select name="event"><option value="">Nieuw projectbericht</option>';
        foreach($rows as $row)echo '<option value="'.$h($row['event_id']).'">'.$h($row['display_name'].' · '.($kinds[$row['kind']]??$row['kind']).' · '.$row['received_at']).'</option>';
        echo '</select></label><p>Bij een antwoord selecteer uitsluitend de oorspronkelijke melder.</p><fieldset><legend>Ontvangers</legend>';
        if($mailbox['people']===[])echo '<p>Geen actieve projectmedewerkers gekoppeld.</p>';
        foreach($mailbox['people'] as $person)echo '<label><input type="checkbox" name="recipients[]" value="'.$h($person['id']).'"> '.$h($person['display_name']).'</label>';
        echo '</fieldset><label>Bericht / instructie / OK <textarea name="body" rows="4" maxlength="4000"></textarea></label>';
        echo '<fieldset><legend>Bijlagen uit het projectdossier (maximaal 5)</legend>';
        if($mailbox['documents']===[])echo '<p>Geen geschikte documenten beschikbaar.</p>';
        foreach($mailbox['documents'] as $doc)echo '<label><input type="checkbox" name="documents[]" value="'.$h($doc['id']).'"> '.$h($doc['title'].' · '.$doc['mime_type']).'</label>';
        if(!OnSiteOfficeMessages::audioEnabled())echo '<p>Spraakbestanden blijven uitgeschakeld tot de afzonderlijke audiovrijgave.</p>';
        echo '</fieldset><button type="submit"'.($mailbox['people']===[]?' disabled':'').'>Verzend naar OnSite</button></form>';
        echo '<h3 id="onsite-sent">Verzonden berichten</h3>';
        if($mailbox['sent']===[])echo '<p>Geen uitgaande berichten.</p>';
        foreach($mailbox['sent'] as $sent){
            echo '<details><summary>'.$h($sent['sent_at']).' UTC · '.$h(mb_strimwidth($sent['body'],0,72,'…','UTF-8')).'</summary><p>'.nl2br($h($sent['body']),false).'</p>';
            if($sent['reply_event_id']!==null)echo '<p>Antwoord op melding '.$h($sent['reply_event_id']).'</p>';
            foreach($sent['documents'] as $doc)echo '<p>Bijlage: '.$h($doc['title']).'</p>';
            echo '<table><thead><tr><th>Medewerker</th><th>Status</th><th>Ontvangen (UTC)</th><th>Gelezen (UTC)</th></tr></thead><tbody>';
            foreach($sent['recipients'] as $person){
                $status=$person['read_at']!==null?'Gelezen':($person['received_at']!==null?'Ontvangen':'Verzonden');
                echo '<tr><td>'.$h($person['display_name']).'</td><td>'.$h($status).'</td><td>'.$h($person['received_at']??'—').'</td><td>'.$h($person['read_at']??'—').'</td></tr>';
            }
            echo '</tbody></table></details>';
        }
    }
    echo '</aside><section id="onsite-inbox" aria-label="Ontvangen meldingen"><h2>Inbox</h2>';
    $languageReadiness=OnSiteEmployeeLanguageClient::readiness();
    $languageNotice=match($languageReadiness){
        'configured'=>'Taalservice lokaal geconfigureerd; werking blijkt pas bij een verwerkingsproef.',
        'privacy_not_verified'=>'Spraak naar tekst en vertaling wachten op privacyvrijgave.',
        'transport_not_configured'=>'Taalservice vrijgegeven; serververbinding nog niet volledig geconfigureerd.',
        default=>'Spraak naar tekst en vertaling zijn nog niet vrijgegeven in Office-test.'
    };
    echo '<p class="project-muted" role="status">'.$h($languageNotice).'</p>';
    if($rows===[])echo '<p>Geen meldingen ontvangen.</p>';
    foreach($rows as $row){
        echo '<article class="project-panel" id="melding-'.$h($row['event_id']).'"><h2>'.$h(implode(' · ',array_map(static fn($category)=>$kinds[$category]??$category,$row['categories']))).' · '.$h($row['display_name']).'</h2>';
        echo '<p class="project-muted">'.$h($row['received_at']).' UTC · '.$h($row['source_language']??'Taal onbekend').' · '.$h($row['package_code']??'Algemeen project');
        if($row['release_revision']!==null)echo ' · revisie '.$h($row['release_revision']);
        echo '</p><p><strong>Originele tekst</strong></p><p>'.(trim($row['original_text'])===''?'Geen tekst meegestuurd.':nl2br($h($row['original_text']),false)).'</p>';
        $automatic=array_column($row['automatic_language']??[],null,'kind');
        foreach($automatic as $projection){
            $caption=$projection['kind']==='report_voice'?'Automatisch verwerkt spraakbericht':'Automatisch vertaalde tekst';
            echo '<p><strong>'.$h($caption).' (AI-voorstel)</strong></p>';
            if(is_string($projection['detected_languages'])){
                $tags=json_decode($projection['detected_languages'],true);
                if(is_array($tags)&&$tags!==[])echo '<p>Herkende taal: '.$h(implode(', ',$tags)).'</p>';
            }
            if(is_string($projection['transcript'])&&$projection['transcript']!=='')
                echo '<p>Transcript: '.nl2br($h($projection['transcript']),false).'</p>';
            if($projection['status']==='translated'&&is_string($projection['translated_text']))
                echo '<p>'.nl2br($h($projection['translated_text']),false).'</p><p class="project-muted">AI-vertaling: controleer het origineel bij technische maten en veiligheidsinstructies.</p>';
            else echo '<p role="status">'.($projection['status']==='pending'?'Vertaling wordt voorbereid.':'Vertaling onzeker of niet beschikbaar.').' Het origineel blijft beschikbaar.</p>';
        }
        if(!isset($automatic['report_text'])&&OnSiteEmployeeLanguageClient::enabled()&&trim($row['original_text'])!==''){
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
            echo '<figure class="project-onsite-photo"><a href="'.$h($link).'" target="_blank" rel="noopener"><img src="'.$h($link).'" loading="lazy" decoding="async" alt="Projectfoto '.$h($photo['position']).'"></a><figcaption><a href="'.$h($link).'&amp;download=1">Download foto '.$h($photo['position']).'</a></figcaption></figure>';
        }
        foreach($row['documents'] as $document){
            $link=$url.'&event='.rawurlencode($row['event_id']).'&document='.(int)$document['document_id'];
            echo '<p><a href="'.$h($link).'">Document: '.$h($document['original_filename']).' downloaden</a></p>';
        }
        foreach($row['voice'] as $voice){
            $link=$url.'&event='.rawurlencode($row['event_id']).'&voice='.(int)$voice['document_id'];
            echo '<figure class="project-onsite-audio"><figcaption>Originele spraakopname</figcaption><audio controls preload="none" aria-label="Originele spraakopname" src="'.$h($link).'">Gebruik de downloadlink om de opname af te spelen.</audio><p><a href="'.$h($link).'&amp;download=1">Spraakopname downloaden (WAV)</a></p></figure>';
            if($transcriptionEvent===$row['event_id']&&$transcriptionDocument===(int)$voice['document_id']){
                if($transcriptionError)echo '<p role="status">Spraakservice tijdelijk niet beschikbaar. De originele opname blijft behouden.</p>';
                else{
                    $detected=$transcription['detected_languages']??[];
                    echo '<p><strong>Herkende taal (AI-voorstel)</strong> '.$h(count($detected)===1?$detected[0]:'Onzeker of meerdere talen').'</p>';
                    echo '<p><strong>Transcript (AI-voorstel)</strong></p><p>'.nl2br($h($transcription['source_text']??'Geen bruikbare transcriptie.'),false).'</p>';
                    if(($transcription['status']??null)==='translated')echo '<p><strong>Nederlandse vertaling (AI-voorstel)</strong></p><p>'.nl2br($h($transcription['translated_text']),false).'</p>';
                    else echo '<p>Vertaling onzeker of niet beschikbaar.</p>';
                    echo '<p>Controleer het origineel, maten en technische termen. Dit voorstel wordt niet automatisch opgeslagen of verzonden.</p>';
                }
            }
            if(!isset($automatic['report_voice'])&&$languageReadiness==='configured')echo '<form method="post" action="'.$h($url).'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="action" value="transcribe_voice"><input type="hidden" name="event" value="'.$h($row['event_id']).'"><input type="hidden" name="voice_id" value="'.(int)$voice['document_id'].'"><label><input type="checkbox" name="processing_consent" value="1" required> Verwerk deze opname via de vrijgegeven AI-taalservice</label><button type="submit">Herken taal, maak tekst en vertaal naar Nederlands</button></form>';
        }
        if($row['reviewed_at']!==null)echo '<p><strong>Beoordeeld '.$h($row['reviewed_at']).' UTC</strong></p><p>'.nl2br($h($row['review_note']),false).'</p>';
        else echo '<form method="post" action="'.$h($url).'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="action" value="review"><input type="hidden" name="event" value="'.$h($row['event_id']).'"><label>Interne beoordeling / vervolgactie <textarea name="note" rows="3" maxlength="2000" required></textarea></label><button type="submit">Beoordeling vastleggen</button></form>';
        echo '</article>';
    }
    echo '</section></div></section></main></body></html>';
}catch(InvalidArgumentException $e){$fail(422,'Ongeldige gegevens.');}
catch(DomainException $e){$fail(403,'Geen toegang of melding reeds beoordeeld.');}
catch(Throwable $e){error_log('Office OnSite reports failure: '.$e::class);$fail(503,'OnSite-meldingen tijdelijk niet beschikbaar.');}
