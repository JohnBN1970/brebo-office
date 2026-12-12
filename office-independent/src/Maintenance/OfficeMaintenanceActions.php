<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use DomainException;
use InvalidArgumentException;

require_once __DIR__ . '/OfficeMaintenanceInput.php';

/** Typed form boundary. Currency is parsed as decimal text and stored as integer cents. */
final class OfficeMaintenanceActions
{
    private const COLLECTIONS = [
        'save_element'=>'elements','save_defect'=>'defects','save_measure'=>'measures',
        'save_allocation'=>'allocation_keys','save_scenario'=>'scenarios','save_factor'=>'cost_factors',
    ];
    public static function apply(array $dossier, array $post): array
    {
        $action = $post['action'] ?? null;
        if (!is_string($action)) throw new InvalidArgumentException('Kies een geldige bewerking.');
        if ($action === 'archive_item') {
            $type = $post['entity_type'] ?? null;
            $id = $post['entity_id'] ?? null;
            if (!is_string($type) || !in_array($type, array_values(self::COLLECTIONS), true) || !is_string($id)) throw new InvalidArgumentException('Ongeldig onderdeel.');
            if ($type === 'scenarios' && $id === 'basis') throw new DomainException('Het basisscenario blijft behouden.');
            if (in_array($type, ['measures','scenarios'], true)) {
                $factorScope = $type === 'measures' ? 'measure' : 'scenario';
                foreach ($dossier['cost_factors'] ?? [] as $factor) {
                    if ($factor['scope'] === $factorScope && $factor['target_id'] === $id) throw new DomainException('Verwijder of verplaats eerst de gekoppelde factor: ' . $factor['name'] . '.');
                }
            }
            $before = count($dossier[$type]);
            $dossier[$type] = array_values(array_filter($dossier[$type], static fn(array $item): bool => $item['id'] !== $id));
            if ($before === count($dossier[$type])) throw new DomainException('Onderdeel niet gevonden.');
            if ($type === 'measures') {
                foreach ($dossier['scenarios'] as &$scenario) {
                    $scenario['measure_overrides'] = array_values(array_filter($scenario['measure_overrides'], static fn(array $override): bool => $override['measure_id'] !== $id));
                }
                unset($scenario);
            }
            // The dossier revision retains archived evidence; remove only the active reference.
            if($type==='scenarios'){
                unset($dossier['dmjop_energy'][$id],$dossier['dmjop_assets'][$id],$dossier['dmjop_funding'][$id]);
            }
            if($type==='measures'){
                foreach($dossier['dmjop_funding']??[] as $scenario=>$records){
                    unset($dossier['dmjop_funding'][$scenario][$id]);
                    if($dossier['dmjop_funding'][$scenario]===[])unset($dossier['dmjop_funding'][$scenario]);
                }
                foreach($dossier['dmjop_assets']??[] as $scenario=>$assets){
                    unset($dossier['dmjop_assets'][$scenario][$id]);
                    if($dossier['dmjop_assets'][$scenario]===[])unset($dossier['dmjop_assets'][$scenario]);
                }
            }
            // Validation rejects removal while dependent measures, defects or keys still exist.
            return OfficeMaintenanceInput::validate($dossier);
        }
        if (!is_array($post['entity'] ?? null)) throw new InvalidArgumentException('Formuliergegevens ontbreken.');
        if($action==='save_measure')foreach(['unit_cost_euros','vat_percent'] as $field){
            if(array_key_exists($field,$post['entity'])&&(!is_scalar($post['entity'][$field])||trim((string)$post['entity'][$field])===''))
                throw new InvalidArgumentException('Vul de eenheidsraming en het btw-tarief bewust in; gebruik nul alleen wanneer dit werkelijk van toepassing is.');
        }
        if($action==='save_dmjop_funding'){
            $raw=$post['entity'];
            foreach(['regular','eligible','cap','awarded','received'] as $name)$raw[$name.'_cents']=self::hundredths($raw[$name.'_euros']??null);
            $method=$raw['calculation_method']??null;
            if($method==='fixed')$raw['fixed_cents']=self::hundredths($raw['fixed_euros']??null);
            if($method==='percentage')$raw['rate_bps']=self::hundredths($raw['rate_percent']??null);
            if($method==='unit'){
                $raw['unit_rate_cents']=self::hundredths($raw['unit_rate_euros']??null);
                $raw['eligible_quantity_hundredths']=self::hundredths($raw['eligible_quantity']??null);
            }
            return OfficeMaintenanceInput::validate(OfficeMaintenanceSubsidies::save(OfficeMaintenanceInput::validate($dossier),$raw));
        }
        if($action==='save_dmjop_energy'){
            $raw=$post['entity'];
            $raw['uncertainty_bps']=self::hundredths($raw['uncertainty_percent']??null);
            return OfficeMaintenanceInput::validate(OfficeMaintenanceDmjop::save(OfficeMaintenanceInput::validate($dossier),$raw));
        }
        if($action==='save_dmjop_asset'){
            $raw=$post['entity'];
            $raw['acquisition_cents']=self::hundredths($raw['acquisition_euros']??null);
            $raw['residual_cents']=self::hundredths($raw['residual_euros']??null);
            return OfficeMaintenanceInput::validate(OfficeMaintenanceDmjop::saveAsset(OfficeMaintenanceInput::validate($dossier),$raw));
        }
        if ($action === 'save_policy') {
            $dossier['maintenance_policy']=OfficeMaintenancePolicy::save($dossier['maintenance_policy']??null,$post['entity']);
            return OfficeMaintenanceInput::validate($dossier);
        }
        if($action==='save_year_advice')return OfficeMaintenanceInput::validate(OfficeMaintenanceScheduleAdvice::accept(OfficeMaintenanceInput::validate($dossier),$post['entity']));
        if($action==='save_optimization'){
            $dossier=OfficeMaintenanceInput::validate($dossier);
            $o=OfficeMaintenanceOptimization::create($dossier,$post['entity']);
            if(count($dossier['scenarios'])>=20)throw new DomainException('Archiveer eerst een ongebruikt scenario.');
            $dossier['scenarios'][]=['id'=>'cluster-'.bin2hex(random_bytes(8)),'name'=>$o['name'],'mode'=>'custom','description'=>$o['reason'],
                'annual_budget_cents'=>0,'year_shift'=>0,'measure_overrides'=>[],'optimization'=>$o];
            return OfficeMaintenanceInput::validate($dossier);
        }
        $raw=$post['entity'];
        unset($raw['year_advice'],$raw['optimization']);
        $apply=$raw['assessment_apply']??null;
        $effects=$raw['risk_effects']??null;
        $profile=$raw['assessment_profile']??null;
        $ri=$raw['ri_override']??null;
        $pri=$raw['pri_override']??null;
        $reason=$raw['assessment_reason']??'';
        // Never accept client-computed assessment output or silently change an old assessment.
        foreach(['assessment_apply','risk_effects','assessment_profile','ri_override','pri_override','assessment_reason','policy_assessment'] as $field)unset($raw[$field]);
        $entity = self::typed($raw);
        if($action==='save_defect' && self::boolean($apply)){
            $policy=$dossier['maintenance_policy']??null;
            if(!is_array($policy)||!is_string($profile)||$profile!==$policy['active'])throw new DomainException('Het actieve beleidsprofiel is gewijzigd. Open de inspectie opnieuw.');
            $entity['policy_assessment']=OfficeMaintenancePolicy::assessment(['profile_hash'=>$profile,'effects'=>$effects,'ri_override'=>$ri,'pri_override'=>$pri,'reason'=>$reason],$policy);
        }
        if ($action === 'save_settings') {
            unset($entity['id']);
            $entity['include_vat'] = self::boolean($post['entity']['include_vat'] ?? false);
            $dossier['settings'] = array_replace($dossier['settings'], $entity);
            return OfficeMaintenanceInput::validate($dossier);
        }
        $collection = self::COLLECTIONS[$action] ?? throw new InvalidArgumentException('Onbekende bewerking.');
        $id = $entity['id'] ?? '';
        if (!is_string($id)) throw new InvalidArgumentException('Ongeldige identificatie.');
        if ($collection === 'elements') $entity['condition_verified'] = self::boolean($post['entity']['condition_verified'] ?? false);
        if ($collection === 'measures') $entity['mandatory'] = self::boolean($post['entity']['mandatory'] ?? false);
        if ($collection === 'cost_factors') {
            if (isset($entity['target_ref'])) {
                $reference = $entity['target_ref'];
                if ($reference === 'plan') { $entity['scope'] = 'plan'; $entity['target_id'] = null; }
                elseif (is_string($reference) && preg_match('/^(measure|scenario):([a-zA-Z0-9_-]{1,64})$/D', $reference, $match)) { $entity['scope'] = $match[1]; $entity['target_id'] = $match[2]; }
                else throw new InvalidArgumentException('Kies een geldige toepassing voor de factor.');
                unset($entity['target_ref']);
            }
            $entity['enabled'] = self::boolean($post['entity']['enabled'] ?? false);
            $entity['factor_bps'] = 10000 + self::hundredths($post['entity']['adjustment_percent'] ?? '0');
            unset($entity['adjustment_bps']);
            $entity['target_id'] = ($entity['target_id'] ?? '') === '' ? null : $entity['target_id'];
            if (($entity['scope'] ?? '') === 'plan' && $entity['target_id'] !== null) throw new InvalidArgumentException('Kies voor een planfactor geen afzonderlijke maatregel of scenario.');
        }
        if ($collection === 'allocation_keys') {
            $members = [];
            foreach ($post['entity']['members'] ?? [] as $member) {
                if (!is_array($member)) throw new InvalidArgumentException('Ongeldige deelnemer.');
                if (trim((string)($member['name'] ?? '')) === '' && trim((string)($member['weight'] ?? '')) === '') continue;
                $member = self::typed($member);
                if (($member['id'] ?? '') === '') $member['id'] = 'member-' . bin2hex(random_bytes(6));
                $members[] = $member;
            }
            $entity['members'] = $members;
        }
        if ($collection === 'scenarios') {
            $overrides = [];
            foreach ($post['entity']['measure_overrides'] ?? [] as $override) {
                if (!is_array($override)) throw new InvalidArgumentException('Ongeldige scenarioregel.');
                $override = self::typed($override);
                $override['enabled'] = self::boolean($override['enabled'] ?? false);
                $overrides[] = $override;
            }
            $entity['measure_overrides'] = $overrides;
        }
        if ($id === '') {
            $entity['id'] = 'item-' . bin2hex(random_bytes(8));
            $dossier[$collection][] = $entity;
        } else {
            $found = false;
            foreach ($dossier[$collection] as &$item) {
                if ($item['id'] !== $id) continue;
                if($collection==='scenarios'&&isset($item['optimization']))throw new DomainException('Een vastgelegd clusterscenario blijft herleidbaar. Archiveer het of maak een nieuw clusterscenario.');
                $item = array_replace($item, $entity);
                $found = true;
                break;
            }
            unset($item);
            if (!$found) throw new DomainException('Onderdeel is inmiddels verwijderd. Herlaad het dossier.');
        }
        return OfficeMaintenanceInput::validate($dossier);
    }

