<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;

/**
 * Read-only one-dimensional cutting proposal for a single verified material
 * profile and preparation scope. Inputs must be resolved from reviewed
 * server-side measurement and catalogue snapshots by the calling adapter,
 * never trusted from an HTTP request. This service does not write or approve.
 *
 * Compares deterministic best-fit-decreasing patterns for each uniform
 * stock/article variant. It does NOT prove a global optimum, combine stock
 * variants in one plan, optimize plates, or consume real inventory.
 *
 * All dimensions are integer millimetres. Each cut consumes one full kerf;
 * end trims are inclusive of any kerf at the trimmed ends. Only straight cuts.
 */
final class OfficeCalcLinearCuttingPlan
{
    private const MAX_PIECES = 1000;
    private const MAX_VARIANTS = 20;
    private const MAX_LENGTH = 100000;

    public static function propose(array $pieces, array $variants, array $parameters): array
    {
        if (!extension_loaded('bcmath')) throw new DomainException('BCMath vereist.');
        if ($pieces === [] || count($pieces)>self::MAX_PIECES || $variants===[] || count($variants)>self::MAX_VARIANTS)
            throw new DomainException('Stuklijst of materiaalvarianten ontbreken of zijn te omvangrijk.');
        $kerf=self::whole($parameters['kerf_mm']??null,1,100,'zaagsnede');
        $trim=self::whole($parameters['end_trim_mm']??null,0,1000,'eindtrim per zijde');
        $minRest=self::whole($parameters['min_reusable_mm']??null,1,self::MAX_LENGTH,'minimale restlengte');
        $maxStock=self::whole($parameters['max_handling_mm']??null,1,self::MAX_LENGTH,'maximale handelslengte');
        $expanded=[]; $seen=[]; $profile=null; $scope=null; $net=0; $normalized=[];
        foreach ($pieces as $piece) {
            if (!is_array($piece) || ($piece['approved']??null)!==true || ($piece['angle_deg']??null)!==90
                || ($piece['other_processing']??null)!==false)
                throw new DomainException('Alleen beoordeelde rechte zaagstukken zonder aanvullende bewerkingen worden ondersteund.');
            $id=self::identity($piece['id']??null,'stukidentiteit');
            $p=self::identity($piece['profile_key']??null,'profiel');
            $s=self::identity($piece['scope_key']??null,'scope');
            $ref=self::identity($piece['source_ref']??null,'meetbron');
            $rev=self::whole($piece['source_revision']??null,1,PHP_INT_MAX,'meetrevisie');
            $length=self::whole($piece['length_mm']??null,1,self::MAX_LENGTH,'netto zaagmaat');
            $count=self::whole($piece['count']??null,1,self::MAX_PIECES,'stukaantal');
            if (isset($seen['id:'.$id]) || ($profile!==null && $profile!==$p) || ($scope!==null && $scope!==$s)
                || count($expanded)+$count>self::MAX_PIECES)
                throw new DomainException('Dubbele stukken, verschillende profielen/scopes of te veel stukken.');
            $seen['id:'.$id]=true; $profile=$p; $scope=$s;
            $normalized[]=['id'=>$id,'profile_key'=>$p,'scope_key'=>$s,'source_ref'=>$ref,'source_revision'=>$rev,
                'length_mm'=>$length,'count'=>$count,'angle_deg'=>90,'other_processing'=>false,'approved'=>true];
            for ($n=1;$n<=$count;$n++) $expanded[]=['piece_id'=>$id,'number'=>$n,'length_mm'=>$length];
            $net+=$count*$length;
        }
        usort($normalized,static fn(array $a,array $b):int=>strcmp($a['id'],$b['id']));
        usort($expanded,static fn(array $a,array $b):int=>($b['length_mm']<=>$a['length_mm'])
            ?:strcmp($a['piece_id'],$b['piece_id'])?:($a['number']<=>$b['number']));
        $plans=[]; $excluded=[]; $seenArticles=[];
        foreach ($variants as $variant) {
            if (!is_array($variant) || ($variant['approved']??null)!==true || ($variant['currency']??null)!=='EUR'
                || ($variant['profile_key']??null)!==$profile)
                throw new DomainException('Niet-beoordeelde prijs of onverenigbaar materiaalprofiel.');
            $article=self::whole($variant['supplier_article_id']??null,1,PHP_INT_MAX,'leveranciersartikel');
            $priceId=self::whole($variant['price_id']??null,1,PHP_INT_MAX,'prijsrevisie');
            if (isset($seenArticles[$article])) throw new DomainException('Dubbele leveranciersartikelvariant.');
            $seenArticles[$article]=true;
            $source=self::identity($variant['source_reference']??null,'prijsbron');
            $lengthRef=self::identity($variant['length_source_ref']??null,'handelslengtebron');
            $lengthRev=self::whole($variant['length_source_revision']??null,1,PHP_INT_MAX,'handelslengterevisie');
            $stock=self::whole($variant['stock_length_mm']??null,1,self::MAX_LENGTH,'handelslengte');
            $pack=self::whole($variant['pack_size']??null,1,self::MAX_PIECES,'verpakking');
            $basis=$variant['price_basis']??null;
            $price=$variant['unit_price']??null;
            if (!in_array($basis,['stock','m','package'],true) || !is_string($price)
                || preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\.[0-9]{1,4})?$/D',$price)!==1 || bccomp($price,'0',4)<=0)
                throw new DomainException('Positieve EUR-prijs met expliciete prijseenheid vereist.');
            $sourceSnapshot=['supplier_article_id'=>$article,'price_id'=>$priceId,'source_reference'=>$source,
                'length_source_ref'=>$lengthRef,'length_source_revision'=>$lengthRev,'stock_length_mm'=>$stock,
                'pack_size'=>$pack,'price_basis'=>$basis,'unit_price'=>bcadd($price,'0',4),'currency'=>'EUR',
                'profile_key'=>$profile,'approved'=>true];
            $capacity=$stock-2*$trim;
            if ($stock>$maxStock || $capacity<$expanded[0]['length_mm']+$kerf) {
                $excluded[]=['variant'=>$sourceSnapshot,'reason'=>$stock>$maxStock?'handling_limit':'piece_does_not_fit'];
                continue;
            }

            // Best fit: choose the feasible existing stick with least remaining
            // capacity. Stable order breaks ties; no arbitrary cut rearrangement.
            $sticks=[];
            foreach ($expanded as $piece) {
                $use=$piece['length_mm']+$kerf;
                $choice=null; $best=PHP_INT_MAX;
                foreach ($sticks as $i=>$stick) {
                    $remaining=$stick['remaining_mm']-$use;
                    if ($remaining>=0 && $remaining<$best) { $choice=$i; $best=$remaining; }
                }
                if ($choice===null) {
                    $choice=count($sticks);
                    $sticks[]=['number'=>$choice+1,'remaining_mm'=>$capacity,'cuts'=>[]];
                }
                $sticks[$choice]['cuts'][]=$piece;
                $sticks[$choice]['remaining_mm']-=$use;
            }
            $used=count($sticks); $packages=intdiv($used+$pack-1,$pack); $purchased=$packages*$pack;
            $gross=$purchased*$stock; $unused=($purchased-$used)*$stock;
            $kerfTotal=count($expanded)*$kerf; $trimTotal=$used*2*$trim;
            $reuse=0; $small=0;
            foreach ($sticks as &$stick) {
                $rest=$stick['remaining_mm'];
                $stick['reusable_rest_mm']=$rest>=$minRest?$rest:0;
                $stick['unusable_rest_mm']=$rest<$minRest?$rest:0;
                $reuse+=$stick['reusable_rest_mm']; $small+=$stick['unusable_rest_mm'];
                $stick['kerf_mm']=count($stick['cuts'])*$kerf;
                $stick['end_trim_mm']=2*$trim;
            }
            unset($stick);
            $waste=$kerfTotal+$trimTotal+$small;
            if ($gross!==$net+$waste+$reuse+$unused) throw new DomainException('Zaagplan reconcilieert niet.');
            $pricedQuantity=match($basis) {
                'stock'=>(string)$purchased,
                'package'=>(string)$packages,
                'm'=>bcdiv((string)$gross,'1000',3),
            };
            $exact=bcmul($pricedQuantity,$price,8);
            // Same explicit half-up EUR cent convention as material take-off.
            $cents=bcadd(bcmul($exact,'100',8),'0.5',0);
            $plans[]=['variant'=>$sourceSnapshot,'sticks'=>$sticks,'used_stock_count'=>$used,
                'purchased_stock_count'=>$purchased,'package_count'=>$packages,'net_mm'=>$net,'gross_purchase_mm'=>$gross,
                'kerf_mm'=>$kerfTotal,'end_trim_mm'=>$trimTotal,'unusable_rest_mm'=>$small,'waste_mm'=>$waste,
                'reusable_rest_mm'=>$reuse,'unused_stock_mm'=>$unused,'priced_quantity'=>$pricedQuantity,
                'cost_eur_exact'=>$exact,'cost_cents'=>$cents];
        }
        if ($plans===[]) throw new DomainException('Geen beoordeelde handelslengte past binnen de zaag- en handlinggrenzen.');
        usort($plans,static function(array $a,array $b):int {
            return bccomp($a['cost_cents'],$b['cost_cents'],0)
                ?:bccomp($a['cost_eur_exact'],$b['cost_eur_exact'],8)
                ?:($a['waste_mm']<=>$b['waste_mm'])
                ?:($a['purchased_stock_count']<=>$b['purchased_stock_count'])
                ?:($b['reusable_rest_mm']<=>$a['reusable_rest_mm'])
                ?:($a['variant']['supplier_article_id']<=>$b['variant']['supplier_article_id']);
        });
        usort($excluded,static fn(array $a,array $b):int=>$a['variant']['supplier_article_id']<=>$b['variant']['supplier_article_id']);
        return ['contract'=>'office-linear-cutting-proposal-v1','profile_key'=>$profile,'scope_key'=>$scope,
            'method'=>'best_fit_decreasing_per_uniform_variant','global_optimum_proven'=>false,'status'=>'proposal',
            'measurement_snapshot'=>$normalized,
            'parameters'=>['kerf_mm'=>$kerf,'end_trim_mm'=>$trim,'min_reusable_mm'=>$minRest,'max_handling_mm'=>$maxStock],
            'chosen'=>$plans[0],'alternatives'=>array_slice($plans,1),'excluded'=>$excluded,
            'quantity_world'=>'prepared','updates_calculation'=>false,'orders_material'=>false];
    }

    private static function whole(mixed $value,int $min,int $max,string $label):int
    {
        if (!is_int($value) || $value<$min || $value>$max) throw new DomainException('Ongeldige '.$label.'.');
        return $value;
    }

    private static function identity(mixed $value,string $label):string
    {
        if (!is_string($value) || preg_match('/^[A-Za-z0-9_.:@\/-]{1,160}$/D',$value)!==1)
            throw new DomainException('Ongeldige '.$label.'.');
        return $value;
    }
}
