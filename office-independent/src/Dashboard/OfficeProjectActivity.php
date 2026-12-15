<?php
declare(strict_types=1);
namespace Brebo\Office\Dashboard;

use PDO;

/** Live projection; no duplicate notification ledger, no implied personal read state. */
final class OfficeProjectActivity
{
    /** Match the existing private project-document read scope; no filename or content leaves it. */
    private static function attachmentCount(string $mime): string
    {
        if(!in_array($mime,['image/jpeg','application/pdf','audio/wav'],true))throw new \LogicException('unsupported_activity_mime');
        return "(SELECT COUNT(*) FROM office_onsite_report_documents x
            JOIN office_documents d ON d.id=x.document_id AND d.original_id=x.original_id
            JOIN office_document_originals o ON o.id=d.original_id
            WHERE x.event_id=r.event_id AND d.lifecycle_status='active'
            AND d.mime_type='".$mime."' AND o.storage_provider='office_private'
            AND EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id
                AND c.context_type='project' AND c.context_id=CAST(r.project_id AS CHAR))
            AND NOT EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id
                AND NOT (c.context_type='project' AND c.context_id=CAST(r.project_id AS CHAR))))";
    }

    public static function rows(PDO $db, string $operator): array
    {
        // The destination OnSite manager route requires a canonical numeric account.
        if(!preg_match('/^[1-9][0-9]{0,18}$/D',$operator)||(string)(int)$operator!==$operator)return [];
        $q=$db->prepare("SELECT r.event_id,r.project_id,p.title,r.kind,r.received_at,r.reviewed_at,"
            .self::attachmentCount('image/jpeg')." AS photos,"
            .self::attachmentCount('application/pdf')." AS documents,"
            .self::attachmentCount('audio/wav')." AS voice
            FROM office_onsite_project_reports r JOIN office_projects p ON p.id=r.project_id
            WHERE EXISTS (SELECT 1 FROM office_project_memberships m JOIN office_operator_accounts a ON a.id=m.operator_id
              WHERE m.project_id=p.id AND m.operator_id=? AND m.permission='manage' AND a.active=1)
            ORDER BY (r.reviewed_at IS NOT NULL),r.received_at DESC,r.event_id DESC LIMIT 20");
        $q->execute([$operator]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Exact open-action count and bounded metadata only; review is not personal read status. */
    public static function notificationFeed(PDO $db,string $operator): array
    {
        $result=['available'=>true,'operator'=>$operator,'pending'=>0,'items'=>[]];
        if(!preg_match('/^[1-9][0-9]{0,18}$/D',$operator)||(string)(int)$operator!==$operator)return $result;
        $q=$db->prepare("SELECT r.event_id,CAST(r.project_id AS CHAR) AS project_id,p.title,r.kind,r.received_at,
            COUNT(*) OVER () AS pending_count
            FROM office_onsite_project_reports r JOIN office_projects p ON p.id=r.project_id
            WHERE r.reviewed_at IS NULL AND EXISTS (
                SELECT 1 FROM office_project_memberships m JOIN office_operator_accounts a ON a.id=m.operator_id
                WHERE m.project_id=p.id AND m.operator_id=? AND m.permission='manage' AND a.active=1)
            ORDER BY r.received_at DESC,r.event_id DESC LIMIT 20");
        $q->execute([$operator]);
        $labels=['progress'=>'Voortgangsmelding','question'=>'Vraag','defect'=>'Gebrekmelding','safety'=>'Veiligheidsmelding','material_request'=>'Materiaalaanvraag','ready'=>'Gereedmelding'];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $result['pending']=(int)$row['pending_count'];
            $result['items'][]=['event'=>(string)$row['event_id'],'project'=>(string)$row['project_id'],
                'title'=>(string)$row['title'],'kind'=>$labels[$row['kind']]??'Projectmelding',
                'received_at'=>(new \DateTimeImmutable((string)$row['received_at'],new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z')];
        }
        return $result;
    }

    public static function render(array $rows, string $panel='panel'): string
    {
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $labels=['progress'=>'Voortgangsmelding','question'=>'Vraag','defect'=>'Gebrekmelding','safety'=>'Veiligheidsmelding','material_request'=>'Materiaalaanvraag','ready'=>'Gereedmelding'];
        $pending=count(array_filter($rows,static fn(array $r):bool=>$r['reviewed_at']===null));
        $html='<section class="'.$e($panel).' office-activity-panel" aria-label="Nieuwe activiteiten"><h2>Nieuwe activiteiten</h2>'
            .'<p>Recente OnSite-meldingen van jouw beheerprojecten, maximaal 20. '.$pending.' van de getoonde meldingen nog te beoordelen.</p><ul class="office-activity-list">';
        foreach($rows as $r){
            $id=(int)$r['project_id'];$event=(string)$r['event_id'];
            if($id<1||!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',$event))continue;
            $title=$labels[$r['kind']]??'Projectmelding';
            foreach([['photos','foto','foto’s'],['documents','document','documenten'],['voice','spraakbericht','spraakberichten']] as [$key,$one,$many]){
                $n=(int)($r[$key]??0);
                if($n>0)$title.=' · '.$n.' '.($n===1?$one:$many);
            }
            $url='/office-test/projecten/onsite-meldingen?id='.$id.'#melding-'.$event;
            $local=(new \DateTimeImmutable((string)$r['received_at'],new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Brussels'))->format('d-m-Y H:i');
            $open=$r['reviewed_at']===null;
            $html.='<li data-review="'.($open?'pending':'reviewed').'"><a href="'.$e($url).'"><strong>'.$e($title).'</strong></a><p>'.$e($r['title']).' · '.$e($local).'</p><small>'.($open?'Actie vereist · nog niet beoordeeld':'Beoordeeld · ter informatie').'</small></li>';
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
