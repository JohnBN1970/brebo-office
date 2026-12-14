<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

/** A management overview of registered facts, not an official NEN condition calculation. */
final class OfficeMaintenanceRiskOverview
{
    public const RISKS=['critical'=>'Kritiek','high'=>'Hoog','medium'=>'Middel','low'=>'Laag','unknown'=>'Niet vastgelegd'];
    private const ORDER=['critical'=>0,'high'=>1,'medium'=>2,'low'=>3,'unknown'=>4];

    public static function build(array $dossier):array
    {
        $columns=array_fill_keys(array_keys(self::RISKS),0);
        $matrix=array_fill_keys([1,2,3,4,5,6,'unknown'],$columns);
        $elements=array_column($dossier['elements'],null,'id');
        $linked=[];$measures=[];
        foreach($dossier['defects'] as $defect)$linked[$defect['element_id']][]=$defect;
        foreach($dossier['measures'] as $measure)if(($measure['defect_id']??null)!==null)$measures[$measure['defect_id']]=true;
        $queue=[];
        foreach($elements as $id=>$element){
            $condition=($element['condition_verified']??false)===true&&is_int($element['condition_score']??null)
                &&$element['condition_score']>=1&&$element['condition_score']<=6?$element['condition_score']:'unknown';
            $highest='unknown';
            foreach($linked[$id]??[] as $defect){
                $risk=$defect['risk']??'unknown';if(!isset(self::ORDER[$risk]))$risk='unknown';
                if(self::ORDER[$risk]<self::ORDER[$highest])$highest=$risk;
                $queue[]=['element_id'=>$id,'element'=>$element['code'].' · '.$element['name'],'defect_id'=>$defect['id'],
                    'description'=>$defect['description'],'risk'=>$risk,'condition'=>$condition,
                    'latest_year'=>$defect['latest_year']??null,'has_measure'=>isset($measures[$defect['id']])];
            }
            ++$matrix[$condition][$highest];
        }
        usort($queue,static fn(array $a,array $b):int=>[self::ORDER[$a['risk']],$a['latest_year']??PHP_INT_MAX,$a['defect_id']]
            <=>[self::ORDER[$b['risk']],$b['latest_year']??PHP_INT_MAX,$b['defect_id']]);
        return ['matrix'=>$matrix,'priorities'=>$queue,'total_elements'=>count($elements)];
    }
}