    private static function boolean(mixed $value): bool
    {
        if (in_array($value, [true,1,'1','on'], true)) return true;
        if (in_array($value, [false,0,'0','',null], true)) return false;
        throw new InvalidArgumentException('Ongeldige keuze.');
    }

    /** Convert a finite two-decimal amount without binary floating point rounding. */
    public static function hundredths(mixed $value): int
    {
        if (!is_string($value) && !is_int($value)) throw new InvalidArgumentException('Ongeldig bedrag of percentage.');
        $text = str_replace(',', '.', trim((string)$value));
        if (!preg_match('/^(-?)([0-9]{1,10})(?:\.([0-9]{1,2}))?$/D', $text, $m)) throw new InvalidArgumentException('Gebruik maximaal twee decimalen, zonder duizendtalscheiding.');
        $n = (int)$m[2] * 100 + (int)str_pad($m[3] ?? '', 2, '0');
        return ($m[1] ?? '') === '-' ? -$n : $n;
    }

    private static function typed(array $data): array
    {
        $out = [];
        $integers = ['start_year','horizon','price_year','unit_count','source_element_id','zone_id','condition_score','extent_class','latest_year','photo_document_id','first_year','cycle_years','year_shift','year','estimate_rounding_euros'];
        $nullable = ['source_element_id','zone_id','condition_score','extent_class','latest_year','photo_document_id','year'];
        $numbers = ['area_m2','quantity','extent_percent','weight','observed_quantity','reference_quantity'];
        foreach ($data as $key => $value) {
            if (!is_string($key)) throw new InvalidArgumentException('Ongeldig veld.');
            if (in_array($key, ['members','measure_overrides'], true)) continue;
            if (is_array($value) || is_object($value)) throw new InvalidArgumentException('Ongeldig formulier: ' . $key);
            if ($key === 'estimate_rounding_euros') {
                $number = filter_var($value, FILTER_VALIDATE_INT);
                if (!is_int($number) || !in_array($number,[1,100,1000],true)) throw new InvalidArgumentException('Kies afronding op hele euro’s, €100 of €1.000.');
                $out[$key] = $number;
            } elseif (str_ends_with($key, '_euros')) {
                $out[substr($key,0,-6) . '_cents'] = self::hundredths($value === '' ? '0' : $value);
            } elseif (str_ends_with($key, '_percent')) {
                if ($key === 'extent_percent') {
                    $value = str_replace(',', '.', (string)$value);
                    if (!is_numeric($value) || !is_finite((float)$value)) throw new InvalidArgumentException('Ongeldige omvang.');
                    $out[$key] = (float)$value;
                } else $out[substr($key,0,-8) . '_bps'] = self::hundredths($value === '' ? '0' : $value);
            } elseif (in_array($key, $integers, true) || str_ends_with($key, '_cents') || str_ends_with($key, '_bps')) {
                if (($value === '' || $value === null) && in_array($key, $nullable, true)) $out[$key] = null;
                else {
                    $number = filter_var($value, FILTER_VALIDATE_INT);
                    if (!is_int($number)) throw new InvalidArgumentException('Ongeldig getal: ' . $key);
                    $out[$key] = $number;
                }
            } elseif (in_array($key, $numbers, true)) {
                if (in_array($key, ['observed_quantity','reference_quantity'], true) && ($value === '' || $value === null)) $out[$key] = null;
                elseif ($key === 'area_m2' && ($value === '' || $value === null)) $out[$key] = 0;
                else {
                    $value = str_replace(',', '.', (string)$value);
                    if (!is_numeric($value) || !is_finite((float)$value)) throw new InvalidArgumentException('Ongeldig getal: ' . $key);
                    $out[$key] = (float)$value;
                }
            } elseif (in_array($key, ['condition_verified','mandatory','include_vat','enabled'], true)) $out[$key] = self::boolean($value);
            elseif (in_array($key, ['defect_id','allocation_key_id'], true) && ($value === '' || $value === null)) $out[$key] = null;
            else $out[$key] = is_string($value) ? trim($value) : $value;
        }
        return $out;
    }

