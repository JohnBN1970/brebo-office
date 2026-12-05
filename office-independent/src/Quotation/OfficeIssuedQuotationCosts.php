<?php
declare(strict_types=1);
namespace Brebo\Office\Quotation;

use Brebo\Office\Calculation\OfficeCalcDecimalBudgetMapper;
use DomainException;
use PDO;

final class OfficeIssuedQuotationCosts
{
    /** Deal lock is held by the transfer service. Never source costs from the current workbench. */
    public static function read(PDO $db,int $deal,int $quotation,int $version): array
    {
        if (!$db->inTransaction()) throw new DomainException('Transactie vereist.');
        $lock=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$db->prepare('SELECT b.cost_json,b.cost_sha256,c.id AS native_id,v.id AS native_version
            FROM office_quotation_budget_bindings b
            JOIN office_order_quotation_numbers n ON n.quotation_id=b.quotation_id AND n.quotation_version=b.quotation_version
                AND n.calculation_version=b.calculation_version
            JOIN office_calc_crm_drafts d ON d.id=b.draft_id AND d.opportunity_id=b.opportunity_id
            JOIN office_order_number_series s ON s.id=n.series_id AND s.calculation_id=d.calculation_id
            JOIN calculations c ON c.office_calculation_id=s.calculation_id
            JOIN calculation_versions v ON v.calculation_id=c.id AND v.version_no=b.calculation_version
            WHERE b.opportunity_id=? AND b.quotation_id=? AND b.quotation_version=?'.$lock);
        $q->execute([$deal,$quotation,$version]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==1) throw new DomainException('Unieke kostengrondslag ontbreekt.');
        $row=$rows[0];
        if (!hash_equals($row['cost_sha256'],hash('sha256',$row['cost_json']))) throw new DomainException('Kostengrondslag gewijzigd.');
        $snapshot=json_decode($row['cost_json'],true,512,JSON_THROW_ON_ERROR);
        if (($snapshot['native_calculation_id']??null)!==(int)$row['native_id']
            || ($snapshot['native_version_id']??null)!==(int)$row['native_version']
            || empty($snapshot['lines']) || !is_array($snapshot['lines'])) throw new DomainException('Ongeldige calculatieversie.');
        require_once dirname(__DIR__).'/Calculation/OfficeCalcDecimalBudgetMapper.php';
        $result=[];
        foreach ($snapshot['lines'] as $line) {
            $scope=array_key_exists('building_id',$line)?['building_id'=>$line['building_id']]:null;
            $items=OfficeCalcDecimalBudgetMapper::map($line['line_id'],$line['quantity_decimal'],
                [$line['cost_type']=>$line['unit_cost_decimal']],$line['activity_ref']??null,$scope);
            $item=$items[0];
            $item['line_id']=$line['line_id'];
            $result[]=$item;
        }
        return $result;
    }
}
