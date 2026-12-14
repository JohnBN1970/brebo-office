<?php
declare(strict_types=1);
namespace Brebo\Office\Dashboard;

use PDO;

/** Live projection; no duplicate notification ledger, no implied personal read state. */
final class OfficeProjectActivity
{
    public static function rows(PDO $db, string $operator): array
    {
        if ($operator === '' || strlen($operator)>128) return [];
        $q=$db->prepare("SELECT r.event_id,r.project_id,p.title,r.kind,r.received_at,r.reviewed_at,
            (SELECT COUNT(*) FROM office_onsite_report_documents x JOIN office_documents d ON d.id=x.document_id AND d.original_id=x.original_id
             WHERE x.event_id=r.event_id AND d.lifecycle_status='active' AND d.mime_type='image/jpeg') AS photos
            FROM office_onsite_project_reports r JOIN office_projects p ON p.id=r.project_id
            WHERE EXISTS (SELECT 1 FROM office_project_memberships m JOIN office_operator_accounts a ON a.id=m.operator_id
              WHERE m.project_id=p.id AND m.operator_id=? AND m.permission='manage' AND a.active=1)
            ORDER BY (r.reviewed_at IS NOT NULL),r.received_at DESC,r.event_id DESC LIMIT 20");
        $q->execute([$operator]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function render(array $rows, string $panel='panel'): string
    {
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $labels=['progress'=>'Voortgangsmelding','question'=>'Vraag','defect'=>'Gebrekmelding','safety'=>'Veiligheidsmelding','material_request'=>'Materiaalaanvraag','ready'=>'Gereedmelding'];
        $html='<section class="'.$e($panel).'" aria-label="Nieuwe activiteiten"><h2>Nieuwe activiteiten</h2><p>Recente OnSite-meldingen van jouw projecten, maximaal 20. Openstaande beoordelingen eerst.</p><ul class="office-activity-list">';
        foreach($rows as $r){
            $id=(int)$r['project_id'];$event=(string)$r['event_id'];
            if($id<1||!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D',$event))continue;
            $title=$labels[$r['kind']]??'Projectmelding';
            $photos=(int)$r['photos'];
            if($photos>0)$title.=' · '.$photos.($photos===1?' foto':' foto’s');
            $url='/office-test/projecten/onsite-meldingen?id='.$id.'&event='.rawurlencode($event).'#melding-'.$event;
            $html.='<li><a href="'.$e($url).'"><strong>'.$e($title).'</strong></a><p>'.$e($r['title']).' · '.$e($r['received_at']).' UTC</p><small>'.($r['reviewed_at']===null?'Actie vereist · nog niet beoordeeld':'Beoordeeld · ter informatie').'</small></li>';
        }
        if(!$rows)$html.='<li>Geen recente OnSite-activiteiten binnen jouw projectrechten.</li>';
        return $html.'</ul></section>';
    }

    public static function panel(PDO $db,string $operator,string $class='panel'): string
    {
        require_once dirname(__DIR__).'/Inzet/OnSiteProjectReportRuntime.php';
        $runtime=\Brebo\Office\Inzet\OnSiteProjectReportRuntime::class;
        if(!$runtime::enabled()||!$runtime::correctHost())return '';
        try {
            if($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test')return '';
            return self::render(self::rows($db,$operator),$class);
        } catch (\Throwable) {
            return '<section class="'.htmlspecialchars($class,ENT_QUOTES,'UTF-8').'"><h2>Nieuwe activiteiten</h2><p>Activiteiten tijdelijk niet beschikbaar.</p></section>';
        }
    }
}
