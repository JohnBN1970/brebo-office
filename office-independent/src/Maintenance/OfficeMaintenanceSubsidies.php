<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use InvalidArgumentException;

/** RVO reference directory + human-assessed scenario investments.
 * No assumed eligibility, rate, available budget, or future entitlement.
 * One funding scheme per planned first execution: no unverified stacking.
 */
final class OfficeMaintenanceSubsidies
{
    private const MAX=1000000000000;
    public const CATALOG_REVISION='2026-12-12-v1';

    public static function catalog():array
    {
        return [
            'svve'=>['name'=>'SVVE – maatregelen','target'=>'VvE, woonvereniging of wooncoöperatie','type'=>'grant','url'=>'https://www.rvo.nl/subsidies-financiering/svve/verduurzamingsmaatregelen','source_date'=>'2026-09-25'],
            'svve_advice'=>['name'=>'SVVE – onderzoek en DMJOP-advies','target'=>'VvE, woonvereniging of wooncoöperatie','type'=>'advice','url'=>'https://www.rvo.nl/subsidies-financiering/svve/verduurzamingsonderzoek','source_date'=>'2026-09-25'],
            'svoh'=>['name'=>'SVOH','target'=>'Verhuurder bestaande huurwoningen','type'=>'grant','url'=>'https://www.rvo.nl/subsidies-financiering/svoh','source_date'=>'2026-12-02'],
            'isde'=>['name'=>'ISDE','target'=>'Woningeigenaar of zakelijke gebruiker','type'=>'grant','url'=>'https://www.rvo.nl/subsidies-financiering/ISDE','source_date'=>'2026-12-02'],
            'dumava'=>['name'=>'DUMAVA','target'=>'Eigenaar maatschappelijk vastgoed','type'=>'grant','url'=>'https://www.rvo.nl/subsidies-financiering/dumava','source_date'=>'2026-10-16'],
            'eia'=>['name'=>'EIA – fiscale aftrek','target'=>'Ondernemer onder inkomsten- of vennootschapsbelasting','type'=>'tax','url'=>'https://www.rvo.nl/subsidies-financiering/eia/ondernemers/voorwaarden','source_date'=>'2026-09-03'],
        ];
    }

