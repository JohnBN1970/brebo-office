<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use InvalidArgumentException;
require_once __DIR__.'/OfficeMaintenancePolicy.php';
require_once __DIR__.'/OfficeMaintenanceOptimization.php';
require_once __DIR__.'/OfficeMaintenanceDmjop.php';
require_once __DIR__.'/OfficeMaintenanceSubsidies.php';

/** Typed, versioned inspection input. No licensed NEN catalogue or scoring matrix is embedded. */
final class OfficeMaintenanceInput
{
    public const MAX_CENTS = 1000000000000;

    public static function defaults(int $startYear): array
    {
        self::integer($startYear, 'startjaar', 1900, 2200);
        $scenarios = [];
        foreach ([['basis', 'Technische basis', 'basis', 0], ['risico', 'Risico eerst', 'risk', 0],
            ['spreiden', 'Kosten spreiden', 'balanced', 1], ['duurzaam', 'Onderhoud en verbetering', 'sustainable', 0]] as [$id, $name, $mode, $shift]) {
            $scenarios[] = ['id'=>$id, 'name'=>$name, 'description'=>'', 'mode'=>$mode,
                'annual_budget_cents'=>0, 'year_shift'=>$shift, 'measure_overrides'=>[]];
        }
        return ['schema_version'=>1, 'settings'=>[
            'title'=>'Meerjarenonderhoudsplan', 'start_year'=>$startYear, 'horizon'=>30, 'price_year'=>$startYear,
            'indexation_bps'=>0, 'interest_bps'=>0, 'discount_bps'=>0, 'opening_balance_cents'=>0,
            'annual_contribution_cents'=>0, 'minimum_balance_cents'=>0, 'contribution_growth_bps'=>0,
            'area_m2'=>0.0, 'unit_count'=>0, 'include_vat'=>true,
            'estimate_rounding_euros'=>100,
            'norm_part1'=>'NEN 2767-1+C1:2019', 'norm_part2'=>'NEN 2767-2:2025', 'classification_version'=>'',
        ], 'elements'=>[], 'defects'=>[], 'measures'=>[], 'allocation_keys'=>[], 'scenarios'=>$scenarios, 'cost_factors'=>[]];
    }

