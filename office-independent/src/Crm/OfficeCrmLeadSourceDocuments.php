<?php
declare(strict_types=1);

namespace Brebo\Office\Crm;

use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Marketing\OfficeMarketingAccess;
use Brebo\Office\Marketing\OfficeMarketingAvailability;
use Brebo\Office\Marketing\OfficeMarketingTwelveBuildDetails;
use Brebo\Office\Marketing\OfficeMarketingTwelveBuildSyncProjection;
use PDO;

/** Read-only source dossier. Never infer source identity from editable CRM text. */
final class OfficeCrmLeadSourceDocuments
{
    public function __construct(private readonly PDO $db) {}

    /** Use the durable automatic link and the existing human-verified intake link. */
    public function snapshot(int $leadId, string $actor): array
    {
        if ($leadId < 1 || !OfficeMarketingAvailability::crmReady()) return ['state'=>'unavailable'];
        if (!OfficeMarketingAvailability::enabled()
            || !(new OfficeMarketingAccess($this->db))->allows($actor, 'read')) return ['state'=>'restricted'];
        if (getenv('OFFICE_TWELVEBUILD_SYNC_SCHEMA_VERIFIED') !== 'enabled') return ['state'=>'unverified'];
        $auto = getenv('OFFICE_TWELVEBUILD_AUTO_LEADS_SCHEMA_VERIFIED') === 'enabled';
        $intake = OfficeMarketingAvailability::intakeAttributionReady();
        if (!$auto && !$intake) return ['state'=>'unverified'];
        try {
            // The current CRM reader policy requires an authenticated active operator and existing lead.
            $lead = $this->db->prepare('SELECT 1 FROM office_crm_leads l
                JOIN office_operator_accounts a ON a.id=? AND a.active=1 WHERE l.id=? LIMIT 1');
            $lead->execute([$actor,$leadId]);
            if ($lead->fetchColumn() === false) return ['state'=>'restricted'];

            $ids = [];
            if ($auto) {
                $q = $this->db->prepare('SELECT external_id FROM office_twelvebuild_auto_lead_links WHERE lead_id=?');
                $q->execute([$leadId]);
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) $ids[] = $id;
            }
            if ($intake) {
                // Canonical identity defined by OfficeTwelveBuildIntakeDraft:
                // twelvebuild: + SHA256("12build:" + exact external ID).
                // Never trust a free-text CRM external_reference or a requested invitation ID.
                $q = $this->db->prepare("SELECT DISTINCT i.external_id FROM office_intake_lead_links k
                    JOIN office_intake_requests r ON r.id=k.intake_id AND BINARY r.source='twelvebuild'
                    JOIN office_twelvebuild_invitations i
                      ON BINARY r.source_request_id=BINARY CONCAT('twelvebuild:',SHA2(CONCAT('12build:',i.external_id),256))
                    WHERE k.lead_id=? AND k.verified_by IS NOT NULL AND k.verified_by<>'' AND k.verified_at IS NOT NULL
                    ORDER BY i.external_id LIMIT 21");
                $q->execute([$leadId]);
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) $ids[] = $id;
            }
            $ids = array_values(array_unique($ids));
            if ($ids === []) return ['state'=>'no_source'];
            if (count($ids)>20) return ['state'=>'unavailable'];
            sort($ids,SORT_STRING);
            $sources = [];
            $projection = new OfficeMarketingTwelveBuildSyncProjection($this->db);
            $details = new OfficeMarketingTwelveBuildDetails($this->db);
            foreach ($ids as $id) {
                if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,127}$/D',$id)) return ['state'=>'unavailable'];
                $source = $projection->detail($id,true);
                if (($source['state']??null)!=='available') {
                    $sources[]=['external_id'=>$id,'details'=>['state'=>'unavailable']];
                    continue;
                }
                $snapshot=$details->snapshot($source['row'],getenv('OFFICE_TWELVEBUILD_DETAILS_SCHEMA_VERIFIED')==='enabled');
                if (($snapshot['state']??null)==='available' && $source['cohort']!=='history'
                    && getenv('OFFICE_TWELVEBUILD_FILE_DOWNLOAD_ENABLED')==='enabled') {
                    // The existing private Marketing file controller independently reauthenticates
                    // and revalidates the latest exact document membership before opening.
                    $snapshot['file_url']=static fn(array $doc):string=>OfficeMount::route('marketing/12build',[
                        'aanvraag'=>$id,'bestand'=>$doc['id'],'type'=>$doc['type'],
                    ]);
                }
                $sources[]=['external_id'=>$id,'details'=>$snapshot];
            }
            if (!(new OfficeMarketingAccess($this->db))->allows($actor,'read')) return ['state'=>'restricted'];
            return ['state'=>'available','sources'=>$sources];
        } catch (\Throwable) {
            return ['state'=>'unavailable'];
        }
    }

    /** Lead overview keeps source roles separate from editable CRM customer and contact fields. */
    public static function renderOverview(array $data, bool $knownSource=false): string
    {
        $state=$data['state']??'unavailable';
        if($state!=='available'&&!$knownSource)return '';
        $h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<div class="office-marketing-page" data-lead-source-project="'.$h($state).'">'
            .'<section class="office-dossier-panel"><h2>12Build-brongegevens</h2>';
        if($state!=='available'){
            $message=match($state){
                'no_source'=>'Geen geverifieerde 12Build-bronkoppeling voor deze lead.',
                'restricted'=>'Voor inzage in 12Build-brongegevens is het bestaande Marketing-leesrecht vereist.',
                'unverified'=>'De bronkoppeling of het bronregister is nog niet geverifieerd.',
                default=>'Gekoppelde brongegevens zijn tijdelijk niet beschikbaar.',
            };
            return $html.'<p>'.$h($message).'</p></section></div>';
        }
        $html.='<p>Gegevens rechtstreeks uit de gekoppelde 12Build-aanvraag. Opdrachtgever, aannemer en afzender zijn bronrollen; de CRM-relatie blijft afzonderlijk beheerd.</p></section>';
        foreach($data['sources'] as $source){
            $id=$source['external_id'];
            $html.='<section class="office-dossier-panel"><h3>12Build-aanvraag #'.$h($id).'</h3>'
                .'<p><a href="'.$h(OfficeMount::route('marketing/12build',['aanvraag'=>$id])).'">Bronaanvraag openen</a></p></section>'
                .OfficeMarketingTwelveBuildDetails::renderProject($source['details'],true);
        }
        return $html.'</div>';
    }

    public static function render(array $data): string
    {
        $state=$data['state']??'unavailable';
        $h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<div class="office-marketing-page" data-lead-source-documents="'.$h($state).'">'
            .'<section class="office-dossier-panel"><h2>Documenten van deze lead</h2>'
            .'<p>Bronbestanden blijven bij hun oorspronkelijke bron. Er wordt geen tweede kopie opgeslagen.</p>';
        if ($state!=='available') {
            $message=match($state) {
                'no_source'=>'Geen geverifieerde 12Build-bronkoppeling voor deze lead.',
                'restricted'=>'Voor inzage in 12Build-brondocumenten is het bestaande Marketing-leesrecht vereist.',
                'unverified'=>'De bronkoppeling of het brondocumentregister is nog niet geverifieerd.',
                default=>'Gekoppelde brondocumenten zijn tijdelijk niet beschikbaar.',
            };
            return $html.'<p>'.$h($message).'</p></section></div>';
        }
        $html.='</section>';
        foreach($data['sources'] as $source) {
            $id=$source['external_id'];
            $html.='<section class="office-dossier-panel"><h3>12Build-aanvraag #'.$h($id).'</h3>'
                .'<p><a href="'.$h(OfficeMount::route('marketing/12build',['aanvraag'=>$id])).'">Bronaanvraag openen</a></p></section>'
                .OfficeMarketingTwelveBuildDetails::render($source['details'],true);
        }
        return $html.'</div>';
    }
}
