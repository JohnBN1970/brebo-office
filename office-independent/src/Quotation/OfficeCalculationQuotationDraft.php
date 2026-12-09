<?php
declare(strict_types=1);
namespace Brebo\Office\Quotation;

use DomainException;
use PDO;

require_once __DIR__.'/OfficeQuotationTermSchedule.php';

/**
 * Creates one quotation draft for an exact native calculation revision.
 * No approval, O-number, dispatch, or project transfer is performed here.
 */
final class OfficeCalculationQuotationDraft
{
    public static function create(PDO $db, int $dealId, int $draftId, int $versionNo, int $actor): int
    {
        if (min($dealId, $draftId, $versionNo, $actor) < 1 || $db->inTransaction()) {
            throw new DomainException('Ongeldige offertebron of transactie.');
        }
        $db->beginTransaction();
        try {
            $q = $db->prepare('SELECT d.calculation_id, o.relation_id,o.contact_id,o.title,o.currency, c.id AS native_id, v.id AS version_id,v.direct_cost
                FROM office_calc_crm_drafts d
                JOIN office_crm_opportunities o ON o.id=d.opportunity_id
                JOIN calculations c ON c.office_calculation_id=d.calculation_id
                JOIN calculation_versions v ON v.calculation_id=c.id AND v.version_no=?
                JOIN office_operator_accounts a ON a.id=? AND a.active=1 AND a.can_edit_crm=1
                WHERE d.id=? AND d.opportunity_id=? AND d.project_id IS NULL AND c.office_project_id IS NULL AND o.status=\'open\'
                  AND (d.created_by=a.id OR EXISTS (SELECT 1 FROM office_calc_crm_draft_collaborators k WHERE k.draft_id=d.id AND k.operator_id=a.id)) FOR UPDATE');
            $q->execute([$versionNo, $actor, $draftId, $dealId]);
            $sources = $q->fetchAll(PDO::FETCH_ASSOC);
            if (count($sources) !== 1) throw new DomainException('Unieke calculatiebron niet beschikbaar.');
            $source = $sources[0];

            $existing = $db->prepare('SELECT b.quotation_id FROM office_quotation_budget_bindings b
                JOIN office_quotations q ON q.id=b.quotation_id
                WHERE b.opportunity_id=? AND b.draft_id=? AND b.calculation_version=? AND q.status=\'draft\'
                ORDER BY b.quotation_id LIMIT 1 FOR UPDATE');
            $existing->execute([$dealId,$draftId,$versionNo]);
            $found=$existing->fetchColumn();
            if ($found !== false) {
                $db->commit();
                return (int)$found;
            }

            $lines=$db->prepare('SELECT id,description,quantity,labour_unit_cost,material_unit_cost,equipment_unit_cost,subcontracting_unit_cost,other_unit_cost FROM calculation_lines WHERE version_id=? ORDER BY sort_order,id');
            $lines->execute([(int)$source['version_id']]);
            $rows=$lines->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) throw new DomainException('Geen calculatieregels.');
            $types=['labour_unit_cost'=>'labor','material_unit_cost'=>'material','equipment_unit_cost'=>'equipment','subcontracting_unit_cost'=>'subcontract','other_unit_cost'=>'other'];
            $costLines=[];$sum='0.00000000';
            foreach ($rows as $line) {
                $quantity=(string)$line['quantity'];
                if (!preg_match('/^(?:0|[1-9][0-9]{0,7})(?:\\.[0-9]{1,4})?$/D',$quantity) || bccomp($quantity,'0',4)<=0) {
                    throw new DomainException('Ongeldige hoeveelheid in calculatiebron.');
                }
                foreach ($types as $field=>$kind) {
                    $unit=(string)($line[$field]??'0');
                    if (!preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\\.[0-9]{1,4})?$/D',$unit)) throw new DomainException('Ongeldige kostprijs in calculatiebron.');
                    if (bccomp($unit,'0',4)===0) continue;
                    $costLines[]=[
                        'line_id'=>(string)$line['id'].'-'.$kind,
                        'quantity_decimal'=>$quantity,
                        'cost_type'=>$kind,
                        'unit_cost_decimal'=>$unit,
                        'description'=>(string)$line['description']
                    ];
                    $sum=bcadd($sum,bcmul($quantity,$unit,8),8);
                }
            }
            if ($costLines===[] || bccomp($sum,(string)$source['direct_cost'],4)!==0) {
                throw new DomainException('Kostprijscontrole mislukt.');
            }
            $costJson=json_encode(['native_calculation_id'=>(int)$source['native_id'],'native_version_id'=>(int)$source['version_id'],'lines'=>$costLines],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            $snapshotJson=json_encode([
                'source'=>['deal_id'=>$dealId,'draft_id'=>$draftId,'calculation_version'=>$versionNo],
                'title'=>(string)$source['title'],
                'currency'=>(string)$source['currency'],
                'direct_cost_ex_vat'=>(string)$source['direct_cost'],
                'commercial_sale_price_ex_vat'=>null,
                'status'=>'draft',
                'lines'=>array_map(static fn(array $line):array=>['description'=>(string)$line['description'],'quantity'=>(string)$line['quantity']],$rows)
            ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            $create=$db->prepare('INSERT INTO office_quotations (relation_id,opportunity_id,contact_id,calculation_id,calculation_version,quotation_type,title,status,currency,version,created_by) VALUES (?,?,?,?,?,\'project\',?,\'draft\',?,1,?)');
            $create->execute([(int)$source['relation_id'],$dealId,$source['contact_id'],(int)$source['calculation_id'],$versionNo,(string)$source['title'],(string)$source['currency'],$actor]);
            $quotationId=(int)$db->lastInsertId();
            $version=$db->prepare('INSERT INTO office_quotation_versions (quotation_id,version,snapshot_json,snapshot_sha256,created_by) VALUES (?,1,?,?,?)');
            $version->execute([$quotationId,$snapshotJson,hash('sha256',$snapshotJson),$actor]);
            $binding=$db->prepare('INSERT INTO office_quotation_budget_bindings (quotation_id,quotation_version,opportunity_id,draft_id,calculation_version,cost_json,cost_sha256) VALUES (?,1,?,?,?,?,?)');
            $binding->execute([$quotationId,$dealId,$draftId,$versionNo,$costJson,hash('sha256',$costJson)]);
            $db->commit();
            return $quotationId;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
    /** Each commercial change creates a new quotation version; cost snapshot stays byte-identical. */
    public static function setSalePrice(PDO $db,int $dealId,int $quotationId,int $version,int $actor,string $price,?string $termInput=null): int
    {
        if (min($dealId,$quotationId,$version,$actor)<1 || $db->inTransaction()
            || !preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\\.[0-9]{1,2})?$/D',$price)) {
            throw new DomainException('Ongeldige commerciële verkoopprijs.');
        }
        $cents=(int)bcmul($price,'100',0);
        $db->beginTransaction();
        try {
            $row=self::lockDraftVersion($db,$dealId,$quotationId,$version,$actor);
            $snapshot=json_decode($row['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
            if (!is_array($snapshot)) throw new DomainException('Ongeldige offerteversie.');
            $snapshot['commercial_sale_price_ex_vat']=bcadd($price,'0',2);
            // Acceptance and project transfer read this exact integer-cents field from the issued snapshot.
            $snapshot['amount_ex_vat_cents']=$cents;
            if ($termInput !== null) {
                $schedule = OfficeQuotationTermSchedule::parse($termInput);
                if ($schedule) $snapshot['term_schedule'] = $schedule;
                else unset($snapshot['term_schedule']);
            }
            $next=$version+1;
            $json=json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            $v=$db->prepare('INSERT INTO office_quotation_versions (quotation_id,version,snapshot_json,snapshot_sha256,created_by) VALUES (?,?,?,?,?)');
            $v->execute([$quotationId,$next,$json,hash('sha256',$json),$actor]);
            $binding=$db->prepare('INSERT INTO office_quotation_budget_bindings (quotation_id,quotation_version,opportunity_id,draft_id,calculation_version,cost_json,cost_sha256) VALUES (?,?,?,?,?,?,?)');
            $binding->execute([$quotationId,$next,$dealId,$row['draft_id'],$row['calculation_version'],$row['cost_json'],$row['cost_sha256']]);
            $update=$db->prepare('UPDATE office_quotations SET version=?,amount_ex_vat_cents=?,updated_at=NOW() WHERE id=? AND opportunity_id=? AND status=\'draft\' AND version=?');
            $update->execute([$next,$cents,$quotationId,$dealId,$version]);
            if ($update->rowCount()!==1) throw new DomainException('Offerteversie is inmiddels gewijzigd.');
            $db->commit();
            return $next;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    public static function approve(PDO $db, int $dealId, int $quotationId, int $version, int $actor): void
    {
        if (min($dealId,$quotationId,$version,$actor)<1 || $db->inTransaction()) {
            throw new DomainException('Ongeldige offertegoedkeuring.');
        }
        $db->beginTransaction();
        try {
            $row = self::lockDraftVersion($db,$dealId,$quotationId,$version,$actor);
            if (!in_array($row['stage'], ['proposal','negotiation'], true)) {
                throw new DomainException('De Deal moet in de offerte- of onderhandelingsfase staan.');
            }
            if (in_array($actor, [(int)$row['quotation_creator'], (int)$row['version_creator']], true)) {
                throw new DomainException('Een andere bevoegde medewerker moet deze offerteversie goedkeuren.');
            }
            $snapshot = json_decode($row['snapshot_json'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_int($snapshot['amount_ex_vat_cents'] ?? null) || $snapshot['amount_ex_vat_cents'] < 1
                || (string)$snapshot['amount_ex_vat_cents'] !== (string)$row['amount_ex_vat_cents']) {
                throw new DomainException('Leg eerst een geldige verkoopprijs vast.');
            }
            $update = $db->prepare("UPDATE office_quotations SET status='approved', calculation_id=?, approved_by=?, approved_at=CURRENT_TIMESTAMP
                WHERE id=? AND opportunity_id=? AND version=? AND status='draft'");
            $update->execute([$row['office_calculation_id'],$actor,$quotationId,$dealId,$version]);
            if ($update->rowCount() !== 1) throw new DomainException('Offerteversie is inmiddels gewijzigd.');
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    private static function lockDraftVersion(PDO $db, int $dealId, int $quotationId, int $version, int $actor): array
    {
        $source = $db->prepare("SELECT v.snapshot_json,v.snapshot_sha256,b.draft_id,b.calculation_version,b.cost_json,b.cost_sha256,
                q.created_by AS quotation_creator,v.created_by AS version_creator,q.amount_ex_vat_cents,o.stage,
                d.calculation_id AS office_calculation_id,c.id AS native_id,cv.id AS native_version_id
            FROM office_quotations q
            JOIN office_crm_opportunities o ON o.id=q.opportunity_id AND o.status='open' AND o.relation_id=q.relation_id
            JOIN office_quotation_versions v ON v.quotation_id=q.id AND v.version=q.version
            JOIN office_quotation_budget_bindings b ON b.quotation_id=v.quotation_id AND b.quotation_version=v.version
              AND b.opportunity_id=q.opportunity_id AND b.calculation_version=q.calculation_version
            JOIN office_calc_crm_drafts d ON d.id=b.draft_id AND d.opportunity_id=b.opportunity_id AND d.project_id IS NULL
            JOIN calculations c ON c.office_calculation_id=d.calculation_id AND c.office_project_id IS NULL
            JOIN calculation_versions cv ON cv.calculation_id=c.id AND cv.version_no=b.calculation_version
            JOIN office_operator_accounts a ON a.id=? AND a.active=1 AND a.can_edit_crm=1
            WHERE q.id=? AND q.opportunity_id=? AND q.version=? AND q.status='draft' AND q.calculation_id IN (d.calculation_id,c.id)
              AND (d.created_by=a.id OR EXISTS (SELECT 1 FROM office_calc_crm_draft_collaborators k WHERE k.draft_id=d.id AND k.operator_id=a.id)) FOR UPDATE");
        $source->execute([$actor,$quotationId,$dealId,$version]);
        $rows = $source->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) throw new DomainException('Actuele conceptofferte of bevoegdheid ontbreekt.');
        $row = $rows[0];
        if (!hash_equals((string)$row['snapshot_sha256'],hash('sha256',(string)$row['snapshot_json']))
            || !hash_equals((string)$row['cost_sha256'],hash('sha256',(string)$row['cost_json']))) {
            throw new DomainException('Offertebronintegriteit mislukt.');
        }
        $cost = json_decode($row['cost_json'], true, 512, JSON_THROW_ON_ERROR);
        if (($cost['native_calculation_id'] ?? null) !== (int)$row['native_id']
            || ($cost['native_version_id'] ?? null) !== (int)$row['native_version_id']) {
            throw new DomainException('Kostengrondslag hoort niet bij deze calculatieversie.');
        }
        return $row;
    }
}