    public static function validate(array $dossier): array
    {
        if (isset($dossier['schema_version']) && $dossier['schema_version'] !== 1) self::fail('Onbekende dossierversie.');
        if (!is_array($dossier['settings'] ?? null)) self::fail('Planuitgangspunten ontbreken.');
        $raw = $dossier['settings'];
        $year = self::integer($raw['start_year'] ?? null, 'startjaar', 1900, 2200);
        $settings = array_replace(self::defaults($year)['settings'], $raw);
        $estimateRounding = self::integer($settings['estimate_rounding_euros'], 'weergaveafronding', 1, 1000);
        if (!in_array($estimateRounding, [1,100,1000], true)) self::fail('Kies een weergaveafronding van 1, 100 of 1000 euro.');
        $out = ['schema_version'=>1, 'settings'=>[
            'title'=>self::string($settings['title'], 'plantitel', 255, true),
            'start_year'=>$year,
            'horizon'=>self::integer($settings['horizon'], 'planperiode', 1, 60),
            'price_year'=>self::integer($settings['price_year'], 'prijspeiljaar', 1900, 2260),
            'indexation_bps'=>self::integer($settings['indexation_bps'], 'kostenindex', -2000, 2000),
            'interest_bps'=>self::integer($settings['interest_bps'], 'fondsrente', -2000, 2000),
            'discount_bps'=>self::integer($settings['discount_bps'], 'discontovoet', -2000, 2000),
            'opening_balance_cents'=>self::integer($settings['opening_balance_cents'], 'beginreserve', 0, self::MAX_CENTS),
            'annual_contribution_cents'=>self::integer($settings['annual_contribution_cents'], 'jaarlijkse storting', 0, self::MAX_CENTS),
            'minimum_balance_cents'=>self::integer($settings['minimum_balance_cents'], 'minimumreserve', 0, self::MAX_CENTS),
            'contribution_growth_bps'=>self::integer($settings['contribution_growth_bps'], 'groei storting', -2000, 2000),
            'area_m2'=>self::number($settings['area_m2'], 'oppervlakte', 0, 100000000),
            'unit_count'=>self::integer($settings['unit_count'], 'aantal eenheden', 0, 1000000),
            'include_vat'=>self::boolean($settings['include_vat'], 'btw-keuze'),
            // Presentation only; financial calculation remains in exact cents.
            'estimate_rounding_euros'=>$estimateRounding,
            'norm_part1'=>self::string($settings['norm_part1'], 'normeditie deel 1', 100, true),
            'norm_part2'=>self::string($settings['norm_part2'], 'normeditie deel 2', 100, true),
            'classification_version'=>self::string($settings['classification_version'], 'classificatieversie', 100),
        ], 'elements'=>[], 'defects'=>[], 'measures'=>[], 'allocation_keys'=>[], 'scenarios'=>[], 'cost_factors'=>[]];
        if (array_key_exists('maintenance_policy',$dossier)) $out['maintenance_policy']=OfficeMaintenancePolicy::validate($dossier['maintenance_policy']);
        $elements = [];
        $codes = [];
        $sources = [];
        foreach (self::rows($dossier['elements'] ?? [], 'bouwdelen', 2000) as $row) {
            $id = self::uniqueId($row['id'] ?? null, $elements, 'bouwdeel');
            $code = self::string($row['code'] ?? '', 'bouwdeelcode', 100, true);
            if (isset($codes[$code])) self::fail('Een bouwdeelcode komt meerdere keren voor.');
            $codes[$code] = true;
            $source = self::optionalInteger($row['source_element_id'] ?? null, 'bronbouwdeel', 1, PHP_INT_MAX);
            if ($source !== null && isset($sources[$source])) self::fail('Een bronbouwdeel is al gekoppeld.');
            if ($source !== null) $sources[$source] = true;
            $coverage = self::choice($row['inspection_coverage'] ?? 'not_inspected', 'inspectiedekking', ['inspected','partial','not_inspected']);
            $score = self::optionalInteger($row['condition_score'] ?? null, 'conditiescore', 1, 6);
            $verified = self::boolean($row['condition_verified'] ?? false, 'scorebevestiging');
            $date = self::date($row['inspection_date'] ?? '');
            $inspector = self::string($row['inspector'] ?? '', 'inspecteur', 150);
            $reference = self::string($row['norm_reference'] ?? '', 'normbron', 500);
            $remarks = self::string($row['remarks'] ?? '', 'inspectietoelichting', 4000);
            if ($coverage === 'not_inspected' && ($score !== null || $verified)) self::fail('Een niet geïnspecteerd bouwdeel heeft geen conditiescore.');
            if ($verified && ($score === null || $coverage !== 'inspected' || $date === '' || $inspector === '' || $reference === '')) {
                self::fail('Bevestig een score pas na volledige inspectie, met inspecteur, datum en normbron.');
            }
            if ($coverage === 'partial' && $remarks === '') self::fail('Licht de beperking van een gedeeltelijke inspectie toe.');
            $element = ['id'=>$id, 'source_element_id'=>$source,
                'zone_id'=>self::optionalInteger($row['zone_id'] ?? null, 'zone', 1, PHP_INT_MAX),
                'zone'=>self::string($row['zone'] ?? '', 'zone', 150), 'code'=>$code,
                'name'=>self::string($row['name'] ?? '', 'bouwdeelnaam', 255, true),
                'classification'=>self::string($row['classification'] ?? '', 'classificatie', 100),
                'discipline'=>self::string($row['discipline'] ?? '', 'discipline', 100),
                'quantity'=>self::number($row['quantity'] ?? 0, 'hoeveelheid', 0, 100000000),
                'unit'=>self::string($row['unit'] ?? 'st', 'eenheid', 30, true),
                'replacement_cost_cents'=>self::integer($row['replacement_cost_cents'] ?? 0, 'vervangingswaarde', 0, self::MAX_CENTS),
                'condition_score'=>$score, 'condition_verified'=>$verified, 'inspection_date'=>$date,
                'inspector'=>$inspector, 'norm_reference'=>$reference, 'inspection_coverage'=>$coverage, 'remarks'=>$remarks];
            $elements[$id] = $element;
            $out['elements'][] = $element;
        }
        $defects = [];
        foreach (self::rows($dossier['defects'] ?? [], 'gebreken', 10000) as $row) {
            $id = self::uniqueId($row['id'] ?? null, $defects, 'gebrek');
            $elementId = self::reference($row['element_id'] ?? null, $elements, 'bouwdeel bij gebrek');
            $defect = ['id'=>$id, 'element_id'=>$elementId,
                'code'=>self::string($row['code'] ?? '', 'gebrekcode', 100),
                'description'=>self::string($row['description'] ?? '', 'gebrekomschrijving', 2000, true),
                'severity'=>self::choice($row['severity'] ?? null, 'ernst', ['gering','serieus','ernstig']),
                'intensity'=>self::choice($row['intensity'] ?? null, 'intensiteit', ['begin','gevorderd','eind']),
                'extent_percent'=>self::number($row['extent_percent'] ?? null, 'omvangpercentage', 0, 100),
                'extent_class'=>self::optionalInteger($row['extent_class'] ?? null, 'omvangklasse', 1, 5),
                'risk'=>self::choice($row['risk'] ?? 'medium', 'beleidsrisico', ['low','medium','high','critical']),
                'latest_year'=>self::optionalInteger($row['latest_year'] ?? null, 'uiterste gebrekjaar', 1900, 2260),
                'photo_document_id'=>self::optionalInteger($row['photo_document_id'] ?? null, 'fotodocument', 1, PHP_INT_MAX),
                'photo_caption'=>self::string($row['photo_caption'] ?? '', 'fotobijschrift', 500),
                'notes'=>self::string($row['notes'] ?? '', 'gebrektoelichting', 4000),
                'observed_quantity'=>self::optionalNumber($row['observed_quantity'] ?? null, 'gebrekkige hoeveelheid', 0, 100000000),
                'reference_quantity'=>self::optionalNumber($row['reference_quantity'] ?? null, 'referentiehoeveelheid', 0.000001, 100000000),
            ];
            if (($defect['observed_quantity'] === null) !== ($defect['reference_quantity'] === null)) self::fail('Vul de gebrekkige en referentiehoeveelheid samen in.');
            if ($defect['observed_quantity'] !== null && ($defect['observed_quantity'] > $defect['reference_quantity']
                || abs($defect['extent_percent'] - 100 * $defect['observed_quantity'] / $defect['reference_quantity']) > 0.011)) {
                self::fail('Omvangpercentage en referentiehoeveelheid komen niet overeen.');
            }
            if (isset($row['policy_assessment'])) {
                if (!isset($out['maintenance_policy'])) self::fail('Risicobeoordeling zonder beleidsprofiel.');
                $defect['policy_assessment']=OfficeMaintenancePolicy::assessment($row['policy_assessment'],$out['maintenance_policy']);
            }
            $defects[$id] = $defect;
            $out['defects'][] = $defect;
        }
        $keys = [];
        foreach (self::rows($dossier['allocation_keys'] ?? [], 'verdeelsleutels', 500) as $row) {
            $id = self::uniqueId($row['id'] ?? null, $keys, 'verdeelsleutel');
            $members = [];
            foreach (self::rows($row['members'] ?? [], 'aandelen', 2000) as $member) {
                $memberId = self::uniqueId($member['id'] ?? null, $members, 'aandeel');
                $members[$memberId] = ['id'=>$memberId, 'name'=>self::string($member['name'] ?? '', 'aandeelnaam', 150, true),
                    'weight'=>self::number($member['weight'] ?? null, 'aandeelgewicht', 0.000001, 1000000000)];
            }
            if ($members === []) self::fail('Een verdeelsleutel heeft ten minste één aandeel nodig.');
            $key = ['id'=>$id, 'name'=>self::string($row['name'] ?? '', 'verdeelsleutelnaam', 150, true), 'members'=>array_values($members)];
            $keys[$id] = $key;
            $out['allocation_keys'][] = $key;
        }
        $measures = [];
        foreach (self::rows($dossier['measures'] ?? [], 'maatregelen', 2000) as $row) {
            $id = self::uniqueId($row['id'] ?? null, $measures, 'maatregel');
            $elementId = self::reference($row['element_id'] ?? null, $elements, 'bouwdeel bij maatregel');
            $defectId = self::optionalReference($row['defect_id'] ?? null, $defects, 'gebrek bij maatregel');
            if ($defectId !== null && $defects[$defectId]['element_id'] !== $elementId) self::fail('Gebrek en maatregel horen bij verschillende bouwdelen.');
            $measure = ['id'=>$id, 'element_id'=>$elementId, 'defect_id'=>$defectId,
                'description'=>self::string($row['description'] ?? '', 'maatregelomschrijving', 2000, true),
                'kind'=>self::choice($row['kind'] ?? 'herstel', 'maatregelsoort', ['herstel','vervanging','preventief','verbetering']),
                'quantity'=>self::number($row['quantity'] ?? null, 'maatregelhoeveelheid', 0.000001, 100000000),
                'unit'=>self::string($row['unit'] ?? 'st', 'maatregel-eenheid', 30, true),
                'unit_cost_cents'=>self::integer($row['unit_cost_cents'] ?? null, 'eenheidsprijs', 0, self::MAX_CENTS),
                'vat_bps'=>self::integer($row['vat_bps'] ?? 2100, 'btw-percentage', 0, 10000),
                'first_year'=>self::integer($row['first_year'] ?? null, 'eerste uitvoeringsjaar', 1900, 2260),
                'cycle_years'=>self::integer($row['cycle_years'] ?? 0, 'onderhoudscyclus', 0, 100),
                'latest_year'=>self::optionalInteger($row['latest_year'] ?? null, 'uiterste maatregeljaar', 1900, 2260),
                'mandatory'=>self::boolean($row['mandatory'] ?? false, 'verplichte maatregel'),
                'allocation_key_id'=>self::optionalReference($row['allocation_key_id'] ?? null, $keys, 'verdeelsleutel bij maatregel'),
                'source'=>self::string($row['source'] ?? '', 'kostenbron', 500),
                'notes'=>self::string($row['notes'] ?? '', 'maatregeltoelichting', 4000)];
            if ($measure['quantity'] * $measure['unit_cost_cents'] > self::MAX_CENTS) self::fail('Het basisbedrag van een maatregel is te groot.');
            if(isset($row['year_advice']))$measure['year_advice']=OfficeMaintenanceScheduleAdvice::recorded($row['year_advice']);
            $measures[$id] = $measure;
            $out['measures'][] = $measure;
        }
        $scenarios = [];
        foreach (self::rows($dossier['scenarios'] ?? [], 'scenario’s', 20) as $row) {
            $id = self::uniqueId($row['id'] ?? null, $scenarios, 'scenario');
            $overrides = [];
            foreach (self::rows($row['measure_overrides'] ?? [], 'scenario-afwijkingen', 2000) as $override) {
                $measureId = self::reference($override['measure_id'] ?? null, $measures, 'scenariomaatregel');
                if (isset($overrides[$measureId])) self::fail('Een maatregel heeft meerdere afwijkingen in hetzelfde scenario.');
                $overrides[$measureId] = ['measure_id'=>$measureId,
                    'year'=>self::optionalInteger($override['year'] ?? null, 'scenariojaar', 1900, 2260),
                    'enabled'=>self::boolean($override['enabled'] ?? true, 'scenariokeuze'),
                    'cost_factor_bps'=>self::integer($override['cost_factor_bps'] ?? 10000, 'kostenfactor', 1, 100000)];
            }
            $scenario = ['id'=>$id, 'name'=>self::string($row['name'] ?? '', 'scenarionaam', 150, true),
                'description'=>self::string($row['description'] ?? '', 'scenariotoelichting', 4000),
                'mode'=>self::choice($row['mode'] ?? 'custom', 'scenariobeleid', ['basis','risk','balanced','sustainable','custom']),
                'annual_budget_cents'=>self::integer($row['annual_budget_cents'] ?? 0, 'jaarbudget', 0, self::MAX_CENTS),
                'year_shift'=>self::integer($row['year_shift'] ?? 0, 'jaarverschuiving', -20, 20),
                'measure_overrides'=>array_values($overrides)];
            if(isset($row['optimization'])){if($id==='basis')self::fail('De technische basis mag niet worden geoptimaliseerd.');$scenario['optimization']=OfficeMaintenanceOptimization::validate($row['optimization']);}
            $scenarios[$id] = $scenario;
            $out['scenarios'][] = $scenario;
        }
        if (!isset($scenarios['basis'])) self::fail('Het basisscenario ontbreekt.');
        $costFactors = [];
        foreach (self::rows($dossier['cost_factors'] ?? [], 'kostenfactoren', 100) as $row) {
            $id = self::uniqueId($row['id'] ?? null, $costFactors, 'kostenfactor');
            $scope = self::choice($row['scope'] ?? null, 'factorbereik', ['plan','measure','scenario']);
            $target = $row['target_id'] ?? null;
            if ($scope === 'plan') {
                if ($target !== null && $target !== '') self::fail('Een planfactor heeft geen maatregel- of scenariodoel.');
                $target = null;
            } else {
                $target = self::reference($target, $scope === 'measure' ? $measures : $scenarios, 'doel van kostenfactor');
            }
            $factor = ['id'=>$id, 'name'=>self::string($row['name'] ?? '', 'factornaam', 150, true),
                'scope'=>$scope, 'target_id'=>$target,
                'factor_bps'=>self::integer($row['factor_bps'] ?? null, 'kostenfactor', 1, 100000),
                'enabled'=>self::boolean($row['enabled'] ?? true, 'factor actief'),
                'notes'=>self::string($row['notes'] ?? '', 'factortoelichting', 500)];
            $costFactors[$id] = $factor;
            $out['cost_factors'][] = $factor;
        }
        if (isset($dossier['dmjop_energy'])) $out['dmjop_energy']=OfficeMaintenanceDmjop::validate($dossier['dmjop_energy'],$out);
        if (isset($dossier['dmjop_assets'])) $out['dmjop_assets']=OfficeMaintenanceDmjop::assets($dossier['dmjop_assets'],$out);
        if (isset($dossier['dmjop_funding'])) $out['dmjop_funding']=OfficeMaintenanceSubsidies::validate($dossier['dmjop_funding'],$out);
        if (strlen(json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 4000000) self::fail('Het onderhoudsdossier is te groot.');
        return $out;
    }

    private static function rows(mixed $value, string $label, int $max): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > $max) self::fail('Ongeldige lijst: '.$label.'.');
        foreach ($value as $row) if (!is_array($row) || array_is_list($row)) self::fail('Ongeldige registratie: '.$label.'.');
        return $value;
    }

    private static function uniqueId(mixed $id, array $known, string $label): string
    {
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $id)) self::fail('Ongeldige sleutel voor '.$label.'.');
        if (isset($known[$id])) self::fail('Dubbele sleutel voor '.$label.'.');
        return $id;
    }

    private static function reference(mixed $id, array $known, string $label): string
    {
        if (!is_string($id) || !isset($known[$id])) self::fail('Onbekende verwijzing: '.$label.'.');
        return $id;
    }

    private static function optionalReference(mixed $id, array $known, string $label): ?string
    {
        return $id === null || $id === '' ? null : self::reference($id, $known, $label);
    }

    private static function string(mixed $value, string $label, int $max, bool $required=false): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max || str_contains($value, "\0")) self::fail('Ongeldige tekst: '.$label.'.');
        $value = trim($value);
        if ($required && $value === '') self::fail('Vul '.$label.' in.');
        return $value;
    }

    private static function integer(mixed $value, string $label, int $min, int $max): int
    {
        if (is_string($value) && preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $value)) $value = filter_var($value, FILTER_VALIDATE_INT);
        if (!is_int($value) || $value < $min || $value > $max) self::fail('Ongeldige waarde: '.$label.'.');
        return $value;
    }

    private static function optionalInteger(mixed $value, string $label, int $min, int $max): ?int
    {
        return $value === null || $value === '' ? null : self::integer($value, $label, $min, $max);
    }

    private static function number(mixed $value, string $label, float $min, float $max): float
    {
        if (is_string($value) && preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $value)) $value = (float)$value;
        if ((!is_int($value) && !is_float($value)) || !is_finite((float)$value) || $value < $min || $value > $max) self::fail('Ongeldige waarde: '.$label.'.');
        return (float)$value;
    }

    private static function optionalNumber(mixed $value, string $label, float $min, float $max): ?float
    {
        return $value === null || $value === '' ? null : self::number($value, $label, $min, $max);
    }

    private static function boolean(mixed $value, string $label): bool
    {
        if (!is_bool($value)) self::fail('Ongeldige keuze: '.$label.'.');
        return $value;
    }

    private static function choice(mixed $value, string $label, array $choices): string
    {
        if (!is_string($value) || !in_array($value, $choices, true)) self::fail('Ongeldige keuze: '.$label.'.');
        return $value;
    }

    private static function date(mixed $value): string
    {
        $value = self::string($value, 'inspectiedatum', 10);
        if ($value === '') return '';
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value) self::fail('Ongeldige inspectiedatum.');
        return $value;
    }

    private static function fail(string $message): never
    {
        throw new InvalidArgumentException($message);
    }
}
