<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

require_once __DIR__.'/OfficeCalcGridRecipeRows.php';
require_once __DIR__.'/OfficeCalcLineRules.php';

/** Read-only internal print projection. Never supplies an offer or a locked work budget. */
final class OfficeCalcPrintProjection
{
    public const PROFILES = [
        'detail-v1'=>['label'=>'Detailcalculatie','version'=>1,'details'=>true,'quantities'=>true,'components'=>true,'hours'=>true],
        'directie-v1'=>['label'=>'Directieoverzicht','version'=>1,'details'=>false,'quantities'=>false,'components'=>false,'hours'=>false],
        'werkvoorbereiding-v1'=>['label'=>'Werkvoorbereiding (concept)','version'=>1,'details'=>true,'quantities'=>true,'components'=>false,'hours'=>true],
    ];

    /** The row choice is a default only; the selected section/profile can still hide all details. */
    public static function defaultLineVisible(array $line, array $profile): bool
    {
        $mode=$line['print_visibility']??'profile';
        if(!is_string($mode)||!isset(OfficeCalcLineRules::PRINT_VISIBILITY[$mode]))throw new \DomainException('Ongeldige opgeslagen afdrukzichtbaarheid.');
        return match($mode){
            'show'=>true,
            'hide'=>false,
            default=>($line['rule_type']??'')!=='note'||($profile['notes']??false),
        };
    }

    public static function project(array $lines, array $headings, array $recipes, string $directTotal): array
    {
        $map = array_column($headings,null,'id');
        $buckets = [];
        $seen = [];
        $direct = '0.00000000';
        $options = '0.00000000';
        foreach ($lines as $line) {
            $id = (string)($line['line_id']??'');
            if ($id==='' || isset($seen[$id]) || !isset($line['direct_total'],$line['option_total'])) {
                throw new \DomainException('Onvolledige of dubbele calculatieregel.');
            }
            $seen[$id] = true;
            $headingId = (int)($line['heading_id']??0);
            $headingId = isset($map[$headingId]) ? $headingId : 0;
            if (!isset($buckets[$headingId])) {
                $buckets[$headingId] = ['entries'=>[],'direct'=>'0.00000000','options'=>'0.00000000'];
            }
            $amount = (string)$line['direct_total'];
            $option = (string)$line['option_total'];
            $buckets[$headingId]['direct'] = bcadd($buckets[$headingId]['direct'],$amount,8);
            $buckets[$headingId]['options'] = bcadd($buckets[$headingId]['options'],$option,8);
            $buckets[$headingId]['entries'][] = ['line'=>$line,'path'=>[$headingId]];
            $direct = bcadd($direct,$amount,8);
            $options = bcadd($options,$option,8);
        }
        if (bccomp($direct,$directTotal,8)!==0) throw new \DomainException('Afdruktotaal sluit niet aan op de opgeslagen calculatie.');
        $sections = [];
        foreach (array_merge(array_keys($map),[0]) as $headingId) {
            if (!isset($buckets[$headingId])) continue;
            $heading = $map[$headingId]??null;
            $path = [];
            if ($heading!==null) {
                foreach (array_merge($heading['ancestor_ids']??[],[$headingId]) as $parent) {
                    if (isset($map[$parent])) $path[] = trim($map[$parent]['heading_code'].' '.$map[$parent]['title']);
                }
            }
            $bucket = $buckets[$headingId];
            $sections[] = [
                'heading_id'=>$headingId,'label'=>$path===[]?'Nog niet ingedeeld':implode(' / ',$path),
                'direct'=>$bucket['direct'],'options'=>$bucket['options'],
                'entries'=>OfficeCalcGridRecipeRows::group($bucket['entries'],$recipes),
            ];
            unset($buckets[$headingId]);
        }
        if ($buckets!==[]) throw new \DomainException('Afdruk bevat niet-toegewezen groepen.');
        return ['sections'=>$sections,'direct_total'=>$direct,'options_total'=>$options];
    }
}
