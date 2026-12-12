<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;

/**
 * Read-only price analysis of the current canonical calculation.
 * A register average is NOT a committed project scope. Individual prices are
 * an explicit apportionment of existing selected recipe costs, not new prices.
 * Shared costs and global commercial corrections remain separate.
 */
final class OfficeCalcDwellingPriceSummary
{
    private static function decimal(mixed $value):string
    {
        if(!is_string($value)||!preg_match('/^[0-9]{1,14}(?:\.[0-9]{1,8})?$/D',$value))
            throw new DomainException('Ongeldige canonieke bedrag- of hoeveelheidsgrondslag.');
        return bcadd($value,'0',8);
    }

    private static function units(string $value):string{return bcmul(self::decimal($value),'100000000',0);}
    private static function cents(string $value):string{return bcadd(bcmul(self::decimal($value),'100',8),'0.5',0);}

    /** Integer largest remainder, stable dwelling ID order; no float or second price calculation. */
    private static function allocate(string $amount,array $weights):array
    {
        if(!preg_match('/^[0-9]+$/D',$amount))throw new DomainException('Ongeldig te verdelen bedrag.');
        $total='0';$integer=[];$out=[];$remainders=[];
        foreach($weights as $key=>$weight){
            $integer[$key]=self::units($weight);$total=bcadd($total,$integer[$key],0);$out[$key]='0';
        }
        if(bccomp($amount,'0',0)===0)return $out;
        if(bccomp($total,'0',0)===0)throw new DomainException('Bedrag zonder verdeelgrondslag.');
        $used='0';
        foreach($integer as $key=>$weight){
            $numerator=bcmul($amount,$weight,0);$out[$key]=bcdiv($numerator,$total,0);
            $remainders[$key]=bcsub($numerator,bcmul($out[$key],$total,0),0);
            $used=bcadd($used,$out[$key],0);
        }
        $keys=array_keys($integer);
        usort($keys,static fn($a,$b):int=>bccomp($remainders[$b],$remainders[$a],0)?:strnatcmp((string)$a,(string)$b));
        $left=bcsub($amount,$used,0);
        if(bccomp($left,'0',0)<0||bccomp($left,(string)count($keys),0)>0)throw new DomainException('Verdeelverschil buiten bereik.');
        for($i=0;$i<(int)$left;$i++)$out[$keys[$i]]=bcadd($out[$keys[$i]],'1',0);
        return $out;
    }

