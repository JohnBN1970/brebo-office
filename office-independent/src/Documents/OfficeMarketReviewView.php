<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

final class OfficeMarketReviewView
{
    private static function e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private static function hidden(string $name,mixed $value):string{return '<input type="hidden" name="'.self::e($name).'" value="'.self::e($value).'">';}
    public static function article(OfficeMarketReview $review,OfficeMarketMonitor $monitor,string $actor,array $row,?string $csrf,string $url):string{
        if(!$review->ready())return '<p>Beoordelingsschema nog niet geverifieerd.</p>';
        $history=$review->history($actor,(int)$row['id']);$latest=$history[0]??null;
        $h='';
        if($latest&&$latest['status']==='approved'&&hash_equals($latest['source_sha256'],$row['content_sha256'])){
            $h.='<p><strong>'.self::e(OfficeMarketReview::CLASSES[$latest['classification']]).'</strong> · onafhankelijk beoordeelde notitie '.self::e($latest['id']).'</p><p>'.self::e($latest['summary']).'</p><p><strong>Praktische consequentie:</strong> '.self::e($latest['consequence']).'</p><p><strong>Vervolgactie:</strong> '.self::e($latest['action_text']).'</p>';
            if($latest['official_url']!==null)$h.='<p><a rel="noopener noreferrer" href="'.self::e($latest['official_url']).'">Officiële referentie</a> (inwerkingtreding apart toetsen)</p>';
        }else{
            $h.='<p>Broninhoud niet onafhankelijk beoordeeld'.($latest?' · laatste notitie: '.self::e($latest['status']):'').'. Geen vastgestelde juridische, financiële of technische gevolgen.</p>';
        }
        if($history){
            $h.='<details><summary>Beoordelingshistorie</summary>';
            foreach($history as $a){
                $h.='<p><strong>Notitie '.self::e($a['id']).' · '.self::e($a['status']).'</strong> · auteur '.self::e($a['author_id']).' · '.self::e($a['created_at']).' UTC</p><p>'.self::e(OfficeMarketReview::CLASSES[$a['classification']]).' · '.self::e($a['summary']).' · '.self::e($a['consequence']).' · '.self::e($a['action_text']).'</p>';
                if($a['reviewer_id']!==null)$h.='<p>Beoordelaar '.self::e($a['reviewer_id']).' · '.self::e($a['reviewed_at']).' UTC · '.self::e($a['review_reason']).'</p>';
            }
            $h.='</details>';
        }
        if($csrf!==null&&$monitor->allows($actor,'assessment_review')&&$latest&&$latest['status']==='pending'&&(string)$latest['author_id']!==$actor&&!(($row['import_status']??null)==='manual'&&($row['import_actor']??null)===$actor)){
            $h.='<form method="post" action="'.self::e($url).'">'.self::hidden('csrf',$csrf).self::hidden('action','assessment_review').self::hidden('id',$latest['id']).self::hidden('hash',$latest['content_sha256']).'<label>Beoordelingsmotivering <input name="reason" required maxlength="1000"></label><button name="decision" value="approved">Notitie goedkeuren</button> <button name="decision" value="rejected">Afwijzen</button></form>';
        }
        if($csrf!==null&&$monitor->allows($actor,'assessment_create')){
            $h.='<details><summary>Bronnotitie opstellen of reviseren</summary><form method="post" action="'.self::e($url).'">'.self::hidden('csrf',$csrf).self::hidden('action','assessment_create').self::hidden('id',$row['id']).self::hidden('hash',$row['content_sha256']).'<label>Classificatie <select name="classification">';
            foreach(OfficeMarketReview::CLASSES as $code=>$label)$h.='<option value="'.self::e($code).'">'.self::e($label).'</option>';
            $h.='</select></label><label>Officiële referentie (verplicht bij definitieve regel) <input name="official_url" type="url" maxlength="1000"></label><label>Wat is gebeurd? <input name="summary" required maxlength="2000"></label><label>Praktische consequentie / toepasselijkheid <input name="consequence" required maxlength="2000"></label><label>Aanbevolen actie <input name="action_text" required maxlength="1000"></label><button>Als te beoordelen notitie opslaan</button></form></details>';
        }
        return $h;
    }
    public static function weeklyResearch(OfficeMarketReview $review,string $actor,\DateTimeImmutable $week,string $url):string{
        require_once __DIR__.'/OfficeMarketWeeklyResearch.php';
        $h='<section class="office-dash-panel" id="sectorupdate"><h2>Wekelijkse sectorupdate</h2>';
        if(!$review->ready())return $h.'<p>Weekschema nog niet geverifieerd.</p></section>';
        $snapshot=$review->latestScheduled($actor,$week);
        if($snapshot===null)return $h.'<p>Nog geen automatische weekronde vastgelegd.</p></section>';
        $data=$snapshot['data'];$status=$data['analysis_status']??'source_screening_only';
        $h.='<p>Week '.self::e($data['week_end']).' · bijgewerkt '.self::e($snapshot['metadata']['created_at']).' UTC · <a href="'.self::e($url.'&snapshot='.$snapshot['metadata']['id'].'&format=pdf').'">Concept-PDF</a></p>';
        $label=match($status){
            'sources_found'=>'AI-concept met openbare broncitaten. Publicatiedata, juistheid en toepasselijkheid nog onafhankelijk te controleren; geen volledige marktdekking gegarandeerd.',
            'no_sources'=>'Geen bruikbare gedateerde broncitaten gevonden. Dat bewijst niet dat er geen ontwikkelingen waren.',
            'research_failed'=>'Automatische inhoudsanalyse mislukt of niet bevestigd. Het bronregister blijft beschikbaar.',
            'not_enabled'=>'Automatische inhoudsanalyse is nog niet geactiveerd.',
            default=>'Alleen bronselectie; inhoudsanalyse nog niet uitgevoerd.',
        };
        $h.='<p role="status">'.self::e($label).'</p>';
        // Show evidence captured with the selected edition, not today's mutable source register.
        $coverage=['ok'=>0,'partial'=>0,'failed'=>0,'not_configured'=>0,'not_imported'=>0];
        foreach($data['sources'] as $source){
            $state=$source['feed']===null?'not_configured':($source['scheduled']['status']??'not_imported');
            $coverage[isset($coverage[$state])?$state:'not_imported']++;
        }
        $h.='<details><summary>Dekking van deze editie: '.$coverage['ok'].' volledig opgehaald, '.$coverage['partial'].' gedeeltelijk, '.$coverage['failed'].' bronuitval, '.($coverage['not_imported']+$coverage['not_configured']).' niet opgehaald/geconfigureerd</summary>';
        foreach($data['sources'] as $source){
            $state=$source['feed']===null?'niet geconfigureerd':match($source['scheduled']['status']??null){
                'ok'=>'opgehaald','partial'=>'onvolledig','failed'=>'Bronuitval',default=>'geen geplande import aangetoond',
            };
            $h.='<p>'.self::e($source['publisher'].' · '.$source['label'].' · '.$state).'</p>';
        }
        $h.='</details>';
        if($status==='sources_found'&&is_array($data['research']??null)){
            foreach($data['research']['items'] as $item){
                $h.='<article class="office-dash-card"><h3>'.self::e($item['summary']).'</h3><p>'.self::e($item['category'].' · '.$item['classification'].' · '.$item['publication_date']).' (datum volgens bronanalyse)</p>';
                foreach(OfficeMarketWeeklyResearch::FIELDS as $key=>$title)if($key!=='summary')
                    $h.='<p><strong>'.self::e($title).':</strong> '.self::e($item[$key]).'</p>';
                $h.='<p><strong>Bronnen:</strong> ';
                foreach($item['sources'] as $source)$h.='<a rel="noopener noreferrer" href="'.self::e($source['url']).'">'.self::e($source['title']).'</a> ';
                $h.='</p></article>';
            }
        }
        return $h.'</section>';
    }
    public static function reports(OfficeMarketReview $review,OfficeMarketMonitor $monitor,string $actor,\DateTimeImmutable $week,?string $csrf,string $url,bool $transfer=false):string{
        $h='<section class="office-dash-panel" id="weekrapport"><h2>Wekelijkse managementrapportage</h2>';
        if(!$review->ready())return $h.'<p>Rapportsnapshot-schema nog niet geverifieerd.</p></section>';
        $h.='<p>Leg de bronstatus en actuele beoordelingen onveranderlijk vast. De PDF gebruikt het bestaande Rapportagestudio-rapportcontract; dit is een concept, geen formeel uitgegeven rapport.</p>';
        if($csrf!==null&&$monitor->allows($actor,'report_create'))$h.='<form method="post" action="'.self::e($url).'">'.self::hidden('csrf',$csrf).self::hidden('action','report_capture').'<button>Weekconcept vastleggen</button></form>';
        $list=$review->snapshots($actor,$week);if(!$list)$h.='<p>Nog geen vastgelegd weekconcept.</p>';
        foreach($list as $row){
            $h.='<p>'.((string)$row['author_id']==='0'?'Automatische weekvastlegging':'Handmatige vastlegging').' '.self::e($row['id']).' · '.self::e($row['created_at']).' UTC · SHA-256 '.self::e($row['content_sha256']).' <a href="'.self::e($url.'&snapshot='.$row['id'].'&format=pdf').'">Concept-PDF downloaden</a></p>';
            if($transfer&&$csrf!==null)$h.='<details><summary>Openen in Rapportagestudio</summary><p>Kies bewust een bestaand intern projectarchief. De algemene marktrapportage wordt toegankelijk volgens de projectrechten. Er wordt geen project aangemaakt.</p><form method="post" action="'.self::e($url).'#report-transfer">'.self::hidden('csrf',$csrf).self::hidden('action','report_transfer_preview').self::hidden('snapshot_id',$row['id']).self::hidden('source_hash',$row['content_sha256']).'<label>Project-ID van intern archief <input name="project_id" type="number" min="1" required></label><button>Overdracht controleren</button></form></details>';
        }
        return $h.'</section>';
    }
    public static function transferPreview(array $data,string $csrf,string $url):string{
        return '<section class="office-dash-panel" id="report-transfer"><h2>Overdracht naar Rapportagestudio</h2><p>Week '.self::e($data['week']).' · bronvastlegging '.self::e($data['snapshot_id']).'</p><p><strong>Archief:</strong> '.self::e($data['project_code'].' · '.$data['project_title']).' (#'.self::e($data['project_id']).'), '.self::e($data['audience_count']).' actieve projectleden met lees- of beheerrechten.</p><p>Controleer het volledige <a href="'.self::e($url.'&snapshot='.$data['snapshot_id'].'&format=pdf').'">bronconcept inclusief notities</a>. Dit is algemene managementinformatie. De native rapportage krijgt een eigen revisiehistorie en vereist daarna onafhankelijke beoordeling en formele uitgifte. Er wordt niets automatisch verzonden.</p><form method="post" action="'.self::e($url).'">'.self::hidden('csrf',$csrf).self::hidden('action','report_transfer_save').self::hidden('snapshot_id',$data['snapshot_id']).self::hidden('project_id',$data['project_id']).self::hidden('source_hash',$data['source_sha256']).self::hidden('preview_hash',$data['preview_hash']).'<label><input type="checkbox" name="confirm" value="yes" required> Ik heb de inhoud gecontroleerd en geef akkoord om deze algemene managementinformatie met de bevoegde leden van dit interne projectarchief te delen.</label><button>Concept opslaan en openen</button></form></section>';
    }
}
