<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use InvalidArgumentException;

/** Explicit client planning rules. No default NEN-to-year translation. */
final class OfficeMaintenanceScheduleAdvice
{
    private static function fail(string $message): never {throw new InvalidArgumentException($message);}
    private static function integer(mixed $value,int $min,int $max):int
    {
        if(is_string($value)&&preg_match('/^(0|[1-9][0-9]*)$/D',$value))$value=filter_var($value,FILTER_VALIDATE_INT);
        if(!is_int($value)||$value<$min||$value>$max)self::fail('Ongeldig planjaar of termijn.');
        return $value;
    }
    private static function text(mixed $v,int $limit,bool $required=true):string
    {
        if(!is_string($v)||!mb_check_encoding($v,'UTF-8')||mb_strlen($v)>$limit||str_contains($v,"\0")||($required&&trim($v)===''))self::fail('Geef een geldige bron of motivatie voor het planjaar.');
        return trim($v);
    }
    public static function rules(mixed $raw):?array
    {
        if($raw===null)return null;
        if(!is_array($raw))self::fail('Ongeldige planjaarregels.');
        $allBlank=true;
        foreach(['condition'=>6,'ri'=>9,'pri'=>4] as $key=>$count){
            $values=$raw[$key]??null;
            if(!is_array($values)||!array_is_list($values)||count($values)!==$count)self::fail('Vul de volledige conditie-, RI- en PRI-termijnen in.');
            foreach($values as $v)if($v!==''&&$v!==null)$allBlank=false;
        }
        if($allBlank&&($raw['source']??'')==='')return null;
        $out=['source'=>self::text($raw['source']??null,500)];
        foreach(['condition'=>6,'ri'=>9,'pri'=>4] as $key=>$count){
            $out[$key]=[];
            foreach($raw[$key] as $value)$out[$key][]=self::integer($value,0,60);
        }
        return $out;
    }