    /** Source choices are freshly obtained through OfficeCalcDwellingSource. */
    private static function recipeShares(array $group,array $rows,array $types,callable $choices):array
    {
        $application=$group['dwelling_application']??null;
        $source=$group['source']??null;
        if(!is_array($application)||!is_array($source)||($group['requires_recalculation']??true)
            ||($application['mode']??null)!=='selection'||!is_array($application['objects']??null)||$application['objects']===[]
            ||!is_array($group['dwelling_breakdown']['required_quantities']??null))
            throw new DomainException('Geen actuele concrete woningtoepassing.');
        $building=$application['building_id']??null;$type=$application['housing_type_id']??null;$element=$application['element_id']??null;
        if(!is_int($building)||!is_int($type)||!is_int($element)||min($building,$type,$element)<1
            ||$building!==($source['building_id']??null)||$type!==($source['housing_type_id']??null)
            ||$element!==($source['id']??null)||($application['element_revision']??null)!==($source['revision']??null)
            ||!isset($types[$building.':'.$type]))
            throw new DomainException('Woningtypebron ontbreekt.');
        $current=$choices($element);
        if(!is_array($current)||($current['building_id']??null)!==$building||($current['housing_type_id']??null)!==$type
            ||($current['element_revision']??null)!==$application['element_revision']
            ||!is_string($current['source_hash']??null)||!is_string($application['source_hash']??null)
            ||!hash_equals($current['source_hash'],$application['source_hash']))
            throw new DomainException('Woningbron is gewijzigd.');
        $currentHomes=array_column($current['dwellings']??[],null,'id');
        $homes=[];$weights=[];
        foreach($application['objects'] as $id=>$object){
            if(!is_int($id)||$id<1||($object['dwelling_id']??null)!==$id||!isset($currentHomes[$id])
                ||($object['dwelling_revision']??null)!==$currentHomes[$id]['revision']
                ||($object['dwelling_code']??null)!==$currentHomes[$id]['code'])
                throw new DomainException('Geselecteerde woning is gewijzigd.');
            $homes[$id]=['id'=>$id,'code'=>$currentHomes[$id]['code'],'building_id'=>$building,'housing_type_id'=>$type,
                'type_key'=>$building.':'.$type,'direct_exact'=>'0.00000000'];
            $weights[$id]='0.00000000';
        }
        $formulas=array_column($group['lines']??[],null,'key');$sum='0.00000000';$covered=[];
        foreach($group['canonical_lines']??[] as $line){
            if(($line['included']??false)!==true)continue;
            $id=$line['line_id']??null;$prefix='rcp-'.$group['instance_id'].'-';
            if(!is_string($id)||!str_starts_with($id,$prefix)||isset($covered[$id])||($rows[$id]??null)!==$line
                ||($line['rule_type']??null)!=='normal'||($line['actual_quantity']??null)!==null
                ||($line['source_building_id']??null)!==$building||($line['building_element_id']??null)!==$element
                ||($line['building_element_revision']??null)!==$source['revision'])
                throw new DomainException('Receptregel sluit niet aan op de actuele financiële bron.');
            $key=substr($id,strlen($prefix));$formula=$formulas[$key]??null;
            $required=$group['dwelling_breakdown']['required_quantities'][$key]??null;
            if(!is_array($formula)||!is_array($required)||array_diff_key($required,$homes)!==[]||array_diff_key($homes,$required)!==[]
                ||($formula['requires_recalculation']??true)
                ||bccomp(self::decimal($formula['formula_canonical_quantity']??null),self::decimal($line['effective_quantity']??null),8)!==0)
                throw new DomainException('Receptverdeling wijkt af van de vastgelegde hoeveelheid.');
            $requiredTotal='0.00000000';
            foreach($required as $q)$requiredTotal=bcadd($requiredTotal,self::decimal($q),8);
            if(bccomp($requiredTotal,self::decimal($formula['required_quantity']??null),8)!==0)
                throw new DomainException('Netto woninghoeveelheden sluiten niet aan op de materiaal-/arbeidsbasis.');
            $cost=self::decimal($line['direct_total']??null);
            // Shared purchase rounding/loss remains part of the one canonical
            // line amount; apportion using the established required quantities.
            $allocation=self::allocate(self::units($cost),$required);
            foreach($allocation as $homeId=>$amount)$weights[$homeId]=bcadd($weights[$homeId],bcdiv($amount,'100000000',8),8);
            $sum=bcadd($sum,$cost,8);$covered[$id]=true;
        }
        if($covered===[]||bccomp($sum,self::decimal($group['direct_cost']??null),8)!==0)
            throw new DomainException('Receptkosten sluiten niet aan.');
        foreach($weights as $id=>$amount)$homes[$id]['direct_exact']=$amount;
        return ['homes'=>$homes,'weights'=>$weights,'direct'=>$sum,'covered'=>$covered];
    }

