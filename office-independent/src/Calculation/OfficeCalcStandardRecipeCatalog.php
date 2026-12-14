<?php
declare(strict_types=1);
namespace Brebo\\Office\\Calculation;

use DomainException;

/**
 * Versioned, packaged starter recipes. Definitions are source-controlled and
 * available before any building is linked. Rates/prices are deliberately zero
 * placeholders; a calculator must review them before quotation.
 */
final class OfficeCalcStandardRecipeCatalog
{
    public const VERSION = 1;

    private const TEMPLATES = [
        'kozijn-vervangen' => [
            'code'=>'kozijn-vervangen','version'=>1,'name'=>'Kunststof kozijn vervangen · basis',
            'discipline'=>'Kozijnen','unit'=>'st',
            'description'=>'Startsjabloon voor het vervangen van één kozijn. Pas normen, materiaalverbruik en prijzen aan de projectsituatie aan.',
            'lines'=>[
                ['key'=>'frame','description'=>'Kunststof kozijn leveren','cost_type'=>'material','unit'=>'st','basis'=>'source','factor'=>'1.0000','unit_cost'=>'0.0000'],
                ['key'=>'demontage','description'=>'Bestaand kozijn demonteren','cost_type'=>'labor','unit'=>'uur','basis'=>'source','factor'=>'0.5000','unit_cost'=>'0.0000'],
                ['key'=>'montage','description'=>'Nieuw kozijn monteren','cost_type'=>'labor','unit'=>'uur','basis'=>'source','factor'=>'1.5000','unit_cost'=>'0.0000'],
                ['key'=>'band','description'=>'Compriband / afdichting','cost_type'=>'material','unit'=>'m','basis'=>'source','factor'=>'5.4000','unit_cost'=>'0.0000','loss_pct'=>'5.0000'],
                ['key'=>'fasteners','description'=>'Bevestigingsmiddelen','cost_type'=>'material','unit'=>'st','basis'=>'source','factor'=>'8.0000','unit_cost'=>'0.0000'],
                ['key'=>'foam','description'=>'Montageschuim','cost_type'=>'material','unit'=>'bus','basis'=>'source','factor'=>'0.2000','unit_cost'=>'0.0000'],
                ['key'=>'waste','description'=>'Afvoer vrijkomend kozijn','cost_type'=>'other','unit'=>'st','basis'=>'source','factor'=>'1.0000','unit_cost'=>'0.0000'],
            ],
        ],
        'glas-vervangen' => [
            'code'=>'glas-vervangen','version'=>1,'name'=>'HR++ glas vervangen · basis',
            'discipline'=>'Beglazing','unit'=>'m2',
            'description'=>'Startsjabloon voor glasvervanging per m². Glasdikte, glaslatten, kit en bereikbaarheid projectspecifiek controleren.',
            'lines'=>[
                ['key'=>'glass','description'=>'HR++ isolatieglas leveren','cost_type'=>'material','unit'=>'m2','basis'=>'source','factor'=>'1.0000','unit_cost'=>'0.0000','loss_pct'=>'2.0000'],
                ['key'=>'sealant','description'=>'Kit / afdichting','cost_type'=>'material','unit'=>'m','basis'=>'source','factor'=>'0.4000','unit_cost'=>'0.0000'],
                ['key'=>'blocks','description'=>'Steun- en stelblokjes','cost_type'=>'material','unit'=>'set','basis'=>'source','factor'=>'1.0000','unit_cost'=>'0.0000'],
                ['key'=>'glazing','description'=>'Glas plaatsen','cost_type'=>'labor','unit'=>'uur','basis'=>'source','factor'=>'0.2500','unit_cost'=>'0.0000'],
                ['key'=>'disposal','description'=>'Afvoer oud glas','cost_type'=>'other','unit'=>'m2','basis'=>'source','factor'=>'1.0000','unit_cost'=>'0.0000'],
            ],
        ],
        'gevel-schilderen' => [
            'code'=>'gevel-schilderen','version'=>1,'name'=>'Gevel schilderen · basis',
            'discipline'=>'Schilderwerk','unit'=>'m2',
            'description'=>'Startsjabloon voor buitenschilderwerk per m². Ondergrond, voorbehandeling, lagen en bereikbaarheid controleren.',
            'lines'=>[
                ['key'=>'clean','description'=>'Reinigen en voorbehandelen','cost_type'=>'labor','unit'=>'uur','basis'=>'source','factor'=>'0.0800','unit_cost'=>'0.0000'],
                ['key'=>'primer','description'=>'Primer / grondverf','cost_type'=>'material','unit'=>'l','basis'=>'source','factor'=>'0.1000','unit_cost'=>'0.0000','loss_pct'=>'5.0000'],
                ['key'=>'paint','description'=>'Gevelverf','cost_type'=>'material','unit'=>'l','basis'=>'source','factor'=>'0.1800','unit_cost'=>'0.0000','loss_pct'=>'5.0000'],
                ['key'=>'paint-labor','description'=>'Schilderwerk uitvoeren','cost_type'=>'labor','unit'=>'uur','basis'=>'source','factor'=>'0.1200','unit_cost'=>'0.0000'],
                ['key'=>'protection','description'=>'Afplakken en beschermen','cost_type'=>'material','unit'=>'m2','basis'=>'source','factor'=>'1.0000','unit_cost'=>'0.0000'],
            ],
        ],
        'gevel-na-isoleren' => [
            'code'=>'gevel-na-isoleren','version'=>1,'name'=>'Gevel na-isoleren · basis',
            'discipline'=>'Gevel','unit'=>'m2',
            'description'=>'Startsjabloon voor buitengevelisolatie per m². Systeemopbouw, bevestiging, aansluitingen en branddetails controleren.',
            'lines'=>[
                ['key'=>'insulation','description'=>'Isolatieplaten leveren','cost_type'=>'material','unit'=>'m2','basis'=>'source','factor'=>'1.0000','unit_cost'=>'0.0000','loss_pct'=>'5.0000'],
                ['key'=>'adhesive','description'=>'Lijm / mortel','cost_type'=>'material','unit'=>'kg','basis'=>'source','factor'=>'5.0000','unit_cost'=>'0.0000','loss_pct'=>'5.0000'],
                ['key'=>'anchors','description'=>'Mechanische bevestigers','cost_type'=>'material','unit'=>'st','basis'=>'source','factor'=>'6.0000','unit_cost'=>'0.0000'],
                ['key'=>'mesh','description'=>'Wapeningsweefsel','cost_type'=>'material','unit'=>'m2','basis'=>'source','factor'=>'1.1000','unit_cost'=>'0.0000'],
                ['key'=>'install','description'=>'Isolatie monteren en afwerken','cost_type'=>'labor','unit'=>'uur','basis'=>'source','factor'=>'0.5000','unit_cost'=>'0.0000'],
            ],
        ],
    ];

