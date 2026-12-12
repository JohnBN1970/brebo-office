<?php
declare(strict_types=1);

namespace Brebo\Office\Buildings;

use Brebo\Office\Maintenance\OfficeMaintenanceAccess;
use Brebo\Office\Maintenance\OfficeMaintenanceSchema;
use PDO;

require_once dirname(__DIR__).'/Maintenance/OfficeMaintenanceAccess.php';
require_once dirname(__DIR__).'/Maintenance/OfficeMaintenanceSchema.php';

/** Read-only launch registry. The existing building and each workbench remain the owners of access and data. */
final class OfficeBuildingWorkbenches
{
    /** Advertise only workbenches with a real, authorized building context. */
    public static function forBuilding(PDO $db,int $actor,int $buildingId):array
    {
        if($actor<1||$buildingId<1||getenv('OFFICE_BASE_PATH')!=='/office-test'
            ||getenv('OFFICE_NATIVE_PROJECTS_ENABLED')!=='enabled'
            ||getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')!=='enabled') return [];
        if((new OfficeMaintenanceAccess($db))->building($actor,$buildingId)===null
            ||!OfficeMaintenanceSchema::ready($db)) return [];
        return [[
            'name'=>'MJOP – Meerjarenonderhoud',
            'description'=>'Inspectie, onderhoudsplanning, ramingen en rapportages.',
            'url'=>'/office-test/onderhoud?building_id='.$buildingId,
        ]];
    }

    /** Null denotes an unavailable lookup, not an empty set of authorized workbenches. */
    public static function render(?array $workbenches):string
    {
        $h=static fn(string $value):string=>htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<section id="werkbanken" aria-labelledby="building-workbenches-title"><h2 id="building-workbenches-title">Werkbanken bij dit gebouw</h2>';
        if($workbenches===null) return $html.'<p role="status">Aangesloten werkbanken zijn tijdelijk niet beschikbaar.</p></section>';
        if($workbenches===[]) return $html.'<p>Geen beschikbare werkbanken voor dit gebouw.</p></section>';
        $html.='<p>Open een werkbank in een eigen scherm, met de gegevens van dit gebouw.</p>'
            .'<table><thead><tr><th scope="col">Werkbank</th><th scope="col">Toepassing</th></tr></thead><tbody>';
        foreach($workbenches as $row){
            $html.='<tr><td><a href="'.$h($row['url']).'" target="_blank" rel="noopener" title="Open in een nieuw tabblad">'.$h($row['name']).'</a></td><td>'.$h($row['description']).'</td></tr>';
        }
        return $html.'</tbody></table></section>';
    }
}
