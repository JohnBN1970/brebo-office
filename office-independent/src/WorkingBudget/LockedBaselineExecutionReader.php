<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;

use DomainException;
use PDO;
use Brebo\Office\Calculation\OfficeCalcExecutionSnapshot;

require_once dirname(__DIR__).'/Calculation/OfficeCalcExecutionSnapshot.php';

/** Read through the accepted immutable quote binding. The enclosing project reader owns ACL. */
final class LockedBaselineExecutionReader
{
    public function __construct(private readonly PDO $db) {}

    public function forBaseline(int $project,int $baseline,array $baselineLines): ?array
    {
        if ($project<1||$baseline<1) throw new DomainException('Ongeldige werkbegrotingsbron.');
        // Old installations/baselines are still readable. Never substitute current Calc rows.
        if (!self::columns($this->db,'office_calc_crm_acceptance_transfers',['crm_opportunity_id','accepted_revision','calculation_id'])) return null;
        $q=$this->db->prepare('SELECT t.crm_opportunity_id,t.accepted_revision,t.calculation_id FROM office_calc_work_budget_baselines b
            JOIN office_calc_crm_acceptance_transfers t ON t.id=b.acceptance_transfer_id
            WHERE b.id=? AND t.office_project_id=? AND b.locked_at IS NOT NULL');
        $q->execute([$baseline,$project]);$transfers=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($transfers)!==1) throw new DomainException('Unieke vergrendelde uitvoeringsbron ontbreekt.');
        $transfer=$transfers[0];$reference=(string)$transfer['accepted_revision'];
        if (!preg_match('/^quotation-([1-9][0-9]{0,18})-v([1-9][0-9]{0,8})-([a-f0-9]{64})$/D',$reference,$match)) {
            if (str_starts_with($reference,'quotation-')) throw new DomainException('De geaccepteerde offerteverwijzing is beschadigd.');
            return null;
        }
        $q=$this->db->prepare('SELECT b.cost_json,b.cost_sha256,b.draft_id,b.calculation_version,
                v.snapshot_json,v.snapshot_sha256,n.snapshot_sha256 AS issued_snapshot_sha256,
                c.id AS native_id,cv.id AS native_version
            FROM office_quotation_budget_bindings b
            JOIN office_quotation_versions v ON v.quotation_id=b.quotation_id AND v.version=b.quotation_version
            JOIN office_order_quotation_numbers n ON n.quotation_id=b.quotation_id AND n.quotation_version=b.quotation_version AND n.calculation_version=b.calculation_version
            JOIN office_order_number_series s ON s.id=n.series_id AND s.calculation_id=?
            JOIN office_calc_crm_drafts d ON d.id=b.draft_id AND d.opportunity_id=b.opportunity_id AND d.calculation_id=s.calculation_id
            JOIN calculations c ON c.office_calculation_id=s.calculation_id
            JOIN calculation_versions cv ON cv.calculation_id=c.id AND cv.version_no=b.calculation_version
            WHERE b.opportunity_id=? AND b.quotation_id=? AND b.quotation_version=?');
        $q->execute([$transfer['calculation_id'],$transfer['crm_opportunity_id'],$match[1],$match[2]]);$matches=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($matches)!==1) throw new DomainException('De exacte uitgegeven offertebron is niet beschikbaar.');
        $source=$matches[0];
        if (!hash_equals($match[3],(string)$source['cost_sha256'])
            || !hash_equals($match[3],hash('sha256',(string)$source['cost_json']))
            || !hash_equals((string)$source['snapshot_sha256'],hash('sha256',(string)$source['snapshot_json']))
            || !hash_equals((string)$source['issued_snapshot_sha256'],(string)$source['snapshot_sha256']))
            throw new DomainException('De geaccepteerde uitvoeringsbronhash komt niet overeen.');
        try {
            $cost=json_decode((string)$source['cost_json'],true,512,JSON_THROW_ON_ERROR);
            $quote=json_decode((string)$source['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) { throw new DomainException('De vastgelegde uitvoeringsbron is onleesbaar.',0,$error); }
        if (!is_array($cost)||!is_array($quote)||($cost['native_calculation_id']??null)!==(int)$source['native_id']
            || ($cost['native_version_id']??null)!==(int)$source['native_version']||!is_array($cost['lines']??null)) throw new DomainException('De uitvoering hoort niet bij deze calculatieversie.');
        if (!array_key_exists('execution_snapshot',$cost)) {
            if (array_key_exists('execution_snapshot_schema',$quote)) throw new DomainException('De nieuwe offerte mist de verplichte uitvoeringsgrondslag.');
            return null;
        }
        if (($quote['execution_snapshot_schema']??null)!==1 || !is_array($cost['execution_snapshot'])||!is_string($cost['source_hash']??null))
            throw new DomainException('Onbekend of beschadigd uitvoeringsbroncontract.');
        $execution=OfficeCalcExecutionSnapshot::validate($cost['execution_snapshot'],$cost['lines'],$cost['source_hash']);
        $actual=[];
        foreach ($baselineLines as $line) {
            $id=$line['code']??$line['source_line_id']??null;
            if (!is_string($id)||isset($actual[$id])) throw new DomainException('Dubbele of ontbrekende begrotingsbronregel.');
            $actual[$id]=$line;
        }
        if (count($actual)!==count($cost['lines'])) throw new DomainException('Begroting en uitvoeringsbron bevatten verschillende regels.');
        foreach ($cost['lines'] as $line) {
            $stored=$actual[$line['line_id']]??null;
            if ($stored===null || ($stored['cost_type']??null)!==$line['cost_type']) throw new DomainException('Begrotingsregel hoort bij een andere uitvoeringsbron.');
            foreach (['quantity_decimal','unit_cost_decimal'] as $field)
                if (!is_string($stored[$field]??null)||bccomp($stored[$field],$line[$field],4)!==0) throw new DomainException('Exacte begrotingshoeveelheid of prijs verschilt van de offertebron.');
            $total=bcmul($line['quantity_decimal'],$line['unit_cost_decimal'],8);
            $cents=bcadd(bcmul($total,'100',8),'0.5',0);
            $storedCents=$stored['baseline_cents']??$stored['budget_cents']??null;
            if ((!is_string($storedCents)&&!is_int($storedCents)) || !preg_match('/^(0|[1-9][0-9]*)$/D',(string)$storedCents)
                || bccomp((string)$storedCents,$cents,0)!==0
                || !is_string($stored['budget_decimal']??null)||bccomp($stored['budget_decimal'],$total,4)!==0)
                throw new DomainException('Begrotingsbedrag verschilt van de uitgegeven uitvoeringsbron.');
        }
        return $execution;
    }

    public static function columns(PDO $db,string $table,array $required): bool
    {
        if (!in_array($table,['office_calc_crm_acceptance_transfers','office_calc_work_budget_lines'],true)) throw new DomainException('Onbekende begrotingstabel.');
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite') $columns=array_column($db->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC),'name');
        else {
            $q=$db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');$q->execute([$table]);$columns=$q->fetchAll(PDO::FETCH_COLUMN);
        }
        return count(array_intersect($required,$columns))===count($required);
    }
}