    public static function build(array $lines,array $recipes,?array $source,?array $commercial,string $canonicalTotal,callable $choices):array
    {
        $total=self::decimal($canonicalTotal);$rows=[];$check='0.00000000';
        foreach($lines as $line){
            if(($line['included']??false)!==true)continue;
            $id=$line['line_id']??null;
            if(!is_string($id)||$id===''||isset($rows[$id]))throw new DomainException('Dubbele canonieke regelidentiteit.');
            $rows[$id]=$line;$check=bcadd($check,self::decimal($line['direct_total']??null),8);
        }
        if(bccomp($check,$total,8)!==0)throw new DomainException('Woningoverzicht sluit niet aan op calculatietotaal.');
        $types=[];$registered=0;$registerComplete=is_array($source)&&($source['buildings']??[])!==[];$seenHomes=[];$seenBuildings=[];
        foreach($source['buildings']??[] as $building){
            $id=$building['building_id'];
            if(!is_int($id)||$id<1||isset($seenBuildings[$id]))throw new DomainException('Dubbele gebouwbron.');
            $seenBuildings[$id]=true;
            foreach($building['housing_types']??[] as $type){
                $key=$id.':'.$type['id'];
                if(isset($types[$key]))throw new DomainException('Dubbele woningtypebron.');
                $types[$key]=['building'=>$building['name'],'type'=>$type['code'].' · '.$type['name']];
            }
            if(($building['count_status']??null)!=='verified'||!is_int($building['concrete_dwelling_count']??null)
                ||$building['concrete_dwelling_count']!==count($building['dwellings']??[])){$registerComplete=false;continue;}
            foreach($building['dwellings'] as $home){
                if(!is_int($home['id']??null)||isset($seenHomes[$home['id']]))throw new DomainException('Dubbele woningbron.');
                $seenHomes[$home['id']]=true;$registered++;
            }
        }
        $registeredCount=$registerComplete&&$registered>0?$registered:null;
        $directCents=self::cents($total);$saleCents=null;
        if($commercial!==null){
            $totals=$commercial['totals']??[];
            if(bccomp(self::decimal($commercial['direct_decimal']??null),$total,8)!==0
                ||!is_int($totals['direct_cents']??null)||bccomp((string)$totals['direct_cents'],$directCents,0)!==0
                ||!is_int($totals['sale_cents']??null)||$totals['sale_cents']<0||!is_int($totals['commercial_adjustment_cents']??null))
                throw new DomainException('Commerciële grondslag wijkt af.');
            $saleCents=(string)$totals['sale_cents'];$saleCheck=(string)$totals['commercial_adjustment_cents'];$directCheck='0';
            foreach(array_merge(array_values($commercial['recipes']??[]),array_values($commercial['non_recipe_lines']??[])) as $group){
                if(!is_int($group['sale_cents']??null)||$group['sale_cents']<0||!is_int($group['direct_cents']??null)||$group['direct_cents']<0)
                    throw new DomainException('Ongeldige commerciële groepsbron.');
                $saleCheck=bcadd($saleCheck,(string)$group['sale_cents'],0);$directCheck=bcadd($directCheck,(string)$group['direct_cents'],0);
            }
            if(bccomp($saleCheck,$saleCents,0)!==0||bccomp($directCheck,$directCents,0)!==0)
                throw new DomainException('Commerciële groepen sluiten niet aan.');
        }
        $homes=[];$covered=[];$seenRecipes=[];$unassignedRecipes=0;$assignedExact='0.00000000';
        foreach($recipes as $recipe){
            $instance=$recipe['instance_id']??null;
            if(!is_string($instance)||isset($seenRecipes[$instance]))throw new DomainException('Dubbele receptbron.');
            $seenRecipes[$instance]=true;
            if(!is_array($recipe['dwelling_application']??null))continue;
            try{$shares=self::recipeShares($recipe,$rows,$types,$choices);}
            catch(DomainException){$unassignedRecipes++;continue;}
            if(array_intersect_key($shares['covered'],$covered)!==[])throw new DomainException('Regel dubbel aan woningen toegerekend.');
            $covered+=$shares['covered'];$assignedExact=bcadd($assignedExact,$shares['direct'],8);
            $groupDirect=null;$groupSale=null;
            if($commercial!==null){
                $group=$commercial['recipes'][$instance]??null;
                if(!is_array($group)||bccomp(self::decimal($group['direct_decimal']??null),$shares['direct'],8)!==0
                    ||count($group['line_ids']??[])!==count($shares['covered']))
                    throw new DomainException('Woningrecept sluit niet aan op de commerciële groep.');
                $groupDirect=self::allocate((string)$group['direct_cents'],$shares['weights']);
                $groupSale=self::allocate((string)$group['sale_cents'],$shares['weights']);
            }
            foreach($shares['homes'] as $id=>$home){
                if(!isset($homes[$id]))$homes[$id]=$home+['direct_cents'=>'0','sale_cents'=>$saleCents===null?null:'0'];
                else{
                    if($homes[$id]['type_key']!==$home['type_key']||$homes[$id]['code']!==$home['code'])throw new DomainException('Woningidentiteit verschilt tussen recepten.');
                    $homes[$id]['direct_exact']=bcadd($homes[$id]['direct_exact'],$home['direct_exact'],8);
                }
                if($groupDirect!==null){
                    $homes[$id]['direct_cents']=bcadd($homes[$id]['direct_cents'],$groupDirect[$id],0);
                    $homes[$id]['sale_cents']=bcadd($homes[$id]['sale_cents'],$groupSale[$id],0);
                }
            }
        }
        $unassignedExact=bcsub($total,$assignedExact,8);
        if(bccomp($unassignedExact,'0',8)<0)throw new DomainException('Te hoge woningtoerekening.');
        if($commercial===null){
            $weights=array_column($homes,'direct_exact','id');$weights['unassigned']=$unassignedExact;
            $distribution=self::allocate($directCents,$weights);
            foreach($homes as $id=>&$home)$home['direct_cents']=$distribution[$id];unset($home);
        }
        $groups=[];$assignedDirect='0';$assignedSale='0';
        foreach($homes as $id=>$home){
            $key=$home['type_key'];
            if(!isset($groups[$key]))$groups[$key]=$types[$key]+['count'=>0,'direct_cents'=>'0','sale_cents'=>$saleCents===null?null:'0'];
            $groups[$key]['count']++;
            $groups[$key]['direct_cents']=bcadd($groups[$key]['direct_cents'],$home['direct_cents'],0);
            $assignedDirect=bcadd($assignedDirect,$home['direct_cents'],0);
            if($saleCents!==null){
                $groups[$key]['sale_cents']=bcadd($groups[$key]['sale_cents'],$home['sale_cents'],0);
                $assignedSale=bcadd($assignedSale,$home['sale_cents'],0);
            }
        }
        $unassignedDirect=bcsub($directCents,$assignedDirect,0);$unassignedSale=$saleCents===null?null:bcsub($saleCents,$assignedSale,0);
        if(bccomp($unassignedDirect,'0',0)<0)throw new DomainException('Toegerekende directe kosten overschrijden het totaal.');
        // A negative global price adjustment can make the unassigned sales
        // balance negative. It is not silently distributed or suppressed.
        $complete=$homes!==[]&&count($covered)===count($rows)&&$unassignedRecipes===0
            &&($commercial===null||$commercial['totals']['commercial_adjustment_cents']===0);
        $count=$complete?count($homes):$registeredCount;
        ksort($groups,SORT_NATURAL);ksort($homes,SORT_NUMERIC);
        return ['registered_count'=>$registeredCount,'selected_count'=>count($homes),'basis_count'=>$count,
            'basis'=>$complete?'selected':($registeredCount===null?'unknown':'register'),
            'direct_cents'=>$directCents,'sale_cents'=>$saleCents,'unassigned_direct_cents'=>$unassignedDirect,
            'unassigned_sale_cents'=>$unassignedSale,'unassigned_recipes'=>$unassignedRecipes,
            'types'=>$groups,'homes'=>$homes,'complete'=>$complete];
    }