    public static function all(): array
    {
        return array_values(self::TEMPLATES);
    }

    public static function find(string $code): array
    {
        $template=self::TEMPLATES[$code]??null;
        if(!is_array($template))throw new DomainException('Standaardrecept bestaat niet of is niet meer beschikbaar.');
        return $template;
    }

    public static function source(string $code): array
    {
        $template=self::find($code);
        return [
            'id'=>0,'building_id'=>0,'revision'=>0,'housing_type_id'=>null,
            'quantity'=>'1.0000','unit'=>$template['unit'],
            'description'=>$template['name'],'source_kind'=>'standard_recipe',
            'source_reference'=>'standard-recipe:'.$template['code'].'@'.$template['version'],
        ];
    }

    public static function editorInput(string $code): array
    {
        $template=self::find($code);
        $lines=[];
        foreach($template['lines'] as $line){
            $lines[]=$line+[
                'loss_pct'=>'0.0000','package_size'=>'0.0000','price_basis'=>'consumption_unit',
                'manual_quantity'=>'','norm_source'=>'Voorlopige startnorm; door calculator te controleren.',
                'rate_code'=>'','supplier_article_id'=>'','price_id'=>'',
            ];
        }
        return [
            'recipe_instance_id'=>bin2hex(random_bytes(8)),
            'template_code'=>$template['code'],
            'recipe_name'=>$template['name'],
            'recipe_quantity'=>'','width_m'=>'','height_m'=>'',
            'lines'=>$lines,
        ];
    }

    public static function origin(string $code): array
    {
        $template=self::find($code);
        return ['code'=>$template['code'],'version'=>$template['version'],
            'name'=>$template['name'],'unit'=>$template['unit'],
            'pricing'=>'UNPRICED_STARTER','norms'=>'STARTER_ASSUMPTIONS'];
    }
}
