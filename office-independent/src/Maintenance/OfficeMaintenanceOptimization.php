<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use InvalidArgumentException;

/** One explicitly costed execution cluster per alternative scenario.
 * Savings are exact integer cents on the raw price-year basis, applied only once.
 */
final class OfficeMaintenanceOptimization
{
    private const MAX=1000000000000;
    private static function fail(string $message):never{throw new InvalidArgumentException($message);}
    private static function int(mixed $v,int $min=0,int $max=self::MAX):int
    {
        if(is_string($v)&&preg_match('/^(0|[1-9][0-9]*)$/D',$v))$v=filter_var($v,FILTER_VALIDATE_INT);
        if(!is_int($v)||$v<$min||$v>$max)self::fail('Ongeldige clusterwaarde.');
        return $v;
    }
    private static function text(mixed $v,int $limit):string
    {
        if(!is_string($v)||trim($v)===''||!mb_check_encoding($v,'UTF-8')||mb_strlen($v)>$limit||str_contains($v,"\0"))self::fail('Vul de clusternaam, kostenbron en technische afweging in.');
        return trim($v);
    }
    public static function hash(array $d,array $ids):string
    {
        sort($ids,SORT_STRING);$measures=array_column($d['measures'],null,'id');$elements=array_column($d['elements'],null,'id');$defects=array_column($d['defects'],null,'id');
        $rows=[];foreach($ids as $id){$m=$measures[$id]??null;$rows[]=[$m,$elements[$m['element_id']??'']??null,$defects[$m['defect_id']??'']??null];}
        $basis=array_column($d['scenarios'],null,'id')['basis']??null;
        // The entire relevant source state, not the user-submitted fingerprint.
        return hash('sha256',json_encode([$rows,$basis,$d['cost_factors'],$d['maintenance_policy']['active']??null,
            $d['settings']['start_year'],$d['settings']['horizon'],$d['settings']['price_year']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }
    private static function pureBasis(array $d):bool
    {
        $b=array_column($d['scenarios'],null,'id')['basis']??null;
        if($b===null||$b['mode']!=='basis'||$b['year_shift']!==0)return false;
        foreach($b['measure_overrides'] as $o)if(!$o['enabled']||$o['year']!==null||$o['cost_factor_bps']!==10000)return false;
        foreach($d['cost_factors'] as $f)if($f['enabled']&&$f['scope']==='scenario'&&$f['target_id']==='basis')return false;
        return true;
    }
    /** Allocate each common cost separately, preserving every cent and each row's upper limit. */
    private static function distribute(array $separate,int $combined):array
    {
        $total=array_sum($separate);
        if($combined>$total)self::fail('Gecombineerde kosten mogen niet hoger zijn dan de afzonderlijke kosten.');
        $left=$combined;$capacity=$total;$out=[];
        foreach($separate as $id=>$v){
            $share=$capacity===0?0:($capacity===$v?$left:(int)floor($left*($v/$capacity)));
            $share=max(0,min($v,$left,max($left-($capacity-$v),$share)));
            $out[$id]=$share;$left-=$share;$capacity-=$v;
        }
        if($left!==0)self::fail('De kostentoerekening sluit niet.');
        return $out;
    }
    /** Canonical persisted proposal. Arithmetic is reconstructed, not accepted from browser. */
    public static function validate(mixed $raw):array
    {
        if(!is_array($raw)||!is_string($raw['source_hash']??null)||!preg_match('/^[a-f0-9]{64}$/D',$raw['source_hash']))self::fail('Ongeldige clusterbron.');
        $rows=$raw['members']??null;
        if(!is_array($rows)||!array_is_list($rows)||count($rows)<2||count($rows)>20)self::fail('Een cluster bevat 2 tot 20 verschillende maatregelen.');
        $out=['name'=>self::text($raw['name']??null,150),'source_hash'=>$raw['source_hash'],'year'=>self::int($raw['year']??null,1900,2260),
            'price_year'=>self::int($raw['price_year']??null,1900,2260),'source'=>self::text($raw['source']??null,500),
            'reason'=>self::text($raw['reason']??null,2000),'cycle_reason'=>self::text($raw['cycle_reason']??null,2000),
            'combined_scaffold_cents'=>self::int($raw['combined_scaffold_cents']??null),'combined_site_cents'=>self::int($raw['combined_site_cents']??null),'members'=>[]];
        $scaffold=[];$site=[];
        foreach($rows as $m){
            if(!is_array($m)||!is_string($id=$m['measure_id']??null)||!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D',$id)||isset($scaffold[$id]))self::fail('Dubbele of ongeldige maatregel in cluster.');
            $scaffold[$id]=self::int($m['scaffold_cents']??null);$site[$id]=self::int($m['site_cents']??null);
            $base=self::int($m['base_cents']??null,1);if($scaffold[$id]+$site[$id]>$base)self::fail('Gedeelde kosten moeten aantoonbaar in de oorspronkelijke raming passen.');
            $out['members'][]=['measure_id'=>$id,'base_cents'=>$base,'basis_year'=>self::int($m['basis_year']??null,1900,2260),
                'scaffold_cents'=>$scaffold[$id],'site_cents'=>$site[$id]];
        }
        $a=self::distribute($scaffold,$out['combined_scaffold_cents']);$b=self::distribute($site,$out['combined_site_cents']);
        $saving=0;foreach($out['members'] as &$m){$id=$m['measure_id'];$m['combined_scaffold_cents']=$a[$id];$m['combined_site_cents']=$b[$id];
            $m['saving_cents']=$m['scaffold_cents']+$m['site_cents']-$a[$id]-$b[$id];$saving+=$m['saving_cents'];}
        unset($m);
        if($saving<=0)self::fail('Er is geen directe besparing op de ingevoerde gedeelde kosten.');
        $out['saving_cents']=$saving;
        return $out;
    }
    public static function create(array $d,array $raw):array
    {
        if(!self::pureBasis($d))self::fail('Herstel eerst het technische basisscenario: geen jaarverschuiving, uitsluiting of scenariofactor.');
        $start=$d['settings']['start_year'];$end=$start+$d['settings']['horizon']-1;
        $year=self::int($raw['year']??null,$start,$end);
        $measures=array_column($d['measures'],null,'id');$elements=array_column($d['elements'],null,'id');$defects=array_column($d['defects'],null,'id');
        $rows=[];$ids=[];$zone=null;
        if(!is_array($raw['members']??null)||count($raw['members'])>20)self::fail('Ongeldige clusterselectie.');
        foreach($raw['members'] as $row){
            if(!is_array($row))self::fail('Ongeldige clusterregel.');
            $id=$row['measure_id']??'';
            if($id==='')continue;
            if(!is_string($id)||isset($ids[$id])||!isset($measures[$id]))self::fail('Kies verschillende maatregelen uit dit gebouw.');
            $ids[$id]=true;$m=$measures[$id];$e=$elements[$m['element_id']];$defect=$defects[$m['defect_id']??'']??null;
            $location=$e['zone_id']!==null?'zone:'.$e['zone_id']:'name:'.trim($e['zone']);
            if($location==='name:'||($zone!==null&&$zone!==$location))self::fail('Selecteer maatregelen binnen dezelfde vastgelegde uitvoeringszone.');
            $zone=$location;
            if($m['source']===''||!($e['condition_verified']??false))self::fail('Iedere geclusterde maatregel vereist een ramingsbron en bevestigde conditie.');
            $risk=$defect['risk']??'low';
            if($risk==='critical')self::fail('Kritieke risico’s eerst afzonderlijk beoordelen en veiligstellen.');
            $latest=min(array_filter([$m['latest_year'],$defect['latest_year']??null],static fn($v)=>$v!==null)?:[$m['first_year']]);
            if($m['mandatory'])$latest=min($latest,$m['first_year']);
            $basisYear=max($start,min($m['first_year'],$latest));
            if($basisYear>$end||$m['first_year']<$start||$latest<$start||$year>$latest)self::fail('Clustering overschrijdt de technische grens of gebruikt een achterstallige maatregel.');
            $rows[]=['measure_id'=>$id,'basis_year'=>$basisYear,'base_cents'=>(int)round($m['quantity']*$m['unit_cost_cents'],0,PHP_ROUND_HALF_UP),
                'scaffold_cents'=>OfficeMaintenanceActions::hundredths($row['scaffold_euros']??null),
                'site_cents'=>OfficeMaintenanceActions::hundredths($row['site_euros']??null)];
        }
        return self::validate(['name'=>$raw['name']??null,'year'=>$year,'price_year'=>$d['settings']['price_year'],'source'=>$raw['source']??null,
            'source_hash'=>self::hash($d,array_keys($ids)),'reason'=>$raw['reason']??null,'cycle_reason'=>$raw['cycle_reason']??null,
            'combined_scaffold_cents'=>OfficeMaintenanceActions::hundredths($raw['combined_scaffold_euros']??null),
            'combined_site_cents'=>OfficeMaintenanceActions::hundredths($raw['combined_site_euros']??null),'members'=>$rows]);
    }
    /** Read-only opportunities: same known zone and first years within two years.
     * Always bring forward to earliest basis year, never infer savings or auto-accept.
     */
    public static function candidates(array $d):array
    {
        if(!self::pureBasis($d))return [];
        $start=$d['settings']['start_year'];$end=$start+$d['settings']['horizon']-1;
        $elements=array_column($d['elements'],null,'id');$defects=array_column($d['defects'],null,'id');$zones=[];
        foreach($d['measures'] as $m){
            $e=$elements[$m['element_id']];$defect=$defects[$m['defect_id']??'']??null;
            $location=$e['zone_id']!==null?'zone:'.$e['zone_id']:'name:'.trim($e['zone']);
            if($location==='name:'||!$e['condition_verified']||$m['source']===''||$m['unit_cost_cents']<=0||$m['first_year']<$start||($defect['risk']??'low')==='critical')continue;
            $latest=min(array_filter([$m['latest_year'],$defect['latest_year']??null],static fn($v)=>$v!==null)?:[$m['first_year']]);
            if($m['mandatory'])$latest=min($latest,$m['first_year']);
            $year=min($m['first_year'],$latest);
            if($year<$start||$year>$end)continue;
            $zones[$location][]=['id'=>$m['id'],'description'=>$m['description'],'zone'=>$e['zone']!==''?$e['zone']:$location,'year'=>$year];
        }
        $out=[];
        foreach($zones as $rows){
            usort($rows,static fn($a,$b)=>[$a['year'],$a['id']]<=>[$b['year'],$b['id']]);
            while(count($rows)>=2){
                $first=array_shift($rows);$group=[$first];
                while($rows!==[]&&count($group)<6&&$rows[0]['year']<=$first['year']+2)$group[]=array_shift($rows);
                if(count($group)<2)continue;
                $ids=array_column($group,'id');
                $out[]=['id'=>substr(hash('sha256',implode('|',$ids)),0,24),'zone'=>$first['zone'],'year'=>$first['year'],'members'=>$group,'measure_ids'=>$ids];
                if(count($out)>=100)return $out;
            }
        }
        return $out;
    }

    public static function active(array $d,array $scenario):bool
    {
        $o=$scenario['optimization']??null;
        if(!is_array($o)||$scenario['id']==='basis'||$scenario['mode']!=='custom'||$scenario['year_shift']!==0||$scenario['annual_budget_cents']!==0||!self::pureBasis($d))return false;
        foreach($scenario['measure_overrides'] as $r)if(!$r['enabled']||$r['year']!==null||$r['cost_factor_bps']!==10000)return false;
        foreach($d['cost_factors'] as $f)if($f['enabled']&&$f['scope']==='scenario'&&$f['target_id']===$scenario['id'])return false;
        return hash_equals($o['source_hash'],self::hash($d,array_column($o['members'],'measure_id')));
    }
}