    public static function average(?string $cents,?int $count):?string
    {
        if($cents===null||$count===null||$count<1)return null;
        return bcadd(bcdiv($cents,(string)$count,8),bccomp($cents,'0',0)<0?'-0.5':'0.5',0);
    }

    public static function money(?string $cents):string
    {
        if($cents===null)return 'Niet vastgesteld';
        $decimal=bcdiv($cents,'100',2);[$whole,$fraction]=explode('.',$decimal);
        return '€ '.preg_replace('/\B(?=(\d{3})+(?!\d))/','.',$whole).','.$fraction;
    }

    public static function metrics(array $model):string
    {
        $escape=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $count=$model['basis_count'];$basis=match($model['basis']){
            'selected'=>'geselecteerde woningen','register'=>'geregistreerde woningen (referentie)','unknown'=>'woningomvang onbekend'};
        return '<div class="metric" data-dwelling-price-basis="'.$escape($model['basis']).'"><span>Direct / woning (gem.)</span><strong>'
            .$escape(self::money(self::average($model['direct_cents'],$count))).'</strong></div>'
            .'<div class="metric"><span>Verkoop / woning (gem. excl. btw)</span><strong>'.$escape(self::money(self::average($model['sale_cents'],$count))).'</strong></div>'
            .'<div class="metric"><span>'.$escape($count===null?$basis:$count.' '.$basis).'</span><a href="#calc-dwelling-prices">Prijs per woning</a></div>';
    }

