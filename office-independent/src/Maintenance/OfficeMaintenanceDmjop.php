<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use InvalidArgumentException;

/** DMJOP evidence. A combined energy model is supplied by a professional;
 * individual savings percentages are never summed or inferred.
 * Financial depreciation is independent of reserve and maintenance costs.
 */
final class OfficeMaintenanceDmjop
{
    private static function integer(mixed $value,int $min,int $max):int
    {
        if(is_string($value)&&preg_match('/^(0|[1-9][0-9]*)$/D',$value))$value=filter_var($value,FILTER_VALIDATE_INT);
        if(!is_int($value)||$value<$min||$value>$max)throw new InvalidArgumentException('Ongeldige DMJOP-rekenwaarde.');
        return $value;
    }

    private static function text(mixed $value,int $max):string
    {
        if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||str_contains($value,"\0")||trim($value)===''||mb_strlen($value)>$max)
            throw new InvalidArgumentException('Leg de energiebron en berekeningsgrondslag vast.');
        return trim($value);
    }

    public static function isDmjop(array $d):bool
    {
        $p=$d['maintenance_policy']??[];
        return ($p['profiles'][$p['active']??'']['plan_type']??null)==='dmjop';
    }

    /** Source fingerprint excludes the energy record itself. Any material
     * change invalidates the previously assessed scenario, not the history.
     */
    public static function sourceHash(array $d,string $scenarioId):string
    {
        $scenarios=array_column($d['scenarios'],null,'id');
        $scenario=$scenarios[$scenarioId]??null;
        if($scenario===null)throw new InvalidArgumentException('Onbekend DMJOP-scenario.');
        $source=[$d['settings'],$d['elements'],$d['defects'],$d['measures'],
            $d['cost_factors'],$d['maintenance_policy']['active']??null,$scenario];
        // Optimization eligibility and savings depend on the technical basis,
        // not only the selected alternative. Bind that live dependency even
        // when a stored cluster has already become inactive. Older cluster
        // evidence deliberately requires re-review; ordinary hashes stay intact.
        if(is_array($scenario['optimization']??null))$source[]=['cluster_basis'=>$scenarios['basis']??null];
        return hash('sha256',json_encode($source,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }

    public static function energy(mixed $raw):array
    {
        if(!is_array($raw))throw new InvalidArgumentException('Ongeldige energieregistratie.');
        $hash=$raw['source_hash']??null;
        if(!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash))throw new InvalidArgumentException('Energiegrondslag ontbreekt.');
        $baselineYear=self::integer($raw['baseline_year']??null,1900,2260);
        $year=self::integer($raw['model_year']??null,$baselineYear,2260);
        $baseline=self::integer($raw['baseline_kwh']??null,1,1000000000);
        $model=self::integer($raw['modeled_kwh']??null,0,1000000000);
        return ['source_hash'=>$hash,'baseline_year'=>$baselineYear,'model_year'=>$year,'baseline_kwh'=>$baseline,'modeled_kwh'=>$model,
            'baseline_source'=>self::text($raw['baseline_source']??null,500),
            'model_source'=>self::text($raw['model_source']??null,500),
            'method'=>self::text($raw['method']??null,2000),
            'boundary'=>self::text($raw['boundary']??null,500),
            'interaction'=>self::text($raw['interaction']??null,2000),
            'uncertainty_bps'=>self::integer($raw['uncertainty_bps']??null,0,10000)];
    }

    /** One source-backed combined result per scenario in this first version. */
    public static function validate(mixed $raw,array $d):array
    {
        if(!is_array($raw)||count($raw)>20)throw new InvalidArgumentException('Ongeldige energiebibliotheek.');
        $known=array_column($d['scenarios'],null,'id');$out=[];
        foreach($raw as $id=>$row){
            if(!is_string($id)||$id==='basis'||!isset($known[$id]))throw new InvalidArgumentException('Energiebeoordeling vereist een bestaand alternatief scenario.');
            $out[$id]=self::energy($row);
        }
        return $out;
    }

    public static function save(array $d,array $raw):array
    {
        if(!self::isDmjop($d))throw new InvalidArgumentException('Activeer eerst een DMJOP-beleidsprofiel.');
        $id=$raw['scenario_id']??null;
        if(!is_string($id)||$id==='basis')throw new InvalidArgumentException('Selecteer een alternatief DMJOP-scenario.');
        $hash=self::sourceHash($d,$id);
        if(($raw['source_hash']??null)!==$hash)throw new InvalidArgumentException('Het scenario is gewijzigd. Open de werkbank opnieuw.');
        $e=self::energy($raw);
        $start=$d['settings']['start_year'];$end=$start+$d['settings']['horizon']-1;
        if($e['model_year']<$start||$e['model_year']>$end)throw new InvalidArgumentException('Modeljaar valt buiten de planhorizon.');
        $d['dmjop_energy'][$id]=$e;
        return $d;
    }

    /** Scope is whole building, same annual energy boundary for both values.
     * Negative savings (increased consumption) are deliberately retained.
     */
    public static function projection(array $d,string $scenarioId):?array
    {
        if(!self::isDmjop($d))return null;
        $e=$d['dmjop_energy'][$scenarioId]??null;
        if($e===null)return null;
        $e=self::energy($e);
        if(!hash_equals($e['source_hash'],self::sourceHash($d,$scenarioId)))return ['status'=>'stale','evidence'=>$e,'saving_percent'=>null,'remaining_percent'=>null];
        $remaining=100.0*$e['modeled_kwh']/$e['baseline_kwh'];
        return ['status'=>'assessed','evidence'=>$e,'saving_percent'=>round(100.0-$remaining,2),
            'remaining_percent'=>round($remaining,2),'uncertainty_percentage_points'=>$e['uncertainty_bps']/100];
    }

    /** Separate scenario-specific asset register. Never a second expense in MJOP. */
    public static function assets(mixed $raw,array $d):array
    {
        if(!is_array($raw)||count($raw)>20)throw new InvalidArgumentException('Ongeldige afschrijvingsregistratie.');
        $scenarios=array_column($d['scenarios'],null,'id');
        $measures=array_column($d['measures'],null,'id');
        $out=[];
        foreach($raw as $scenario=>$assets){
            if(!is_string($scenario)||$scenario==='basis'||!isset($scenarios[$scenario])||!is_array($assets)||count($assets)>50)
                throw new InvalidArgumentException('Kies een bestaand alternatief scenario.');
            foreach($assets as $id=>$row){
                if(!is_string($id)||!isset($measures[$id])||!is_array($row)||!is_string($row['source_hash']??null)||!preg_match('/^[a-f0-9]{64}$/D',$row['source_hash']))
                    throw new InvalidArgumentException('Ongeldige gekoppelde investering of bron.');
                $record=self::depreciation($row);
                unset($record['years'],$record['depreciable_cents']);
                $out[$scenario][$id]=$record+['source_hash'=>$row['source_hash']];
            }
        }
        return $out;
    }

    public static function saveAsset(array $d,array $raw):array
    {
        if(!self::isDmjop($d))throw new InvalidArgumentException('Activeer eerst een DMJOP-beleidsprofiel.');
        $scenario=$raw['scenario_id']??null;$id=$raw['measure_id']??null;
        if(!is_string($scenario)||$scenario==='basis'||!is_string($id)||!in_array($id,array_column($d['measures'],'id'),true))
            throw new InvalidArgumentException('Selecteer een bestaande investering en alternatief scenario.');
        $hash=self::sourceHash($d,$scenario);
        if(($raw['source_hash']??null)!==$hash)throw new InvalidArgumentException('Het scenario is gewijzigd. Open de werkbank opnieuw.');
        $plan=OfficeMaintenancePlan::build($d,$scenario);
        $first=null;foreach($plan['occurrences'] as $row)if($row['measure_id']===$id)$first=min($first??$row['year'],$row['year']);
        $record=self::depreciation($raw);
        if($first===null||$record['start_year']!==$first)throw new InvalidArgumentException('Afschrijving begint in het eerste geplande uitvoeringsjaar van deze maatregel.');
        unset($record['years'],$record['depreciable_cents']);
        $d['dmjop_assets'][$scenario][$id]=$record+['source_hash'=>$hash];
        return $d;
    }

    public static function scenarioData(array $d,string $scenario):?array
    {
        if(!self::isDmjop($d))return null;
        $energy=self::projection($d,$scenario);
        $assets=[];$names=array_column($d['measures'],'description','id');
        foreach($d['dmjop_assets'][$scenario]??[] as $id=>$record){
            $active=hash_equals($record['source_hash'],self::sourceHash($d,$scenario));
            $assets[]=['measure_id'=>$id,'name'=>$names[$id],'status'=>$active?'assessed':'stale','evidence'=>$record,
                'schedule'=>$active?self::depreciation($record):null];
        }
        return ['energy'=>$energy,'assets'=>$assets,'funding'=>OfficeMaintenanceSubsidies::project($d,$scenario)];
    }

    /** Full-year, straight-line policy, explicitly selected by the client.
     * Acquisition and residual values are integer cents. No assumed asset value,
     * no automatic subsidy offset and no effect on cashflow or reserve.
     */
    public static function depreciation(mixed $raw):array
    {
        if(!is_array($raw)||($raw['method']??null)!=='straight_line')throw new InvalidArgumentException('Kies een ondersteunde afschrijvingsmethode.');
        $cost=self::integer($raw['acquisition_cents']??null,0,1000000000000);
        $residual=self::integer($raw['residual_cents']??null,0,$cost);
        $start=self::integer($raw['start_year']??null,1900,2200);
        $life=self::integer($raw['economic_life_years']??null,1,100);
        $technical=self::integer($raw['technical_life_years']??null,1,100);
        $source=self::text($raw['source']??null,500);
        $base=$cost-$residual;$years=[];$opening=$cost;
        for($i=0;$i<$life;$i++){
            $cumulative=intdiv($base*($i+1),$life);
            $previous=intdiv($base*$i,$life);
            $charge=$cumulative-$previous;
            $years[]=['year'=>$start+$i,'opening_cents'=>$opening,'depreciation_cents'=>$charge,'closing_cents'=>$opening-$charge];
            $opening-=$charge;
        }
        return ['method'=>'straight_line','source'=>$source,'acquisition_cents'=>$cost,'residual_cents'=>$residual,
            'economic_life_years'=>$life,'technical_life_years'=>$technical,'start_year'=>$start,
            'depreciable_cents'=>$base,'years'=>$years];
    }
}
