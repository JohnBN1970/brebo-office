<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

final class OfficeMarketImpactFinanceView
{
    private static function e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private static function hidden(string $key,mixed $v):string{return '<input type="hidden" name="'.self::e($key).'" value="'.self::e($v).'">';}
    private static function money(?int $cents):string{return $cents===null?'Niet berekenbaar':($cents<0?'−':'').'€ '.number_format(intdiv(abs($cents),100),0,',','.').','.str_pad((string)(abs($cents)%100),2,'0',STR_PAD_LEFT);}
    public static function forms(array $proposal,array $history,bool $create,string $csrf,string $url):string{
        $h='<section class="office-dash-panel" id="impact-finance"><h2>Financiële impact per getroffen record</h2><p>Rekenscenario op bestaande bedragen en gecontroleerde indexrevisies; geen voorspelling van het daadwerkelijke marktbedrag. Recept en onderliggende regels niet optellen. Geen wijziging in dossiers.</p>';
        foreach($history as $row)$h.='<p><a href="'.self::e($url.'&impact='.$proposal['id'].'&finance='.$row['id'].'#impact-finance').'">Financieel voorstel '.self::e($row['id']).'</a> · '.self::e($row['candidate_ref']).' · '.self::e($row['status']).' · '.self::e($row['created_at']).' UTC</p>';
        if(!$create||!$proposal['current']||$proposal['status']!=='approved')return $h.'<p>Voor nieuwe scenario’s is een actueel onafhankelijk beoordeeld impactvoorstel en invoerrecht vereist.</p></section>';
        foreach($proposal['data']['result']['findings'] as $finding){
            $ref=$finding['ref'];$item=$proposal['data']['context']['mapping'][$ref];
            $h.='<details><summary>'.self::e($item['label']).' · '.self::money($item['baseline_cents']).'</summary>';
            if(($item['baseline_cents']??0)<=0){$h.='<p>Geen positieve geregistreerde kostenbasis. Geen bedrag berekend.</p></details>';continue;}
            $canonical=in_array($item['kind'],['line','recipe'],true);
            if($canonical&&!is_array($item['component_cents']??null)){$h.='<p>Canonieke kostenverdeling ontbreekt.</p></details>';continue;}
            $h.='<p>'.self::e($item['baseline_kind']).'. '.($canonical?'De vijf componenten zijn server-side afgeleid uit Calc.':'Voer de onderbouwde vijf kostencomponenten in; het totaal moet exact gelijk zijn aan de geregistreerde grondslag.').'</p><form method="post" action="'.self::e($url).'#impact-finance">'
                .self::hidden('csrf',$csrf).self::hidden('action','impact_finance_preview').self::hidden('id',$proposal['id']).self::hidden('hash',$proposal['content_sha256']).self::hidden('candidate_ref',$ref)
                .'<label>Toepassingsgebied <select name="scenario_scope">';
            foreach(OfficeMarketIndex::SCOPES as $key=>$name){if($proposal['scope_kind']==='maintenance'&&!in_array($key,['maintenance','renovation'],true))continue;$h.='<option value="'.self::e($key).'">'.self::e($name).'</option>';}
            $h.='</select></label><label>Basisperiode <input name="from" type="month" required></label><label>Doelperiode <input name="to" type="month" required></label><label>Bron van kostenverdeling en indexkeuze <input name="basis_note" maxlength="1000" required></label><table><thead><tr><th>Component</th><th>Basisbedrag (eurocent)</th><th>Basisindex-ID</th><th>Doelindex-ID</th></tr></thead><tbody>';
            foreach(OfficeMarketIndex::COMPONENTS as $code=>$label){
                $h.='<tr><th>'.self::e($label).'</th><td>'.($canonical?self::e($item['component_cents'][$code]).self::hidden('cost['.$code.'][cents]',$item['component_cents'][$code]):'<input aria-label="'.self::e($label).' eurocent" name="cost['.$code.'][cents]" required inputmode="numeric" pattern="[0-9]+" maxlength="11">').'</td>'
                    .'<td><input aria-label="'.self::e($label).' basisindex" name="cost['.$code.'][base]" inputmode="numeric" maxlength="16"></td><td><input aria-label="'.self::e($label).' doelindex" name="cost['.$code.'][target]" inputmode="numeric" maxlength="16"></td></tr>';
            }
            $h.='</tbody></table><p>Gebruik actuele, goedgekeurde revisie-ID’s uit het <a href="#indices">indexregister</a>. Een bedrag van nul moet bewust zijn vastgesteld.</p><button>Doorrekenen</button></form></details>';
        }
        return $h.'</section>';
    }
    private static function result(array $data):string{
        $s=$data['scenario'];$h='<h3>'.self::e($data['item']['label']).'</h3><p>'.self::e($data['item']['baseline_kind']).' · '.self::e(OfficeMarketIndex::SCOPES[$s['scope']]).' · '.self::e($s['from'].' → '.$s['to']).'</p><p>'.self::e($data['basis_note']).'</p>';
        $h.='<p>'.self::e(match($s['status']){'blocked'=>'Geblokkeerd door ontbrekend/ongeschikt indexbewijs.','forecast_only'=>'Prognose, geen gemeten kostenontwikkeling.',default=>'Rekenscenario met beoordeelde metingen; geen feitelijke prijswijziging.'}).'</p><table><thead><tr><th>Kostencomponent</th><th>Basis</th><th>Herrekend</th><th>Bronrevisies</th></tr></thead><tbody>';
        foreach($s['rows'] as $row){
            $h.='<tr><th>'.self::e($row['label']).'</th><td>'.self::money($row['base_cents']).'</td><td>'.self::money($row['adjusted_cents']).'</td><td>';
            if($row['base']!==null&&$row['target']!==null)$h.='<a rel="noopener noreferrer" href="'.self::e($row['base']['source_url']).'">Basis '.self::e($row['base']['id']).'</a> → <a rel="noopener noreferrer" href="'.self::e($row['target']['source_url']).'">Doel '.self::e($row['target']['id']).'</a>';
            else $h.=self::e($row['reason']??'Nulbedrag');
            $h.='</td></tr>';
        }
        return $h.'</tbody></table><p><strong>Basis '.self::money($s['before_cents']).' → scenario '.self::money($s['after_cents']).' · verschil '.self::money($s['difference_cents']).'</strong></p><p>Geen automatische toepassing of wijziging in Calc, MJOP, werkbegroting of prijsbibliotheek.</p>';
    }
    public static function preview(array $data,string $csrf,string $url):string{
        $h='<section class="office-dash-panel" id="impact-finance"><h2>Financieel rekenscenario · voorvertoning</h2>'.self::result($data);
        if($data['scenario']['status']!=='blocked'){
            $s=$data['scenario'];$h.='<form method="post" action="'.self::e($url).'#impact-finance">'
                .self::hidden('csrf',$csrf).self::hidden('action','impact_finance_capture').self::hidden('id',$data['proposal_id']).self::hidden('hash',$data['proposal_sha256'])
                .self::hidden('candidate_ref',$data['candidate_ref']).self::hidden('scenario_scope',$s['scope']).self::hidden('from',$s['from']).self::hidden('to',$s['to'])
                .self::hidden('basis_note',$data['basis_note']).self::hidden('preview_hash',OfficeMarketImpactFinance::previewHash($data));
            foreach($data['inputs'] as $code=>$input)foreach($input as $key=>$v)$h.=self::hidden('cost['.$code.']['.$key.']',$v??'');
            $h.='<button>Als te beoordelen financieel voorstel vastleggen</button></form>';
        }
        return $h.'</section>';
    }
    public static function stored(array $row,bool $review,string $actor,string $csrf,string $url,bool $apply=false):string{
        $h='<section class="office-dash-panel" id="impact-finance"><h2>Financieel voorstel '.self::e($row['id']).'</h2><p>'.self::e($row['status']).' · '.($row['current']?'Actueel bewijs':'Verouderd bewijs; niet meer gebruiken').'</p>'.self::result($row['data']).'<p>SHA-256 '.self::e($row['content_sha256']).' · auteur '.self::e($row['author_id']).' · '.self::e($row['created_at']).' UTC</p>';
        if($row['reviewer_id']!==null)$h.='<p>Beoordeeld door '.self::e($row['reviewer_id']).' · '.self::e($row['review_reason']).'</p>';
        if($review&&$row['current']&&$row['status']==='pending'&&(string)$row['author_id']!==$actor)
            $h.='<form method="post" action="'.self::e($url).'">'.self::hidden('csrf',$csrf).self::hidden('action','impact_finance_review').self::hidden('id',$row['id']).self::hidden('proposal_id',$row['proposal_id']).self::hidden('hash',$row['content_sha256']).'<label>Motivering <input name="reason" required maxlength="1000"></label><button name="decision" value="approved">Scenario beoordelen: akkoord</button> <button name="decision" value="rejected">Afwijzen</button></form>';
        if($apply&&$row['current']&&$row['status']==='approved'&&$row['data']['item']['kind']==='measure'
            &&$row['data']['scenario']['status']==='reviewed_measurement_scenario')
            $h.='<form method="post" action="'.self::e($url).'#impact-finance">'.self::hidden('csrf',$csrf).self::hidden('action','impact_maintenance_preview').self::hidden('id',$row['id']).self::hidden('proposal_id',$row['proposal_id']).self::hidden('hash',$row['content_sha256']).'<button>Nieuw MJOP-alternatief voorbereiden</button></form>';
        if($apply&&$row['current']&&$row['status']==='approved'&&$row['data']['item']['kind']==='line'
            &&$row['data']['scenario']['status']==='reviewed_measurement_scenario')
            $h.='<form method="post" action="'.self::e($url).'#impact-finance">'.self::hidden('csrf',$csrf).self::hidden('action','impact_calc_preview').self::hidden('id',$row['id']).self::hidden('proposal_id',$row['proposal_id']).self::hidden('hash',$row['content_sha256']).'<button>Prijswijziging concept-Calc voorbereiden</button></form>';
        if($apply&&$row['current']&&$row['status']==='approved'&&$row['data']['item']['kind']==='dmjop_asset'
            &&$row['data']['scenario']['status']==='reviewed_measurement_scenario')
            $h.='<form method="post" action="'.self::e($url).'#impact-finance">'.self::hidden('csrf',$csrf).self::hidden('action','impact_dmjop_preview').self::hidden('id',$row['id']).self::hidden('proposal_id',$row['proposal_id']).self::hidden('hash',$row['content_sha256']).'<button>DMJOP-afschrijvingsalternatief voorbereiden</button></form>';
        return $h.'</section>';
    }
    public static function dmjopPreview(array $data,string $csrf,string $url):string{
        $old=$data['old_schedule'];$new=$data['new_schedule'];
        $h='<section class="office-dash-panel" id="impact-finance"><h2>Nieuw DMJOP-afschrijvingsalternatief</h2><p>'.self::e($data['label']).' · bronalternatief '.self::e($data['source_scenario']).'</p><p>De native DMJOP-rekenkern heeft één investering herberekend. Restwaarde, technische en economische levensduur en aanvangsjaar blijven ongewijzigd. De technische planning, kasstromen en MJOP-reserve wijzigen niet.</p><p>Andere investeringen ('.self::e($data['other_asset_count']).'), energiemodellen en subsidiegrondslagen worden niet automatisch overgenomen. Het nieuwe scenario is geen volledige nieuwe DMJOP-beoordeling.</p><table><thead><tr><th>Investering</th><th>Bestaand</th><th>Nieuw alternatief</th></tr></thead><tbody>';
        foreach(['acquisition_cents'=>'Aanschafwaarde','residual_cents'=>'Restwaarde','depreciable_cents'=>'Afschrijfbare waarde'] as $key=>$label)
            $h.='<tr><th>'.self::e($label).'</th><td>'.self::money($old[$key]).'</td><td>'.self::money($new[$key]).'</td></tr>';
        $h.='</tbody></table><p>Economische levensduur: '.self::e($old['economic_life_years']).' jaar · technische levensduur: '.self::e($old['technical_life_years']).' jaar · start '.self::e($old['start_year']).'.</p><table><thead><tr><th>Jaar</th><th>Bestaande afschrijving</th><th>Nieuwe afschrijving</th><th>Nieuwe boekwaarde einde jaar</th></tr></thead><tbody>';
        foreach($old['years'] as $i=>$year)$h.='<tr><th>'.self::e($year['year']).'</th><td>'.self::money($year['depreciation_cents']).'</td><td>'.self::money($new['years'][$i]['depreciation_cents']).'</td><td>'.self::money($new['years'][$i]['closing_cents']).'</td></tr>';
        return $h.'</tbody></table><form method="post" action="'.self::e($url).'">'.self::hidden('csrf',$csrf).self::hidden('action','impact_dmjop_apply')
            .self::hidden('id',$data['id']).self::hidden('proposal_id',$data['proposal_id']).self::hidden('hash',$data['financial_sha256'])
            .self::hidden('preview_hash',OfficeMarketImpactFinance::previewHash($data))
            .'<label><input type="checkbox" name="confirm" value="yes" required> Ik geef akkoord om deze afzonderlijke afschrijvingsvergelijking als nieuw alternatief op te slaan, zonder de bestaande scenario’s te wijzigen.</label><button>Opslaan via DMJOP</button></form></section>';
    }
    public static function calcPreview(array $data,string $csrf,string $url):string{
        $h='<section class="office-dash-panel" id="impact-finance"><h2>Conceptcalculatie · prijswijziging voorvertoning</h2><p>'.self::e($data['label']).' · '.self::e($data['quantity'].' '.$data['unit']).'</p><p>Alleen deze gewone handmatige conceptregel, via de bestaande Calc-werkbank en revisiehistorie. Geen wijziging in hoeveelheid, eenheid, btw, recept, prijsbibliotheek, uitgegeven offerte of werkbegroting.</p><table><thead><tr><th>Component</th><th>Oud per eenheid (€)</th><th>Nieuw per eenheid (€)</th></tr></thead><tbody>';
        foreach(OfficeMarketIndex::COMPONENTS as $key=>$label)$h.='<tr><th>'.self::e($label).'</th><td>'.self::e(str_replace('.',',',$data['old_unit_costs'][$key])).'</td><td>'.self::e(str_replace('.',',',$data['new_unit_costs'][$key])).'</td></tr>';
        return $h.'</tbody></table><p>Directe regelkosten: '.self::money($data['before_cents']).' → '.self::money($data['after_cents']).'</p><form method="post" action="'.self::e($url).'">'.self::hidden('csrf',$csrf).self::hidden('action','impact_calc_apply')
            .self::hidden('id',$data['id']).self::hidden('proposal_id',$data['proposal_id']).self::hidden('hash',$data['financial_sha256'])
            .self::hidden('preview_hash',OfficeMarketImpactFinance::previewHash($data))
            .'<label><input type="checkbox" name="confirm" value="yes" required> Ik geef akkoord voor deze exacte prijswijziging in de open conceptcalculatie.</label><button>Opslaan via Calc</button></form></section>';
    }
    public static function maintenancePreview(array $data,string $csrf,string $url):string{
        $h='<section class="office-dash-panel" id="impact-finance"><h2>Nieuw MJOP-alternatief · voorvertoning</h2><p>De native MJOP-rekenkern heeft de alternatieve planning doorgerekend. Basisplan en eerder uitgegeven rapporten worden niet gewijzigd. De gemeten indexfactor wordt uitsluitend toegepast op de geselecteerde maatregel binnen hetzelfde prijspeiljaar.</p><p>Eenheidsprijs '.self::money($data['unit_before_cents']).' → '.self::money($data['unit_after_cents']).' · kostenfactor '.self::e(number_format($data['factor_bps']/100,2,',','.')).'%</p><table><thead><tr><th>Volledig MJOP</th><th>Basis</th><th>Nieuw alternatief</th></tr></thead><tbody>';
        foreach(['total_cents'=>'Uitgaven planperiode','required_annual_contribution_cents'=>'Benodigde jaarstorting','minimum_balance_cents'=>'Laagste reserve','funding_gap_cents'=>'Reservetekort','closing_balance_cents'=>'Eindreserve'] as $key=>$label)
            $h.='<tr><th>'.self::e($label).'</th><td>'.self::money($data['old_summary'][$key]).'</td><td>'.self::money($data['new_summary'][$key]).'</td></tr>';
        $h.='</tbody></table><form method="post" action="'.self::e($url).'">'.self::hidden('csrf',$csrf).self::hidden('action','impact_maintenance_apply')
            .self::hidden('id',$data['id']).self::hidden('proposal_id',$data['proposal_id']).self::hidden('hash',$data['financial_sha256'])
            .self::hidden('preview_hash',OfficeMarketImpactFinance::previewHash($data))
            .'<label><input type="checkbox" name="confirm" value="yes" required> Ik geef akkoord om dit als nieuw alternatief op te slaan, zonder het technische basisplan te wijzigen.</label><button>Opslaan via MJOP</button></form></section>';
        return $h;
    }
}
