<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

/** Existing dashboard theme, escaped source evidence, no client-side calculation. */
final class OfficeMarketIndexView
{
    private static function e(mixed $s):string{return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private static function money(?int $cents):string {
        if($cents===null)return 'Niet berekenbaar';
        return ($cents<0?'−':'').'€ '.number_format(intdiv(abs($cents),100),0,',','.').','.str_pad((string)(abs($cents)%100),2,'0',STR_PAD_LEFT);
    }
    private static function options(array $items):string {
        $out='';foreach($items as $k=>$label)$out.='<option value="'.self::e($k).'">'.self::e($label).'</option>';return $out;
    }

    public static function render(OfficeMarketIndex $index,OfficeMarketMonitor $monitor,string $actor,?string $csrf,?array $scenario,string $action):string
    {
        $h='<section class="office-dash-panel" id="indices"><h2>Historisch indexeringscentrum</h2>';
        if(!$index->ready())return $h.'<p>Indexschema nog niet geverifieerd. Geen scenario beschikbaar.</p></section>';
        $h.='<p>Historische indexniveaus per kostencomponent. Alleen de laatste onafhankelijk beoordeelde revisie uit exact dezelfde reeks en hetzelfde toepassingsgebied is bruikbaar. Nieuwbouw is niet gelijk aan onderhoud. Prognoses blijven scenario’s.</p>';
        $rows=$index->history($actor);
        if(!$rows)$h.='<p>Geen indexbewijs geregistreerd. Geen standaardwaarde of fictief cijfer ingevuld.</p>';
        $h.='<div class="office-dash-table-wrap"><table><thead><tr><th>Revisie</th><th>Reeks en toepassingsgebied</th><th>Periode en basis</th><th>Index</th><th>Bron</th><th>Beoordeling</th></tr></thead><tbody>';
        foreach($rows as $row){
            $state=match($row['status']){'approved'=>'Goedgekeurd','rejected'=>'Afgewezen',default=>'Te beoordelen'};
            $h.='<tr><td>'.self::e($row['id']).((int)$row['current_revision']===1?' · actueel':' · vervangen').'</td><td>'.self::e(OfficeMarketIndex::COMPONENTS[$row['component']]).' · '.self::e(OfficeMarketIndex::SCOPES[$row['scope_code']]).'<br>'.self::e($row['publisher'].' '.$row['series_code']).'</td><td>'.self::e($row['period_code'].' / '.$row['basis_period']).'</td><td>'.self::e(OfficeMarketIndex::level((int)$row['value_units'])).'<br>'.self::e(OfficeMarketIndex::KINDS[$row['kind']]).'</td><td><a rel="noopener noreferrer" href="'.self::e($row['source_url']).'">Bron '.self::e($row['source_date']).'</a><br>'.self::e($row['evidence_note']).'</td><td>'.self::e($state).' · invoer '.self::e($row['author_id']);
            if($row['reviewer_id']!==null)$h.='<br>Beoordeeld door '.self::e($row['reviewer_id']).' op '.self::e($row['reviewed_at']).' UTC<br>'.self::e($row['review_reason']);
            if($csrf!==null&&$monitor->allows($actor,'index_review')&&$row['status']==='pending'&&(int)$row['current_revision']===1&&(string)$row['author_id']!==$actor){
                $h.='<form method="post" action="'.self::e($action).'#indices"><input type="hidden" name="csrf" value="'.self::e($csrf).'"><input type="hidden" name="action" value="index_review"><input type="hidden" name="id" value="'.self::e($row['id']).'"><input type="hidden" name="hash" value="'.self::e($row['content_sha256']).'"><label>Motivering <input name="reason" required maxlength="1000"></label><button name="decision" value="approved">Goedkeuren</button> <button name="decision" value="rejected">Afwijzen</button></form>';
            }
            $h.='</td></tr>';
        }
        $h.='</tbody></table></div><p>Maximaal 200 recente revisies; oude bewijsregels blijven in opslag.</p>';
        if($csrf!==null&&$monitor->allows($actor,'index_create')){
            $h.='<details><summary>Nieuwe indexrevisie registreren</summary><form method="post" action="'.self::e($action).'#indices" class="office-dossier-form"><input type="hidden" name="csrf" value="'.self::e($csrf).'"><input type="hidden" name="action" value="index_create"><label>Kostencomponent <select name="component">'.self::options(OfficeMarketIndex::COMPONENTS).'</select></label><label>Toepassingsgebied <select name="scope">'.self::options(OfficeMarketIndex::SCOPES).'</select></label><label>Uitgever <input name="publisher" required maxlength="100"></label><label>Exacte reeks/datasetcode en definitie <input name="series" required maxlength="160"></label><label>Basisjaar of maand <input name="basis" placeholder="JJJJ of JJJJ-MM" required maxlength="7"></label><label>Indexperiode <input name="period" type="month" required></label><label>Indexniveau <input name="value" required inputmode="decimal" maxlength="16"></label><label>Type <select name="kind">'.self::options(OfficeMarketIndex::KINDS).'</select></label><label>Bronpublicatiedatum <input name="source_date" required type="date"></label><label>Bron-URL <input name="source_url" required type="url" maxlength="2048"></label><label>Grondslag, eenheid en toepassingsbeperking <input name="evidence_note" required maxlength="1000"></label><button>Als te beoordelen revisie opslaan</button></form></details>';
        }
        if($csrf!==null){
            $h.='<h3>Indexscenario (geen wijziging van calculatie of MJOP)</h3><form method="post" action="'.self::e($action).'#indices"><input type="hidden" name="csrf" value="'.self::e($csrf).'"><input type="hidden" name="action" value="index_scenario"><label>Toepassingsgebied <select name="scenario_scope">'.self::options(OfficeMarketIndex::SCOPES).'</select></label><label>Van <input type="month" name="from" required></label><label>Naar <input type="month" name="to" required></label><div class="office-dash-table-wrap"><table><thead><tr><th>Component</th><th>Basisbedrag in eurocenten</th><th>Basisrevisie-ID</th><th>Doelrevisie-ID</th></tr></thead><tbody>';
            foreach(OfficeMarketIndex::COMPONENTS as $key=>$label){$h.='<tr><th>'.self::e($label).'</th><td><input aria-label="'.self::e($label).' eurocenten" name="cost['.$key.'][cents]" required inputmode="numeric" pattern="[0-9]+" maxlength="11"></td><td><input aria-label="'.self::e($label).' basisrevisie" name="cost['.$key.'][base]" inputmode="numeric" maxlength="16"></td><td><input aria-label="'.self::e($label).' doelrevisie" name="cost['.$key.'][target]" inputmode="numeric" maxlength="16"></td></tr>';}
            $h.='</tbody></table></div><p>Vul alle vijf bedragen in; nul is een expliciete keuze. Gebruik actuele goedgekeurde revisie-ID’s uit het register.</p><button>Scenario doorrekenen</button></form>';
        }
        if($scenario!==null){
            $h.='<div role="status"><h3>Scenarioberekening</h3><p>'.self::e(OfficeMarketIndex::SCOPES[$scenario['scope']].' · '.$scenario['from'].' → '.$scenario['to']).'</p><p>'.self::e(match($scenario['status']){'blocked'=>'Geblokkeerd: ontbrekend of ongeschikt indexbewijs.','forecast_only'=>'Prognosescenario, niet geschikt voor automatische toepassing.',default=>'Onderbouwd rekenscenario; nog geen domeinbesluit.'}).'</p><table><thead><tr><th>Component</th><th>Basis</th><th>Herrekend</th><th>Grondslag</th></tr></thead><tbody>';
            foreach($scenario['rows'] as $row){
                $evidence=$row['reason']??($row['base']===null?'Expliciet nulbedrag':('Revisies '.$row['base']['id'].' → '.$row['target']['id'].' · '.$row['base']['period_code'].' → '.$row['target']['period_code']));
                $h.='<tr><th>'.self::e($row['label']).'</th><td>'.self::money($row['base_cents']).'</td><td>'.self::money($row['adjusted_cents']).'</td><td>'.self::e($evidence).'</td></tr>';
            }
            $h.='</tbody></table><p>Basis totaal '.self::money($scenario['before_cents']).' · scenario totaal '.self::money($scenario['after_cents']).' · verschil '.self::money($scenario['difference_cents']).'</p><p>Geen bedragen gewijzigd of opgeslagen in Calc, MJOP, werkbegrotingen of prijsbibliotheek.</p></div>';
        }
        return $h.'</section>';
    }
}
