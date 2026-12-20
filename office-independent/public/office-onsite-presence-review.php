<?php
declare(strict_types=1);
// Office-test OnSite review. Approval writes require a separate explicit feature flag.
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
$nonce=base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-".$nonce."'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$method=$_SERVER['REQUEST_METHOD']??'';
if (!in_array($method,['GET','POST'],true)) {http_response_code(405);header('Allow: GET, POST');exit;}
$approvalsEnabled=getenv('OFFICE_TEST_ONSITE_HOURS_APPROVAL_ENABLED')==='enabled';
if ($method==='POST' && !$approvalsEnabled) {http_response_code(403);exit('Uren goedkeuren is niet geactiveerd.');}
if ($approvalsEnabled) {
 if (session_status()!==PHP_SESSION_ACTIVE) session_start(['cookie_secure'=>true,'cookie_httponly'=>true,'cookie_samesite'=>'Strict','use_strict_mode'=>true]);
 if (empty($_SESSION['office_onsite_review_csrf'])) $_SESSION['office_onsite_review_csrf']=bin2hex(random_bytes(32));
}
if (getenv('OFFICE_BASE_PATH')!=='/office-test'
 || getenv('OFFICE_NATIVE_PROJECTS_ENABLED')!=='enabled'
 || getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')!=='enabled'
 || getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')!=='enabled'
 || getenv('OFFICE_TEST_PRESENCE_REVIEW_ENABLED')!=='enabled') {
 http_response_code(503);exit('Aanwezigheidscontrole niet beschikbaar.');
}
$host=$_SERVER['HTTP_HOST']??'';
if (!is_string($host) || $host==='' || $host!==getenv('OFFICE_PUBLIC_HOST')
 || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') {
 http_response_code(403);exit;
}
$id=filter_var(($method==='POST'?($_POST['id']??null):($_GET['id']??null)),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!is_int($id)) {http_response_code(400);exit('Ongeldig projectnummer.');}
try {
 foreach (['WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php',
   'WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file)
   require_once dirname(__DIR__).'/src/Intake/'.$file;
 foreach (['OnSiteOfficeZoneProjectAccess.php','OnSitePresenceIntervalProjector.php',
   'OnSitePresenceReviewRepository.php','OnSitePresenceReviewView.php','OfficeInzetStandardTime.php','OfficeOnSiteReviewPresentation.php'] as $file)
   require_once dirname(__DIR__).'/src/Inzet/'.$file;
 $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',
   getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',
   [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
 $provider=new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
   new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time());
 $operator=$provider->currentOperator();
 if ($operator===null) {header('Location: /office-test/inloggen',true,302);exit;}
 if (!(new \Brebo\Office\Inzet\OnSiteOfficeZoneProjectAccess($db))->canManage($operator->operatorId,$id)) {
   http_response_code(404);exit('Project niet beschikbaar.');
 }
 if ($method==='POST') {
   $token=$_POST['csrf']??null;
   if (!is_string($token) || !hash_equals((string)$_SESSION['office_onsite_review_csrf'],$token)) {
     http_response_code(403);exit('Ongeldige beveiligingscode.');
   }
   $origin=$_SERVER['HTTP_ORIGIN']??'';
   if ($origin!=='' && $origin!=='https://'.$host) {http_response_code(403);exit('Ongeldige herkomst.');}
   require_once dirname(__DIR__).'/src/Inzet/OfficeOnSiteApprovalService.php';
   if (($_POST['review_action']??'')==='bulk_approve') {
     $pairs=$_POST['pairs']??null;
     if (!is_array($pairs) || count($pairs)<1 || count($pairs)>25) {
       http_response_code(400);exit('Selecteer maximaal 25 registraties.');
     }
     $selected=[];
     foreach ($pairs as $pair) {
       if (!is_string($pair) || !preg_match('/^([a-f0-9]{64})$/D',$pair)) {
         http_response_code(400);exit('Ongeldige selectie.');
       }
       $selected[$pair]=true;
     }
     // Re-read server-side verified evidence. Never trust submitted event IDs.
     $bulkWeek=$_POST['week']??'';
     if (!is_string($bulkWeek) || !preg_match('/^(20[0-9]{2})-W(0[1-9]|[1-4][0-9]|5[0-3])$/D',$bulkWeek,$parts)) {
       http_response_code(400);exit('Ongeldige week.');
     }
     $end=(new DateTimeImmutable('now',new DateTimeZone('Europe/Brussels')))
       ->setISODate((int)$parts[1],(int)$parts[2])->setTime(0,0)->modify('+7 days');
     $evidence=(new \Brebo\Office\Inzet\OnSitePresenceReviewRepository($db))
       ->forManagerWeek($operator->operatorId,(string)$id,$end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
     $eligible=[];
     foreach ($evidence['intervals'] as $interval) {
       $arrival=(new DateTimeImmutable((string)$interval['entered_at'],new DateTimeZone('UTC')))
         ->setTimezone(new DateTimeZone('Europe/Brussels'));
       if ($arrival<$end->modify('-7 days') || $arrival>=$end) continue;
       $key=hash('sha256',(string)$interval['arrival_event_id'].'|'.(string)$interval['departure_event_id']);
       if (isset($selected[$key])) $eligible[$key]=$interval;
     }
     if (count($eligible)!==count($selected)) {http_response_code(409);exit('Selectie is verouderd. Ververs het overzicht.');}
     foreach ($eligible as $interval) {
       if ((int)$interval['elapsed_seconds']<1 || (int)$interval['elapsed_seconds']>86400) {
         http_response_code(409);exit('Selectie bevat een ongeldige duur. Ververs het overzicht.');
       }
     }
     $existing=$db->prepare('SELECT 1 FROM office_onsite_hours_decisions WHERE in_event_id=? AND out_event_id=? LIMIT 1');
     foreach ($eligible as $interval) {
       $existing->execute([$interval['arrival_event_id'],$interval['departure_event_id']]);
       if ($existing->fetchColumn()!==false) {http_response_code(409);exit('Een registratie is al beoordeeld. Ververs het overzicht.');}
     }
     $done=0;
     foreach ($eligible as $interval) {
       try {
         (new \Brebo\Office\Inzet\OfficeOnSiteApprovalService($db))->approve(
           $id,(string)$interval['arrival_event_id'],(string)$interval['departure_event_id'],$operator->operatorId,null,null,true);
         $done++;
       } catch (Throwable $error) {
         http_response_code(409);
         exit('Bulkactie onderbroken: '.$done.' registraties verwerkt; overige niet uitgevoerd. Ververs het overzicht.');
       }
     }
     header('Location: ?id='.$id.'&week='.rawurlencode($bulkWeek).'&bulk_approved='.$done,true,303);
     exit;
   }
   $in=$_POST['in_event_id']??null;$out=$_POST['out_event_id']??null;
   if (!is_string($in) || !is_string($out)) {http_response_code(400);exit('Ongeldige registratie.');}
   $minutesRaw=$_POST['approved_minutes']??'';
   $correctedSeconds=null;
   if ($minutesRaw!=='' && $minutesRaw!==null) {
     if (!is_string($minutesRaw) || !preg_match('/^[1-9][0-9]{0,3}$/D',$minutesRaw)
         || (int)$minutesRaw>1440) {http_response_code(400);exit('Ongeldige goedgekeurde minuten.');}
     $correctedSeconds=(int)$minutesRaw*60;
   }
   $pauseRaw=$_POST['pause_minutes']??'';
   $pauseMinutes=null;
   if($pauseRaw!==''&&$pauseRaw!==null) {
     if(!is_string($pauseRaw)||!preg_match('/^(0|[1-9][0-9]{0,3})$/D',$pauseRaw)||(int)$pauseRaw>1440||$correctedSeconds!==null) {
       http_response_code(400);exit('Gebruik óf pauzeaftrek óf netto goedgekeurde minuten.');
     }
     $pauseMinutes=(int)$pauseRaw;
   }
   $action=$_POST['review_action']??'approve';
   $returnWeek=$_POST['week']??'';
   $returnQuery=is_string($returnWeek)&&preg_match('/^20[0-9]{2}-W(0[1-9]|[1-4][0-9]|5[0-3])$/D',$returnWeek)?'&week='.rawurlencode($returnWeek):'';
   $service=new \Brebo\Office\Inzet\OfficeOnSiteApprovalService($db);
   if ($action==='reject') {
     $reason=$_POST['rejection_reason']??null;
     if (!is_string($reason) || trim($reason)==='' || mb_strlen(trim($reason),'UTF-8')>1000) {
       http_response_code(400);exit('Afkeuren vereist een opmerking van maximaal 1000 tekens.');
     }
     try {$service->reject($id,$in,$out,$operator->operatorId,$reason);}
     catch (DomainException $error) {http_response_code(409);exit('Afkeuren niet mogelijk: controleer de registratie, bevoegdheid en beoordelingsstatus.');}
     header('Location: ?id='.$id.$returnQuery.'&rejected=1',true,303);
   } elseif ($action==='approve') {
     try {$service->approve($id,$in,$out,$operator->operatorId,$correctedSeconds,$pauseMinutes,true);}
     catch (DomainException $error) {http_response_code(409);exit('Registratie vereist controle. De normdag kan al gevuld zijn; controleer de werkelijke kloktijd en voer zo nodig expliciet afwijkende minuten in.');}
     header('Location: ?id='.$id.$returnQuery.'&approved=1',true,303);
   } else {http_response_code(400);exit('Ongeldige beoordelingsactie.');}
   exit;
 }
 // Select the entire historical evidence stream up to the week's end.
 $weekRaw=$_GET['week']??date('o-\WW');
 if (!is_string($weekRaw) || !preg_match('/^(20[0-9]{2})-W(0[1-9]|[1-4][0-9]|5[0-3])$/D',$weekRaw,$weekMatch)) {
   $weekRaw=date('o-\WW');
   preg_match('/^(20[0-9]{2})-W(0[1-9]|[1-4][0-9]|5[0-3])$/D',$weekRaw,$weekMatch);
 }
 $weekStart=(new DateTimeImmutable('now',new DateTimeZone('Europe/Brussels')))
   ->setISODate((int)$weekMatch[1],(int)$weekMatch[2])->setTime(0,0);
 $weekEnd=$weekStart->modify('+7 days');
 $review=(new \Brebo\Office\Inzet\OnSitePresenceReviewRepository($db))
   ->forManagerWeek($operator->operatorId,(string)$id,$weekEnd->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
 // Show persisted review state: previously handled intervals must not be offered again.
 $reviewedPairs=[];
 $reasonsEnabled=getenv('OFFICE_TEST_ONSITE_REJECTION_SCHEMA_VERIFIED')==='enabled';
 $decisions=$db->prepare($reasonsEnabled
   ? 'SELECT d.in_event_id,d.out_event_id,d.status,d.reviewed_seconds,r.reason FROM office_onsite_hours_decisions d LEFT JOIN office_onsite_rejection_reasons r ON r.decision_reference=d.decision_reference WHERE d.project_id=?'
   : 'SELECT in_event_id,out_event_id,status,reviewed_seconds FROM office_onsite_hours_decisions WHERE project_id=?');
 $decisions->execute([$id]);
 foreach ($decisions->fetchAll(PDO::FETCH_ASSOC) as $decisionRow) {
   $reviewedPairs[(string)$decisionRow['in_event_id'].'|'.(string)$decisionRow['out_event_id']]=$decisionRow;
 }
 $review['intervals']=array_map(static function(array $interval) use ($reviewedPairs):array {
   $key=(string)($interval['arrival_event_id']??'').'|'.(string)($interval['departure_event_id']??'');
   if (isset($reviewedPairs[$key])) {
     $interval['review_status']=(string)$reviewedPairs[$key]['status'];
     $interval['reviewed_seconds']=(int)$reviewedPairs[$key]['reviewed_seconds'];
     if (isset($reviewedPairs[$key]['reason'])) $interval['review_reason']=(string)$reviewedPairs[$key]['reason'];
   }
   return $interval;
 },$review['intervals']??[]);
 // Review closed pairs in their departure week. A cross-week interval was
 // not complete in its arrival week and must not disappear from both weeks.
 $review['intervals']=array_values(array_filter($review['intervals'],static function(array $interval) use ($weekStart,$weekEnd):bool {
   $finish=$interval['left_at']??null;
   if (!is_string($finish)) return false;
   $local=\Brebo\Office\Inzet\OfficeOnSiteReviewPresentation::local($finish);
   return $local>=$weekStart && $local<$weekEnd;
 }));
 $weekly=[];
 $ambiguous=[];
 foreach($review['exceptions']??[] as $exception)if(isset($exception['open_event_id']))$ambiguous[(string)$exception['open_event_id']]=true;
 foreach ($review['intervals'] as $interval) {
   $start=$interval['entered_at']??null;
   if (!is_string($start)) continue;
   try {$local=(new DateTimeImmutable($start,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Brussels'));}
   catch (Throwable $ignored) {continue;}
   if ($local<$weekStart || $local>=$weekEnd) continue;
   $person=(string)($interval['person_id']??'');
   if ($person==='') continue;
   if (!isset($weekly[$person])) $weekly[$person]=['registered'=>0,'standard_pause'=>0,'actual_net'=>0,'actual_approved'=>0,'approved'=>0,'rejected'=>0,'not_approved'=>0,'pending'=>0,'variance'=>0,'net_incomplete'=>false,'approved_incomplete'=>false];
   $duration=max(0,(int)($interval['elapsed_seconds']??0));
   $weekly[$person]['registered']+=$duration;
   $measurement=null;
   if($duration>0&&$duration<=86400&&!isset($ambiguous[(string)$interval['arrival_event_id']])) {
     $finish=(new DateTimeImmutable((string)$interval['left_at'],new DateTimeZone('UTC')))->getTimestamp();
     $measurement=\Brebo\Office\Inzet\OfficeInzetStandardTime::measure($local->getTimestamp(),$finish);
     $weekly[$person]['standard_pause']+=$measurement['pause_seconds'];
     $weekly[$person]['actual_net']+=$measurement['net_seconds'];
   } else $weekly[$person]['net_incomplete']=true;
   $status=$interval['review_status']??'pending';
   if ($status==='approved') {
     $approved=max(0,min($duration,(int)($interval['reviewed_seconds']??0)));
     $weekly[$person]['approved']+=$approved;
     if($measurement!==null) {
       $weekly[$person]['actual_approved']+=$measurement['net_seconds'];
       $weekly[$person]['variance']+=$measurement['net_seconds']-$approved;
     } else $weekly[$person]['approved_incomplete']=true;
     // Gross minus approved includes standard breaks and norm differences.
     // It is not a measure of actual productivity or an observed break duration.
     $weekly[$person]['not_approved']+=$duration-$approved;
   } elseif ($status==='rejected') {
     $weekly[$person]['rejected']+=$duration;
     $weekly[$person]['not_approved']+=$duration;
   } else $weekly[$person]['pending']+=$duration;
 }
 ksort($weekly,SORT_NATURAL);
} catch (Throwable $error) {
 http_response_code(503);exit('Aanwezigheidscontrole tijdelijk niet beschikbaar.');
}
$escape=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$localTime=static function(mixed $value):string {
 if (!is_string($value)||$value==='') return '';
 try {return (new DateTimeImmutable($value,new DateTimeZone('UTC')))
   ->setTimezone(new DateTimeZone('Europe/Brussels'))->format('d-m-Y H:i');}
 catch (Throwable $ignored) {return '';}
};
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
 .'<title>Aanwezigheidscontrole · BREBO Office</title></head><body class="office-onsite-review-page"><main>'
 .'<p><a href="/office-test/projecten/detail?id='.$id.'&amp;tab=arbeid-inzet">← Arbeid &amp; Inzet · project '.$escape($id).'</a></p>'
 .'<h1>Inzet · project '.$escape($id).'</h1>'
 .'<h2>Weekoverzicht</h2><form method="get"><input type="hidden" name="id" value="'.$escape($id).'">'
 .'<label>Week <input type="week" name="week" value="'.$escape($weekRaw).'"></label> <button type="submit">Toon week</button></form>'
 .'<p>Week vanaf '.$escape($weekStart->format('d-m-Y')).' · afgeronde registraties in deze week. Sessies die in een vorige week begonnen staan ter afzonderlijke beoordeling in de vertrekweek; ze worden niet bij de normale weektotalen opgeteld.</p>'
 .'<div class="office-review-scroll" role="region" aria-label="Weekoverzicht uren" tabindex="0"><table><thead><tr><th>Medewerker</th><th>Bruto kloktijd</th><th>Standaardpauze</th><th>Netto kloktijd</th><th>Goedgekeurde normuren</th><th>Nacalculatie (beoordeeld)</th><th>Verschil netto/norm</th><th>Afgekeurd</th><th>Niet goedgekeurd</th><th>Te beoordelen</th></tr></thead><tbody>'
 .implode('',array_map(static function(string $person,array $values) use ($escape):string {
   $format=static fn(int $seconds):string=>sprintf('%d:%02d',intdiv($seconds,3600),intdiv($seconds%3600,60));
   return '<tr><td>'.$escape($person).'</td><td>'.$format($values['registered']).'</td><td>'.($values['net_incomplete']?'Controle nodig':$format($values['standard_pause'])).'</td><td>'.($values['net_incomplete']?'Controle nodig':$format($values['actual_net'])).'</td><td><span class=\"badge\" data-status=\"approved\">'.$format($values['approved']).'</span></td><td>'.($values['approved_incomplete']?'Controle nodig':$format($values['actual_approved'])).'</td><td>'.($values['approved_incomplete']?'Controle nodig':(($values['variance']<0?'-':($values['variance']>0?'+':'')).$format(abs($values['variance'])))).'</td><td><span class=\"badge\" data-status=\"rejected\">'.$format($values['rejected']).'</span></td><td><span class=\"badge\" data-status=\"rejected\">'.$format($values['not_approved']).'</span></td><td><span class=\"badge\" data-status=\"pending\">'.$format($values['pending']).'</span></td></tr>';
 },array_keys($weekly),array_values($weekly)))
 .'</tbody></table></div>'
 .\Brebo\Office\Inzet\OnSitePresenceReviewView::render($review)
 .($approvalsEnabled ? '<h2>Bulkgoedkeuring</h2><p>Selecteer maximaal 25 nog niet beoordeelde registraties. Normale goedkeuring vult maximaal 8 uur per medewerker per dag, ook over meerdere projecten. Kortere netto registraties tellen naar rato; afwijkingen worden afzonderlijk beoordeeld. Bulkacties worden per registratie geboekt; bij een fout stopt de verwerking en wordt het aantal voltooide boekingen gemeld.</p>'
 .'<form method="post"><input type="hidden" name="id" value="'.$escape($id).'"><input type="hidden" name="week" value="'.$escape($weekRaw).'"><input type="hidden" name="csrf" value="'.$escape($_SESSION['office_onsite_review_csrf']).'">'
 .implode('',array_map(static function(array $interval) use ($escape,$localTime,$weekStart):string {
   if (isset($interval['review_status']) || ($interval['elapsed_seconds']??0)<1 || ($interval['elapsed_seconds']??0)>86400
       || \Brebo\Office\Inzet\OfficeOnSiteReviewPresentation::local((string)$interval['entered_at'])<$weekStart) return '';
   $key=hash('sha256',(string)$interval['arrival_event_id'].'|'.(string)$interval['departure_event_id']);
   return '<label class="office-review-check"><input type="checkbox" name="pairs[]" value="'.$escape($key).'"> Medewerker '.$escape($interval['person_id']).' · '.$escape($localTime($interval['entered_at']??'')).' – '.$escape($localTime($interval['left_at']??'')).' · '.round($interval['elapsed_seconds']/3600,2).' uur</label>';
 },$review['intervals']??[]))
 .'<button type="submit" name="review_action" value="bulk_approve">Selectie goedkeuren volgens dagreferentie</button></form>'
 .(isset($_GET['bulk_approved'])?'<p role="status">Bulkgoedkeuring verwerkt: '.$escape($_GET['bulk_approved']).' registraties.</p>':'') : '')
 .(!$approvalsEnabled?'<p role="status">Uren beoordelen is niet geactiveerd; dit overzicht is alleen-lezen.</p>':'')
 .($approvalsEnabled ? '<h2>Uren goedkeuren</h2><p>Afgeronde OnSite-registraties. Standaardpauzes: 09:30–09:45, 12:00–12:30 en 14:30–14:45 (BREBO_STANDARD_V1). Goedkeuring zonder afwijking vult maximaal 8 uur per medewerker per dag. Voor nacalculatie blijven de oorspronkelijke kloktijden en netto tijd volgens de standaardpauzes behouden. Financiële boekingen blijven gebaseerd op expliciet goedgekeurde uren.</p>'
 .(isset($_GET['approved'])?'<p role="status">Uren goedgekeurd en geboekt.</p>':'')
 .(isset($_GET['rejected'])?'<p role="status">Registratie afgekeurd; geen uren geboekt.</p>':'')
 .implode('',array_map(static function(array $interval) use ($escape,$localTime,$id,$weekRaw):string {
   if (isset($interval['review_status'])) return '';
   $presentation=\Brebo\Office\Inzet\OfficeOnSiteReviewPresentation::class;
   $anchor=$presentation::anchor((string)$interval['arrival_event_id'],(string)$interval['departure_event_id']);
   if ($presentation::exception((int)($interval['elapsed_seconds']??0))) {
     if ((int)($interval['elapsed_seconds']??0)<1 || getenv('OFFICE_TEST_ONSITE_REJECTION_SCHEMA_VERIFIED')!=='enabled') return '';
     // A verified, excessive pair may be rejected but never approved/booked.
     return '<form class="office-review-decision" method="post" id="'.$escape($anchor).'-actie" action=""><input type="hidden" name="id" value="'.$escape($id).'">'
       .'<input type="hidden" name="week" value="'.$escape($weekRaw).'"><input type="hidden" name="csrf" value="'.$escape($_SESSION['office_onsite_review_csrf']).'">'
       .'<input type="hidden" name="in_event_id" value="'.$escape($interval['arrival_event_id']).'"><input type="hidden" name="out_event_id" value="'.$escape($interval['departure_event_id']).'">'
       .'<p><strong>! Afwijking: medewerker '.$escape($interval['person_id']).' · '.$escape($localTime($interval['entered_at'])).' – '.$escape($localTime($interval['left_at'])).' · '.$escape($presentation::duration((int)$interval['elapsed_seconds'])).' bruto. Goedkeuren niet toegestaan.</strong></p>'
       .'<label>Reden afkeuring <input type="text" name="rejection_reason" maxlength="1000" required></label> '
       .'<button type="submit" name="review_action" value="reject">Afkeuren (geen uren boeken)</button></form>';
   }
   $start=(new DateTimeImmutable((string)$interval['entered_at'],new DateTimeZone('UTC')))->getTimestamp();
   $end=(new DateTimeImmutable((string)$interval['left_at'],new DateTimeZone('UTC')))->getTimestamp();
   $time=\Brebo\Office\Inzet\OfficeInzetStandardTime::measure($start,$end);
   $hm=static fn(int $s)=>sprintf('%d:%02d:%02d',intdiv($s,3600),intdiv($s%3600,60),$s%60);
   $proposal=min($time['net_seconds'],\Brebo\Office\Inzet\OfficeInzetStandardTime::DAY_SECONDS);
   return '<form class="office-review-decision" method="post" id="'.$escape($anchor).'-actie" action=""><input type="hidden" name="id" value="'.$escape($id).'">'
     .'<input type="hidden" name="week" value="'.$escape($weekRaw).'"><input type="hidden" name="csrf" value="'.$escape($_SESSION['office_onsite_review_csrf']).'">'
     .'<input type="hidden" name="in_event_id" value="'.$escape($interval['arrival_event_id']).'">'
     .'<input type="hidden" name="out_event_id" value="'.$escape($interval['departure_event_id']).'">'
     .'<span>Medewerker '.$escape($interval['person_id']).' · '.$escape($localTime($interval['entered_at']??'')).' – '.$escape($localTime($interval['left_at']??'')).' · '. $escape(round($interval['elapsed_seconds']/3600,2)).' uur</span> '
     .'<p>Bruto '.$hm($time['gross_seconds']).' · Standaardpauze '.$hm($time['pause_seconds']).' · Nacalculatie netto '.$hm($time['net_seconds']).' · Normvoorstel maximaal '.$hm($proposal).' (resterende dagreferentie wordt bij opslag gecontroleerd).</p>'
     .'<label>Afwijkende goed te keuren minuten <input type="number" name="approved_minutes" min="1" max="'.(int)floor($interval['elapsed_seconds']/60).'" step="1" placeholder="Automatisch"></label> '
     .'<small>Leeg = standaard dagreferentie. Expliciete correctie wijzigt alleen goedgekeurde uren, nooit kloktijd of de standaard-nacalculatie.</small> '
     .'<button type="submit" name="review_action" value="approve">Goedkeuren en boeken</button> '
     .(getenv('OFFICE_TEST_ONSITE_REJECTION_SCHEMA_VERIFIED')==='enabled'
       ? '<label>Reden afkeuring: <input type="text" name="rejection_reason" maxlength="1000"></label> '
         .'<button type="submit" name="review_action" value="reject">Afkeuren</button>' : '')
     .'</form>';
 },$review['intervals']??[])) : '')
 .'</main><script nonce="'.$escape($nonce).'">'
 .'function updateTimers(){for(const el of document.querySelectorAll(".onsite-live-duration")){const start=Number(el.dataset.start);if(!Number.isFinite(start)||start<=0)continue;const seconds=Math.max(0,Math.floor(Date.now()/1000-start));const h=Math.floor(seconds/3600);const m=Math.floor(seconds%3600/60);const s=seconds%60;el.textContent=[h,m,s].map(n=>String(n).padStart(2,"0")).join(":");}}'
 .'updateTimers();setInterval(updateTimers,1000);setInterval(()=>{if(!document.hidden&&!document.querySelector("input[name=approved_minutes]:focus,input[name=pause_minutes]:focus,input[name=rejection_reason]:focus")&&![...document.querySelectorAll("input[name=approved_minutes],input[name=pause_minutes],input[name=rejection_reason]")].some(el=>el.value!=="")&&![...document.querySelectorAll("input[type=checkbox]")].some(el=>el.checked))location.reload();},30000);'
 .'</script></body></html>';
