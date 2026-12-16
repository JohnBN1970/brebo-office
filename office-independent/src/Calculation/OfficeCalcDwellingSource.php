<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;
use PDO;

require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
require_once __DIR__.'/OfficeCalcBuildingRecipe.php';
require_once __DIR__.'/../Buildings/OfficeBuildingDwellingRepository.php';

/** Native dwelling identities, selected explicitly for one reviewed recipe snapshot. */
final class OfficeCalcDwellingSource
{
    public function __construct(private readonly PDO $db) {}

    public static function available(): bool
    {
        return getenv('OFFICE_TEST_BUILDING_DWELLINGS_SCHEMA_VERIFIED') === 'enabled'
            && getenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED') === 'enabled'
            && getenv('OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED') === 'enabled';
    }

    public function choicesForElement(int $draft, int $actor, int $element, callable $rights): array
    {
        return $this->choices($draft, $actor, $element, $rights, false);
    }

    /** Called under the canonical draft transaction; request data cannot supply source identities or labels. */
    public function bind(int $draft, int $actor, int $element, array $request, callable $rights): ?array
    {
        if (!$this->db->inTransaction()) throw new DomainException('Woningselectie vereist de bestaande calculatietransactie.');
        if (($request['form_contract'] ?? '') === '1' && !array_key_exists('form_complete', $request))
            throw new DomainException('Het formulier is onvolledig ontvangen. Er is niets opgeslagen.');
        if (($request['mode'] ?? '') === 'source') return null;
        if (($request['mode'] ?? '') !== 'selection') throw new DomainException('Kies gebouwbron of concrete woningen.');
        if (($request['form_contract'] ?? '') === '1' && ($request['form_complete'] ?? '') !== '1')
            throw new DomainException('Het formulier is onvolledig ontvangen. Gebruik minder woningen of regelafwijkingen per recept. Er is niets opgeslagen.');
        $choices = $this->choices($draft, $actor, $element, $rights, true);
        $expected = ($request['review_current_source'] ?? '') === '1' ? ($request['review_source_hash'] ?? null) : ($request['source_hash'] ?? null);
        if (!is_string($expected) || !hash_equals($choices['source_hash'], $expected))
            throw new DomainException('De woningbron is gewijzigd. Controleer de actuele woningen en pas de selectie opnieuw toe.');
        $base = OfficeCalcBuildingRecipe::number($request['quantity_per_dwelling'] ?? null, 'hoeveelheid per woning');
        $objects = $request['objects'] ?? (($request['form_contract'] ?? '') === '1' ? [] : null);
        if (!is_array($objects) || count($objects) > 500) throw new DomainException('Selecteer maximaal 500 bestaande woningen per recept.');
        $byId = array_column($choices['dwellings'], null, 'id');
        $selected = [];
        foreach ($objects as $key => $object) {
            if (!is_array($object)) throw new DomainException('Ongeldige woningselectie.');
            if (!in_array($object['selected'] ?? null, ['1',1,true], true)) continue;
            $id = filter_var($key, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if (!is_int($id) || (string)$id !== (string)$key || !isset($byId[$id]) || isset($selected[$id]))
                throw new DomainException('Een geselecteerde woning hoort niet bij het actieve gebouw en woningtype.');
            $quantity = $object['quantity'] ?? null;
            $quantity = $quantity === null || $quantity === '' ? null : OfficeCalcBuildingRecipe::number($quantity, 'afwijkend aantal in woning');
            $reason = $object['reason'] ?? '';
            if (!is_string($reason) || mb_strlen(trim($reason)) > 500) throw new DomainException('Woningtoelichting is te lang.');
            $lineQuantities = $object['line_quantities'] ?? [];
            if (!is_array($lineQuantities) || count($lineQuantities)>40) throw new DomainException('Ongeldige regelafwijkingen per woning.');
            $overrides = [];
            foreach ($lineQuantities as $line => $value) {
                if (!is_string($line) || !preg_match('/^[A-Za-z0-9_-]{1,24}$/D', $line)) throw new DomainException('Ongeldige receptregel bij woningafwijking.');
                if ($value !== null && $value !== '') $overrides[$line] = OfficeCalcBuildingRecipe::number($value, 'netto regelhoeveelheid per woning');
            }
            $addKey = $object['add_line_key'] ?? '';
            $addQuantity = $object['add_line_quantity'] ?? '';
            if ($addKey !== '' || $addQuantity !== '') {
                if (!is_string($addKey) || !preg_match('/^[A-Za-z0-9_-]{1,24}$/D', $addKey) || $addQuantity === '')
                    throw new DomainException('Kies bij een nieuwe woningafwijking zowel de receptregel als een netto hoeveelheid.');
                $overrides[$addKey] = OfficeCalcBuildingRecipe::number($addQuantity, 'nieuwe netto woningregelhoeveelheid');
            }
            ksort($overrides, SORT_STRING);
            $selected[$id] = ['dwelling_id'=>$id,'selected'=>'1','dwelling_code'=>$byId[$id]['code'],
                'dwelling_revision'=>$byId[$id]['revision'],'quantity'=>$quantity,'reason'=>trim($reason),'line_quantities'=>$overrides];
        }
        ksort($selected, SORT_NUMERIC);
        return ['schema'=>1,'mode'=>'selection','building_id'=>$choices['building_id'],'housing_type_id'=>$choices['housing_type_id'],
            'element_id'=>$element,'element_revision'=>$choices['element_revision'],'source_hash'=>$choices['source_hash'],
            'quantity_per_dwelling'=>$base,'objects'=>$selected];
    }

    private function choices(int $draft, int $actor, int $element, callable $rights, bool $lock): array
    {
        if (!self::available()) throw new DomainException('Het bestaande woningregister is nog niet vrijgegeven.');
        (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor, $draft, $rights);
        $suffix = $lock && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? ' FOR UPDATE' : '';
        $q=$this->db->prepare('SELECT e.id,e.building_id,e.housing_type_id,e.revision,e.quantity,e.unit,b.active,h.code,h.name
            FROM office_building_elements e
            JOIN office_crm_deal_buildings x ON x.building_id=e.building_id
            JOIN office_calc_crm_drafts d ON d.opportunity_id=x.opportunity_id
            JOIN office_buildings b ON b.id=e.building_id AND b.active=1
            JOIN office_housing_types h ON h.id=e.housing_type_id AND h.building_id=b.id
            JOIN office_building_register_grants g ON g.building_id=b.id AND g.operator_id=?
            JOIN office_operator_accounts a ON a.id=g.operator_id AND a.active=1
            WHERE d.id=? AND e.id=?'.$suffix);
        $q->execute([$actor,$draft,$element]);
        $elementRow=$q->fetch(PDO::FETCH_ASSOC);
        if (!$elementRow) throw new DomainException('Woningselectie vereist een woningtype bij dit Deal-bouwdeel en afzonderlijk gebouwregisterrecht.');
        $q=$this->db->prepare('SELECT id,dwelling_code,house_number,floor_label,housing_type_id,active FROM office_building_dwellings
            WHERE building_id=? AND housing_type_id=? ORDER BY id'.$suffix);
        $q->execute([$elementRow['building_id'],$elementRow['housing_type_id']]);
        $fingerprints=[]; $dwellings=[];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $revision=\Brebo\Office\Buildings\OfficeBuildingDwellingRepository::revision($row);
            $fingerprints[]=['id'=>(int)$row['id'],'revision'=>$revision];
            if ((int)$row['active']===1) $dwellings[]=['id'=>(int)$row['id'],'code'=>(string)$row['dwelling_code'],'revision'=>$revision];
        }
        // Normalize PDO scalar types so the UI fingerprint equals the locked read.
        $identity=[];
        foreach ($elementRow as $key=>$value) $identity[$key]=$value===null?null:(string)$value;
        $hash=hash('sha256',json_encode([$identity,$fingerprints],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        return ['available'=>true,'source_hash'=>$hash,'building_id'=>(int)$elementRow['building_id'],
            'housing_type_id'=>(int)$elementRow['housing_type_id'],'element_id'=>$element,'element_revision'=>(int)$elementRow['revision'],
            'unit'=>(string)$elementRow['unit'],'dwellings'=>$dwellings,
            'notice'=>'Kies concrete woningen en leg de hoeveelheid per woning expliciet vast. Het bouwdeeltotaal en projectaantal worden niet als vermenigvuldiger gebruikt.'];
    }
}