    /** Refuse unknown condition, unassessed RI/PRI, stale policy or absent explicit rules. */
    public static function proposal(array $d,array $m):?array
    {
        $policy=$d['maintenance_policy']??null;
        if(!is_array($policy)||!isset($policy['profiles'][$policy['active']]['year_rules']))return null;
        $profile=$policy['profiles'][$policy['active']];$rules=$profile['year_rules'];
        $elements=array_column($d['elements'],null,'id');$defects=array_column($d['defects'],null,'id');
        $e=$elements[$m['element_id']]??null;$defect=$defects[$m['defect_id']??'']??null;
        $a=$defect['policy_assessment']??null;
        if(!is_array($e)||!($e['condition_verified']??false)||!is_int($e['condition_score']??null)||!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$e['inspection_date']??'')
            ||!is_array($a)||($a['profile_hash']??null)!==$policy['active']||!is_int($a['ri']??null)||!is_int($a['pri']??null))return null;
        $inspectionYear=(int)substr($e['inspection_date'],0,4);$start=$d['settings']['start_year'];
        $condition=$e['condition_score'];$ri=$a['ri'];$pri=$a['pri'];
        $offsets=[$rules['condition'][$condition-1],$rules['ri'][$ri-1],$rules['pri'][$pri-1]];
        $candidate=$inspectionYear+min($offsets);
        $limits=array_values(array_filter([$m['latest_year'],$defect['latest_year']??null],static fn($x)=>$x!==null));
        if($m['mandatory'])$limits[]=$m['first_year'];
        if($defect['risk']==='critical')$limits[]=$start;
        $latest=$limits===[]?null:min($limits);
        $year=max($start,min($candidate,$latest??$candidate));
        $evidence=['profile'=>$policy['active'],'inspection_date'=>$e['inspection_date'],'inspector'=>$e['inspector'],'norm_reference'=>$e['norm_reference'],
            'condition'=>$condition,'assessment'=>$a,'defect_id'=>$defect['id'],'risk'=>$defect['risk'],'defect_latest'=>$defect['latest_year']??null,
            'measure_latest'=>$m['latest_year'],'mandatory'=>$m['mandatory'],'start_year'=>$start,'description'=>$m['description'],'element_id'=>$m['element_id']];
        if($m['mandatory'])$evidence['mandatory_year']=$m['first_year'];
        return ['source_hash'=>hash('sha256',json_encode($evidence,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)),
            'profile_hash'=>$policy['active'],'inspection_year'=>$inspectionYear,'condition'=>$condition,'ri'=>$ri,'pri'=>$pri,'offsets'=>$offsets,
            'candidate_year'=>$candidate,'latest_year'=>$latest,'advised_year'=>$year,'source'=>$rules['source'],
            'explanation'=>'Inspectie '.$inspectionYear.': conditie '.$condition.' ('.$offsets[0].' jaar), RI '.$ri.' ('.$offsets[1].' jaar), PRI '.$pri.' ('.$offsets[2].' jaar). Kortste beleidstermijn leidt tot '.$candidate.'. '.($latest===null?'Geen afzonderlijke technische uiterste termijn vastgelegd.':'Technische grens '.$latest.'.').' Adviesjaar '.$year.'.'.($latest!==null&&$latest<$start?' Termijn verstreken: direct deskundig beoordelen.':'').($defect['risk']==='critical'?' Kritiek risico: direct beoordelen en zo nodig veiligstellen.':'')];
    }
    public static function recorded(mixed $raw):array
    {
        if(!is_array($raw))self::fail('Ongeldige vastlegging van planjaaradvies.');
        $hash=$raw['source_hash']??null;$profile=$raw['profile_hash']??null;
        foreach([$hash,$profile] as $v)if(!is_string($v)||!preg_match('/^[a-f0-9]{64}$/D',$v))self::fail('Ongeldige adviesbron.');
        $offsets=$raw['offsets']??null;
        if(!is_array($offsets)||!array_is_list($offsets)||count($offsets)!==3)self::fail('Adviesgrondslag ontbreekt.');
        $out=['source_hash'=>$hash,'profile_hash'=>$profile,'inspection_year'=>self::integer($raw['inspection_year']??null,1900,2260),
            'condition'=>self::integer($raw['condition']??null,1,6),'ri'=>self::integer($raw['ri']??null,1,9),'pri'=>self::integer($raw['pri']??null,1,4),
            'offsets'=>array_map(static fn($v)=>self::integer($v,0,60),$offsets),'candidate_year'=>self::integer($raw['candidate_year']??null,1900,2320),
            'latest_year'=>($raw['latest_year']??null)===null?null:self::integer($raw['latest_year'],1900,2260),'advised_year'=>self::integer($raw['advised_year']??null,1900,2260),
            'source'=>self::text($raw['source']??null,500),'explanation'=>self::text($raw['explanation']??null,2000)];
        $out['accepted_year']=self::integer($raw['accepted_year']??null,1900,2260);
        $out['reason']=self::text($raw['reason']??'',2000,$out['accepted_year']!==$out['advised_year']);
        if($out['latest_year']!==null&&$out['accepted_year']>max($out['advised_year'],$out['latest_year']))self::fail('Het gekozen jaar overschrijdt de technische grens.');
        return $out;
    }
    public static function accept(array $d,array $raw):array
    {
        $id=$raw['measure_id']??null;
        foreach($d['measures'] as &$m)if($m['id']===$id){
            $p=self::proposal($d,$m);
            if($p===null||($raw['source_hash']??null)!==$p['source_hash'])self::fail('De adviesgrondslag ontbreekt of is gewijzigd. Open de planning opnieuw.');
            $year=self::integer($raw['accepted_year']??null,$d['settings']['start_year'],2260);
            // Without a separately confirmed deadline do not authorize a later year.
            if($year>max($d['settings']['start_year'],$p['latest_year']??$p['advised_year']))self::fail('Het gekozen planjaar overschrijdt de technische grens.');
            $reason=self::text($raw['reason']??'',2000,$year!==$p['advised_year']);
            $m['first_year']=$year;
            // Keep the accepted evidence valid for a protected measure's new first-year bound.
            if($m['mandatory'])$p=self::proposal($d,$m)??$p;
            $m['year_advice']=self::recorded($p+['accepted_year'=>$year,'reason'=>$reason]);
            unset($m);
            return $d;
        }
        unset($m);self::fail('Maatregel niet gevonden.');
    }
    public static function current(array $d,array $m):bool
    {
        $a=$m['year_advice']??null;$p=self::proposal($d,$m);
        return is_array($a)&&$p!==null&&$a['accepted_year']===$m['first_year']&&hash_equals($a['source_hash'],$p['source_hash']);
    }
}
