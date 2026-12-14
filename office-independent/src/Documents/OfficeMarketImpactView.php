<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

final class OfficeMarketImpactView
{
    private static function e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private static function hidden(string $name,mixed $v):string{return '<input type="hidden" name="'.self::e($name).'" value="'.self::e($v).'">';}
    private static function kind(string $kind):string{return match($kind){'line'=>'Calculatieregel','recipe'=>'Recept','element'=>'Bouwdeel','measure'=>'Maatregel','dmjop_asset'=>'DMJOP-investering','project'=>'Project',default=>$kind};}
    private static function money(?int $cents):string{return $cents===null?'Niet beschikbaar':'€ '.number_format(intdiv($cents,100),0,',','.').','.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT);}
    public static function selector(int $publication,string $csrf,string $url,bool $canRequest):string{
        $h='<details><summary>Impact in een bestaand dossier</summary><p>Kies een bevoegd dossier via het dossier-ID in de URL van de bestaande werkbank. Maximaal 30 records per selectie.</p><form method="post" action="'.self::e($url).'#impact">'
            .self::hidden('csrf',$csrf).self::hidden('publication',$publication).'<label>Dossiertype <select name="context_kind">';
        foreach(OfficeMarketImpactContext::KINDS as $code=>$name)$h.='<option value="'.self::e($code).'">'.self::e($name).'</option>';
        $h.='</select></label><label>Dossier-ID <input type="number" min="1" name="scope_id" required></label><label>Startpositie (0, 30, 60 enz.) <input type="number" min="0" max="9990" step="30" name="offset" value="0" required></label>';
        if($canRequest)$h.='<button name="action" value="impact_preview">Te delen gegevens bekijken</button> ';
        return $h.'<button name="action" value="impact_history">Voorstelhistorie bekijken</button></form></details>';
    }
    private static function table(array $mapping):string{
        $h='<div class="office-dash-table-wrap"><table><thead><tr><th>AI-referentie</th><th>Soort</th><th>Omschrijving</th><th>Record (lokaal)</th><th>Financiële grondslag (lokaal)</th></tr></thead><tbody>';
        foreach($mapping as $ref=>$item)$h.='<tr><th>'.self::e($ref).'</th><td>'.self::e(self::kind($item['kind'])).'</td><td>'.self::e($item['label']).'</td><td>'.self::e($item['record_id']).'</td><td>'.self::money($item['baseline_cents']).'<br>'.self::e($item['baseline_kind']).'</td></tr>';
        return $h.'</tbody></table></div>';
    }
    public static function history(array $rows,string $url):string{
        $h='<h3>Voorstelhistorie voor deze selectie</h3>';
        if(!$rows)return $h.'<p>Nog geen voorstellen.</p>';
        foreach($rows as $row)$h.='<p><a href="'.self::e($url.'&impact='.$row['id'].'#impact').'">Voorstel '.self::e($row['id']).'</a> · '.self::e($row['status']).' · '.self::e($row['created_at']).' UTC</p>';
        return $h;
    }
    public static function preview(array $preview,array $history,string $csrf,string $url):string{
        $s=$preview['source'];$local=$preview['context']['local'];$data=$s['projection'];
        $h='<section class="office-dash-panel" id="impact"><h2>AI-impactanalyse · gegevensvoorvertoning</h2><p>Er is nog niets naar de AI-provider verzonden. Alleen de onderstaande vier bronvelden en de gealiaste kandidaatlabels worden aan de provider aangeboden. Controleer ze op persoonsgegevens of vertrouwelijke informatie. Record-ID’s, bedragen en volledige dossiers blijven lokaal; de ondertekende integratie ontvangt de revisiehashes.</p>';
        foreach(['title'=>'Brontitel','classification'=>'Classificatie','summary'=>'Bronnotitie','consequence'=>'Consequentie'] as $key=>$label)$h.='<p><strong>'.self::e($label).':</strong> '.self::e($data[$key]).'</p>';
        $h.='<p>Selectie '.self::e($local['offset']+1).'–'.self::e($local['offset']+count($local['mapping'])).' van '.self::e($local['total']).'</p>'.self::table($local['mapping']);
        $h.='<form method="post" action="'.self::e($url).'#impact">'.self::hidden('csrf',$csrf).self::hidden('action','impact_request')
            .self::hidden('publication',$s['publication_id']).self::hidden('context_kind',$local['kind']).self::hidden('scope_id',$local['scope_id'])
            .self::hidden('offset',$local['offset']).self::hidden('ticket',$preview['ticket'])
            .'<p><label><input type="checkbox" name="consent" value="yes" required> Ik heb de te delen gegevens gecontroleerd en geef toestemming voor deze specifieke AI-analyse.</label></p><button>Conceptimpact aanvragen</button></form>';
        return $h.self::history($history,$url).'</section>';
    }
    public static function proposal(array $row,bool $canReview,string $csrf,string $url,string $actor):string{
        $d=$row['data'];$local=$d['context'];$source=$d['source'];$result=$d['result'];
        $h='<section class="office-dash-panel" id="impact"><h2>Impactvoorstel '.self::e($row['id']).'</h2><p><strong>'.self::e($row['status']).'</strong> · '.($row['current']?'Actuele bron en dossierrevisie':'Verouderd: niet meer bruikbaar als actueel voorstel').'</p><p>Conceptadvies, geen wijziging van financiële of technische gegevens. Goedkeuren betreft uitsluitend deze vastlegging.</p><p>Bron: <a rel="noopener noreferrer" href="'.self::e($source['url']).'">'.self::e($source['projection']['title']).'</a> · bronnotitie '.self::e($source['assessment_id']).'</p>';
        $h.='<p>Dossier '.self::e($local['kind']).' #'.self::e($local['scope_id']).' · auteur '.self::e($row['author_id']).' · '.self::e($row['created_at']).' UTC</p><p>'.self::e($result['limitations']).'</p>';
        $directions=['increase_possible'=>'Mogelijke stijging','decrease_possible'=>'Mogelijke daling','unknown'=>'Onbekend','no_effect_identified'=>'Geen impact herkend'];
        $relevance=['possible'=>'Mogelijk relevant','uncertain'=>'Onzeker','no_effect_identified'=>'Geen impact herkend'];
        foreach($result['findings'] as $f){
            $item=$local['mapping'][$f['ref']];
            $h.='<article class="office-dash-card"><h3>'.self::e($item['label']).' · '.self::e(self::kind($item['kind'])).'</h3><p>Record '.self::e($item['record_id']).' · '.self::e($relevance[$f['relevance']]).'</p><p><strong>Financieel:</strong> '.self::e($directions[$f['financial_direction']]).'; lokale grondslag '.self::money($item['baseline_cents']).' ('.self::e($item['baseline_kind']).'). Geen vastgesteld impactbedrag.</p>';
            foreach(['quality'=>'Kwaliteit','lifespan'=>'Levensduur','execution'=>'Uitvoerbaarheid','reason'=>'Onderbouwing','next_check'=>'Vervolgcontrole'] as $key=>$label)$h.='<p><strong>'.self::e($label).':</strong> '.self::e($f[$key]).'</p>';
            $h.='</article>';
        }
        if(!$result['findings'])$h.='<p>Geen bevindingen voor deze selectie; dit bewijst niet dat er geen impact is.</p>';
        $h.='<details><summary>Bron- en dossierbewijs</summary><p>Bronhash '.self::e($row['source_sha256']).' · dossierhash '.self::e($row['context_sha256']).' · voorstelhash '.self::e($row['content_sha256']).'</p>'.self::table($local['mapping']).'</details>';
        if($row['reviewer_id']!==null)$h.='<p>Beoordelaar '.self::e($row['reviewer_id']).' · '.self::e($row['reviewed_at']).' UTC · '.self::e($row['review_reason']).'</p>';
        if($canReview&&$row['current']&&$row['status']==='pending'&&(string)$row['author_id']!==$actor)
            $h.='<form method="post" action="'.self::e($url).'">'.self::hidden('csrf',$csrf).self::hidden('action','impact_review').self::hidden('id',$row['id']).self::hidden('hash',$row['content_sha256']).'<label>Motivering <input name="reason" required maxlength="1000"></label><button name="decision" value="approved">Concept beoordelen: akkoord</button> <button name="decision" value="rejected">Afwijzen</button></form>';
        return $h.'</section>';
    }
}