    public static function scope(mixed $input): array
    {
        if ($input === null) return [];
        if (!is_array($input)) throw new InvalidArgumentException('Ongeldig rapportniveau.');
        $scope = [];
        foreach ($input as $key => $value) {
            if (!in_array($key, ['zone','element_id','discipline','year','year_from','year_to','allocation_key_id','member_id'], true)) throw new InvalidArgumentException('Ongeldig rapportfilter.');
            if (in_array($key, ['year','year_from','year_to'], true)) {
                if ($value === '') continue;
                if (is_string($value) && preg_match('/^[1-9][0-9]{3}$/D', $value)) $value = (int)$value;
                if (!is_int($value) || $value < 1900 || $value > 2260) throw new InvalidArgumentException('Ongeldig rapportjaar. Gebruik een viercijferig geheel jaartal.');
            } else {
                if (!is_string($value) || strlen($value) > 160) throw new InvalidArgumentException('Ongeldig rapportfilter.');
                $value = trim($value);
                if ($value === '') continue;
            }
            $scope[$key] = $value;
        }
        $hasRange = isset($scope['year_from']) || isset($scope['year_to']);
        if (isset($scope['year']) && $hasRange) throw new InvalidArgumentException('Kies een enkel rapportjaar of een periode, niet beide.');
        if ($hasRange && (!isset($scope['year_from']) || !isset($scope['year_to']))) throw new InvalidArgumentException('Vul zowel het beginjaar als het eindjaar van de rapportperiode in.');
        if ($hasRange && ($scope['year_to'] < $scope['year_from'] || $scope['year_to'] - $scope['year_from'] >= 60)) throw new InvalidArgumentException('De rapportperiode moet 1 tot en met 60 opeenvolgende jaren omvatten.');
        return $scope;
    }
}