    public static function render(array $model):string
    {
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $money=static fn(?string $c):string=>$e(self::money($c));
        $html='<details class="panel" id="calc-dwelling-prices" data-dwelling-price-count="'.$e($model['registered_count']??'unknown').'"><summary><strong>Calculatieprijs per woning · woningtype en adres</strong></summary>'
            .'<p>Alle bedragen excl. btw. Het gemiddelde gebruikt '.($model['basis']==='selected'?'de unieke, actuele geselecteerde woningen van de volledig toegerekende calculatie.':($model['basis']==='register'?'het volledige actieve woningregister van de gekoppelde gebouwen als referentie; dit bewijst niet de omvang van de opdracht.':'geen aangenomen woningaantal; controleer de gekoppelde woningbron.')).'</p>'
            .'<p>De woningprijzen hieronder betreffen uitsluitend actueel geselecteerde recepten. Verpakkingskosten worden naar de al berekende benodigde hoeveelheid verdeeld; verkoop volgt de bestaande commerciële receptprijs. Centverschillen worden deterministisch verdeeld. Algemene kosten en centrale prijsaanpassing blijven apart zolang geen woningverdeling is vastgelegd. Geen nieuwe offerteprijs of wijziging van de calculatie.</p>';
        if($model['types']!==[]){
            $html.='<div class="calc-scroll"><table><thead><tr><th>Gebouw / woningtype</th><th>Geselecteerd</th><th>Directe kosten</th><th>Verkoop</th><th>Direct / woning</th><th>Verkoop / woning</th></tr></thead><tbody>';
            foreach($model['types'] as $key=>$type)$html.='<tr data-dwelling-price-type="'.$e($key).'"><th>'.$e($type['building'].' · '.$type['type']).'</th><td>'.$type['count'].'</td><td class="numeric">'.$money($type['direct_cents']).'</td><td class="numeric">'.$money($type['sale_cents']).'</td><td class="numeric">'.$money(self::average($type['direct_cents'],$type['count'])).'</td><td class="numeric">'.$money(self::average($type['sale_cents'],$type['count'])).'</td></tr>';
            $html.='</tbody></table></div><details><summary>Bedrag per concrete woning (toegerekend deel)</summary><div class="calc-scroll"><table><thead><tr><th>Woning</th><th>Woningtype</th><th>Direct</th><th>Verkoop</th></tr></thead><tbody>';
            foreach($model['homes'] as $home)$html.='<tr data-dwelling-price-home="'.$home['id'].'"><th>'.$e($home['code']).'</th><td>'.$e($model['types'][$home['type_key']]['type']).'</td><td class="numeric">'.$money($home['direct_cents']).'</td><td class="numeric">'.$money($home['sale_cents']).'</td></tr>';
            $html.='</tbody></table></div></details>';
        }else $html.='<p>Geen actuele concrete woningtoerekening. Gebruik de bestaande woningselectie bij recepten.</p>';
        if($model['unassigned_recipes']>0)$html.='<p role="status">'.$model['unassigned_recipes'].' woningrecept(en) niet toegerekend: bron, rechten of hoeveelheid opnieuw controleren.</p>';
        return $html.'<dl><dt>Niet aan woningen toegerekend · direct</dt><dd>'.$money($model['unassigned_direct_cents']).'</dd><dt>Niet aan woningen toegerekend · verkoop (incl. centrale correctie)</dt><dd>'.$money($model['unassigned_sale_cents']).'</dd><dt>Totaal calculatie · direct</dt><dd>'.$money($model['direct_cents']).'</dd><dt>Totaal calculatie · verkoop</dt><dd>'.$money($model['sale_cents']).'</dd></dl></details>';
    }
}