    private static function fail(string $s):never {throw new InvalidArgumentException($s);}
    private static function int(mixed $v,int $min=0,int $max=self::MAX):int
    {
        if(is_string($v)&&preg_match('/^(0|[1-9][0-9]*)$/D',$v))$v=filter_var($v,FILTER_VALIDATE_INT);
        if(!is_int($v)||$v<$min||$v>$max)self::fail('Ongeldige subsidiegrondslag of bedrag.');
        return $v;
    }
    private static function text(mixed $v,int $max,bool $required=true):string
    {
        if(!is_string($v)||!mb_check_encoding($v,'UTF-8')||str_contains($v,"\0")||mb_strlen($v)>$max||($required&&trim($v)===''))self::fail('Leg de subsidiebron, voorwaarden en afweging volledig vast.');
        return trim($v);
    }
    private static function date(mixed $v):string
    {
        if(!is_string($v)||!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$v,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))self::fail('Ongeldige peildatum of aanvraagtermijn.');
        return $v;
    }
    private static function url(mixed $v):string
    {
        $v=self::text($v,1000);$p=parse_url($v);
        if(!is_array($p)||($p['scheme']??'')!=='https'||!in_array(strtolower($p['host']??''),['rvo.nl','www.rvo.nl'],true)||isset($p['user'])||isset($p['pass'])||isset($p['port']))self::fail('Gebruik een officiële HTTPS-bron van RVO.');
        return $v;
    }

    /** Canonical historical record; never reinterpret an old assessment with new tariffs. */
    public static function record(mixed $r):array
    {
        if(!is_array($r))self::fail('Ongeldige subsidiebeoordeling.');
        $id=$r['scheme']??null;$type=$r['type']??null;$hash=$r['source_hash']??null;
        if(!is_string($id)||!preg_match('/^[a-z][a-z0-9_]{1,39}$/D',$id)||!in_array($type,['grant','tax'],true)||!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash))self::fail('Onbekende regeling of scenariobron.');
        // EIA may never be represented as a cash grant.
        if(($id==='eia')!==($type==='tax')||$id==='svve_advice')self::fail('Gebruik de juiste financiële categorie voor de regeling.');
        $status=$r['status']??null;
        if(!in_array($status,['potential','applied','awarded','received','rejected'],true)||($type==='tax'&&$status==='received'))self::fail('Ongeldige status voor deze regeling.');
        $gross=self::int($r['gross_cents']??null,1);$regular=self::int($r['regular_cents']??null);
        $eligible=self::int($r['eligible_cents']??null,1,$gross);
        $method=$r['calculation_method']??null;
        if(!in_array($method,['fixed','percentage','unit'],true))self::fail('Kies een vaste, procentuele of eenheidsraming.');
        // Preserve the actual scheme ceiling; the estimated award is separately bounded by eligible costs.
        $cap=self::int($r['cap_cents']??null,1);
        // All amount inputs explicit; no silent defaults for rates, caps or eligible quantities.
        $fixed=$method==='fixed'?self::int($r['fixed_cents']??null,1):null;
        $bps=$method==='percentage'?self::int($r['rate_bps']??null,1,10000):null;
        $rate=$method==='unit'?self::int($r['unit_rate_cents']??null,1):null;
        $units=$method==='unit'?self::int($r['eligible_quantity_hundredths']??null,1,100000000):null;
        $calculated=match($method){
            'fixed'=>$fixed,
            'percentage'=>intdiv($eligible*$bps+5000,10000),
            'unit'=>$rate>intdiv($cap*100,$units)?$cap:intdiv($rate*$units+50,100),
        };
        $estimate=min($calculated,$cap,$eligible);
        if($estimate<=0)self::fail('De onderbouwde berekening moet een positief bedrag geven.');
        $awarded=self::int($r['awarded_cents']??null,0,$eligible);
        $received=self::int($r['received_cents']??null,0,$awarded);
        if(in_array($status,['potential','applied','rejected'],true)&&($awarded!==0||$received!==0))self::fail('Niet toegekende bedragen mogen niet als zeker worden opgevoerd.');
        if(in_array($status,['awarded','received'],true)&&$awarded===0)self::fail('Vul de werkelijke beschikking of verklaring in.');
        if($type==='tax'&&$received!==0)self::fail('Fiscale aftrek is geen subsidieontvangst.');
        if($status==='received'&&$received!==$awarded)self::fail('Volledige ontvangst vereist het volledige toegekende bedrag.');
        if($status==='awarded'&&$received>0&&$received===$awarded)self::fail('Kies ontvangen bij volledige ontvangst.');
        $review=self::date($r['reviewed_on']??null);$deadline=self::date($r['deadline']??null);
        $year=self::int($r['execution_year']??null,1900,2260);
        return ['scheme'=>$id,'name'=>self::text($r['name']??null,180),'type'=>$type,'catalog_revision'=>self::text($r['catalog_revision']??null,80),
            'source_hash'=>$hash,'execution_year'=>$year,'gross_cents'=>$gross,'regular_cents'=>$regular,'eligible_cents'=>$eligible,
            'include_vat'=>match($r['include_vat']??null){true=>true,false=>false,default=>self::fail('BTW-grondslag ontbreekt.')},
            'rule_year'=>self::int($r['rule_year']??null,1900,2260),'reviewed_on'=>$review,'deadline'=>$deadline,
            'source_url'=>self::url($r['source_url']??null),'source_revision'=>self::text($r['source_revision']??null,500),
            'eligibility'=>self::text($r['eligibility']??null,2000),'combination'=>self::text($r['combination']??null,2000),
            'regular_source'=>self::text($r['regular_source']??null,1000),'calculation_source'=>self::text($r['calculation_source']??null,1500),
            'timing_reason'=>self::text($r['timing_reason']??null,2000),'calculation_method'=>$method,'cap_cents'=>$cap,
            'fixed_cents'=>$fixed,'rate_bps'=>$bps,'unit_rate_cents'=>$rate,'eligible_quantity_hundredths'=>$units,
            'unit_label'=>$method==='unit'?self::text($r['unit_label']??null,40):null,
            'estimated_cents'=>$estimate,'status'=>$status,'awarded_cents'=>$awarded,'received_cents'=>$received,
            'application_ref'=>self::text($r['application_ref']??'',500,in_array($status,['applied','awarded','received','rejected'],true)),
            'decision_ref'=>self::text($r['decision_ref']??'',500,in_array($status,['awarded','received','rejected'],true)),
            'receipt_ref'=>self::text($r['receipt_ref']??'',500,$received>0)];
    }

    public static function validate(mixed $raw,array $d):array
    {
        if(!is_array($raw)||count($raw)>20)self::fail('Ongeldige subsidiebibliotheek.');
        $scenarios=array_column($d['scenarios'],null,'id');$measures=array_column($d['measures'],null,'id');$out=[];
        foreach($raw as $scenario=>$rows){
            if(!is_string($scenario)||$scenario==='basis'||!isset($scenarios[$scenario])||!is_array($rows)||count($rows)>50)self::fail('Onbekend alternatief scenario.');
            $refs=[];
            foreach($rows as $id=>$row){
                if(!is_string($id)||!isset($measures[$id]))self::fail('Onbekende gekoppelde maatregel.');
                $record=self::record($row);
                foreach(['application_ref','decision_ref','receipt_ref'] as $field){
                    if($record[$field]==='')continue;
                    $key=$field.':'.mb_strtolower($record[$field],'UTF-8');
                    if(isset($refs[$key]))self::fail('Een aanvraag, beschikking of ontvangstbewijs mag niet dubbel worden opgevoerd. Meerdere maatregelen per beschikking vereisen een afzonderlijke toerekening.');
                    $refs[$key]=true;
                }
                $out[$scenario][$id]=$record;
            }
        }
        return $out;
    }

    public static function save(array $d,array $raw):array
    {
        if(!OfficeMaintenanceDmjop::isDmjop($d))self::fail('Activeer eerst een DMJOP-profiel.');
        $scenario=$raw['scenario_id']??null;$id=$raw['measure_id']??null;
        if(!is_string($scenario)||$scenario==='basis'||!is_string($id)||!in_array($id,array_column($d['measures'],'id'),true))self::fail('Selecteer een bestaand alternatief scenario en maatregel.');
        $hash=OfficeMaintenanceDmjop::sourceHash($d,$scenario);
        if(($raw['source_hash']??null)!==$hash)self::fail('Het scenario is gewijzigd. Open de werkbank opnieuw.');
        $scheme=$raw['scheme']??null;$catalog=self::catalog();$entry=is_string($scheme)?($catalog[$scheme]??null):null;
        if($entry===null||$entry['type']==='advice')self::fail('Selecteer een uitvoeringsregeling. Advieskosten vallen buiten de onderhoudsraming.');
        $plan=OfficeMaintenancePlan::build($d,$scenario);
        $first=null;foreach($plan['occurrences'] as $o)if($o['measure_id']===$id&&($first===null||$o['year']<$first['year']))$first=$o;
        if($first===null)self::fail('De maatregel heeft geen geplande uitvoering.');
        $r=self::record(array_replace($raw,['source_hash'=>$hash,'name'=>$entry['name'],'type'=>$entry['type'],'catalog_revision'=>self::CATALOG_REVISION,
            'execution_year'=>$first['year'],'gross_cents'=>$first['total_cents'],'include_vat'=>$d['settings']['include_vat']]));
        if($r['reviewed_on']>date('Y-m-d'))self::fail('De bronpeildatum kan niet in de toekomst liggen.');
        if($r['status']==='potential'&&$r['deadline']<$r['reviewed_on'])self::fail('De aanvraagtermijn is al verstreken op de bronpeildatum.');
        $old=$d['dmjop_funding'][$scenario][$id]??null;
        if($old!==null&&in_array($old['status'],['applied','awarded','received'],true)&&$old['scheme']!==$r['scheme'])
            self::fail('Een bestaande aanvraag of beschikking eerst afhandelen voordat een andere regeling wordt gekozen.');
        $d['dmjop_funding'][$scenario][$id]=$r;
        return $d;
    }

    /** Only current evidence contributes, one first execution per registered measure.
     * Net of awarded grants is separate from conditional estimate and actual receipts.
     * A tax deduction is reported separately, never subtracted from capital needs.
     */
    public static function project(array $d,string $scenario):array
    {
        $rows=[];$names=array_column($d['measures'],'description','id');
        $tot=['gross_cents'=>0,'regular_cents'=>0,'extra_cents'=>0,'potential_cents'=>0,'applied_cents'=>0,'awarded_cents'=>0,'received_cents'=>0,
            'tax_estimated_deduction_cents'=>0,'tax_declared_deduction_cents'=>0,'net_awarded_cents'=>0,'net_conditional_cents'=>0,'net_extra_awarded_cents'=>0,
            'net_extra_conditional_cents'=>0,'assessed_count'=>0,'stale_count'=>0];
        $records=$d['dmjop_funding'][$scenario]??[];
        $hash=$records===[]?'':OfficeMaintenanceDmjop::sourceHash($d,$scenario);
        foreach($records as $id=>$r){
            $active=hash_equals($r['source_hash'],$hash);
            $rows[]=['measure_id'=>$id,'name'=>$names[$id],'current'=>$active,'evidence'=>$r,
                'review_due'=>(new \DateTimeImmutable($r['reviewed_on']))->modify('+90 days')->format('Y-m-d'),
                'future_rule_review'=>$r['execution_year']>$r['rule_year'],
                'deadline_before_execution'=>$r['deadline']<sprintf('%04d-01-01',$r['execution_year'])];
            if(!$active){$tot['stale_count']++;continue;}
            $tot['assessed_count']++;$tot['gross_cents']+=$r['gross_cents'];$tot['regular_cents']+=$r['regular_cents'];
            if($r['type']==='tax'){
                if(in_array($r['status'],['potential','applied'],true))$tot['tax_estimated_deduction_cents']+=$r['estimated_cents'];
                if($r['status']==='awarded')$tot['tax_declared_deduction_cents']+=$r['awarded_cents'];
                continue;
            }
            if($r['status']==='potential')$tot['potential_cents']+=$r['estimated_cents'];
            if($r['status']==='applied')$tot['applied_cents']+=$r['estimated_cents'];
            $tot['awarded_cents']+=$r['awarded_cents'];$tot['received_cents']+=$r['received_cents'];
        }
        $tot['extra_cents']=$tot['gross_cents']-$tot['regular_cents'];
        $tot['net_awarded_cents']=$tot['gross_cents']-$tot['awarded_cents'];
        $tot['net_conditional_cents']=$tot['net_awarded_cents']-$tot['potential_cents']-$tot['applied_cents'];
        $tot['net_extra_awarded_cents']=$tot['net_awarded_cents']-$tot['regular_cents'];
        $tot['net_extra_conditional_cents']=$tot['net_conditional_cents']-$tot['regular_cents'];
        return ['rows'=>$rows,'totals'=>$tot];
    }
}
