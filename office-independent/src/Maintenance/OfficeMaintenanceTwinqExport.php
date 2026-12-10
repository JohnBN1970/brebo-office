<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use InvalidArgumentException;

/**
 * Export the building's source MJOP measures as the Hobs-style Twinq DataSet XML.
 *
 * The supplied sample is a reference for field names and decimal/VAT semantics,
 * not a license to invent Hobs primary keys. External ele_pk/han_pk are omitted
 * (optional in the sample's inline XSD), never populated from Office IDs.
 *
 * This exports all recorded source measures, not a truncated report period,
 * scenario forecast, member share, indexation or future occurrence expansion.
 * "prijs" is calculated from source net unit rate, quantity and VAT (4 d.p.).
 */
final class OfficeMaintenanceTwinqExport
{
    public const FUNDS = ['10 - Verhuurder','20 - Huurder'];
    private const GROUPS = [
        '21'=>'Buitenwanden', '27'=>'Daken', '31'=>'Buitenwandopeningen',
        '41'=>'Buitenwandafwerkingen', '45'=>'Plafondafwerkingen',
        '46'=>'Beschermlagen', '47'=>'Dakafwerkingen',
    ];
    private const FIELDS = [
        'obj_btw'=>'xs:boolean',
        'obj_btwtarieftoepassen'=>'xs:boolean',
        'objectcode'=>'xs:string',
        'cod_oms'=>'xs:string',
        'groepscode'=>'xs:string',
        'ele_pk'=>'xs:int',
        'han_pk'=>'xs:int',
        'Element'=>'xs:string',
        'Locatie'=>'xs:string',
        'Handeling'=>'xs:string',
        'prijs'=>'xs:decimal',
        'Startjaar'=>'xs:short',
        'cyclus'=>'xs:short',
        'han_prijs'=>'xs:decimal',
        'han_hvhreken'=>'xs:decimal',
        'han_eenheid'=>'xs:string',
        'han_btwtarief'=>'xs:string',
        'han_fonds'=>'xs:string',
    ];

    /**
     * @param array $dossier Validated OfficeMaintenanceInput dossier.
     * @param array $options twinq_objectcode, twinq_fund_default, twinq_funds[]
     */
    public static function render(array $dossier, array $options): string
    {
        $code = $options['twinq_objectcode'] ?? null;
        if (!is_string($code) || !preg_match('/^[A-Za-z0-9._-]{1,60}$/D', $code)) {
            throw new InvalidArgumentException('Vul de werkelijke Twinq-objectcode in (letters, cijfers, punt, streepje of underscore).');
        }
        $fund = $options['twinq_fund_default'] ?? null;
        if (!is_string($fund) || !in_array($fund, self::FUNDS, true)) {
            throw new InvalidArgumentException('Kies voor de Twinq-export een kostenfonds (verhuurder of huurder).');
        }
        $overrides = $options['twinq_funds'] ?? [];
        if (!is_array($overrides) || count($overrides) > 2000) {
            throw new InvalidArgumentException('Ongeldige verdeling van Twinq-kostenfondsen.');
        }
        $elements = [];
        foreach ($dossier['elements'] ?? [] as $element) {
            if (!is_array($element) || !is_string($element['id'] ?? null)) {
                throw new InvalidArgumentException('Het gebouw bevat een ongeldig bouwdeel.');
            }
            $elements[$element['id']] = $element;
        }
        $measures = [];
        foreach ($dossier['measures'] ?? [] as $measure) {
            if (!is_array($measure) || !is_string($measure['id'] ?? null)
                || !is_string($measure['element_id'] ?? null)
                || !isset($elements[$measure['element_id']])) {
                throw new InvalidArgumentException('Een onderhoudsmaatregel heeft geen geldig bouwdeel.');
            }
            $measures[$measure['id']] = $measure;
        }
        if ($measures === []) {
            throw new InvalidArgumentException('Er zijn nog geen onderhoudsmaatregelen om naar Twinq te exporteren.');
        }
        foreach ($overrides as $id=>$override) {
            if (!is_string($id) && !is_int($id)) {
                throw new InvalidArgumentException('Ongeldige maatregelreferentie in Twinq-fondsen.');
            }
            if (!array_key_exists((string)$id, $measures)
                || !is_string($override)
                || ($override !== '' && !in_array($override, self::FUNDS, true))) {
                throw new InvalidArgumentException('Twing-fonds verwijst naar een onbekende maatregel of fonds.');
            }
        }

        $records = [];
        foreach ($measures as $id=>$measure) {
            $element = $elements[$measure['element_id']];
            $classification = trim((string)($element['classification'] ?? ''));
            $elementCode = trim((string)($element['code'] ?? ''));
            $groupSource = $classification !== '' ? $classification : $elementCode;
            if (!preg_match('/^([0-9]{2})(?:[0-9.]|$)/D', $groupSource, $matches)) {
                throw new InvalidArgumentException(
                    'Leg eerst de NL-SfB-hoofdcode vast bij bouwdeel '.(string)($element['name'] ?? $elementCode).'.'
                );
            }
            $group = $matches[1];
            $rateBps = $measure['vat_bps'] ?? null;
            $vatCode = match ($rateBps) {
                2100=>'H', 900=>'L',
                default=>null,
            };
            if ($vatCode === null) {
                throw new InvalidArgumentException('Twinq-voorbeeld ondersteunt alleen 21% (H) en 9% (L) btw. Controleer maatregel '.(string)$id.'.');
            }
            $quantity = $measure['quantity'] ?? null;
            $unitCents = $measure['unit_cost_cents'] ?? null;
            if (!is_int($unitCents) || $unitCents <= 0
                || !is_int($measure['first_year'] ?? null)
                || !is_int($measure['cycle_years'] ?? null)
                || !is_string($measure['unit'] ?? null)
                || !is_string($measure['description'] ?? null)
                || !is_numeric($quantity) || !is_finite((float)$quantity)
                || (float)$quantity <= 0 || (float)$quantity > 100000000) {
                throw new InvalidArgumentException('Maatregel '.(string)$id.' mist hoeveelheid, prijs, planning of eenheid.');
            }
            if ($measure['first_year'] < 1900 || $measure['first_year'] > 2260
                || $measure['cycle_years'] < 0 || $measure['cycle_years'] > 100) {
                throw new InvalidArgumentException('Ongeldig startjaar of onderhoudscyclus voor maatregel '.(string)$id.'.');
            }
            $total = ((float)$quantity) * ($unitCents / 100) * (1 + $rateBps / 10000);
            if (!is_finite($total) || $total > 1000000000000) {
                throw new InvalidArgumentException('Twinq-bedrag is te groot voor maatregel '.(string)$id.'.');
            }
            $assignedFund = $overrides[$id] ?? '';
            $assignedFund = $assignedFund !== '' ? $assignedFund : $fund;
            $records[] = [
                'obj_btw'=>'true',
                'obj_btwtarieftoepassen'=>'true',
                'objectcode'=>$code,
                'cod_oms'=>self::GROUPS[$group] ?? null,
                'groepscode'=>$group,
                // ele_pk and han_pk are externally owned, not Office primary keys.
                'Element'=>(string)($element['name'] ?? ''),
                'Locatie'=>(string)($element['zone'] ?? ''),
                'Handeling'=>(string)$measure['description'],
                'prijs'=>number_format($total, 4, '.', ''),
                'Startjaar'=>(string)$measure['first_year'],
                'cyclus'=>(string)$measure['cycle_years'],
                'han_prijs'=>number_format($unitCents / 100, 2, '.', ''),
                'han_hvhreken'=>number_format((float)$quantity, 4, '.', ''),
                'han_eenheid'=>(string)$measure['unit'],
                'han_btwtarief'=>$vatCode,
                'han_fonds'=>$assignedFund,
            ];
        }
        usort($records, static fn(array $a, array $b): int =>
            [$a['groepscode'], $a['Element'], $a['Startjaar'], $a['Handeling']]
                <=> [$b['groepscode'], $b['Element'], $b['Startjaar'], $b['Handeling']]
        );

        $xml = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<NewDataSet>\n";
        $xml .= "  <xs:schema id=\"NewDataSet\" xmlns=\"\" xmlns:xs=\"http://www.w3.org/2001/XMLSchema\" xmlns:msdata=\"urn:schemas-microsoft-com:xml-msdata\">\n";
        $xml .= "    <xs:element name=\"NewDataSet\" msdata:IsDataSet=\"true\" msdata:MainDataTable=\"TTWinq\" msdata:UseCurrentLocale=\"true\">\n"
            ."      <xs:complexType><xs:choice minOccurs=\"0\" maxOccurs=\"unbounded\">\n"
            ."        <xs:element name=\"TTWinq\"><xs:complexType><xs:sequence>\n";
        foreach (self::FIELDS as $name=>$type) {
            $xml .= '          <xs:element name="'.$name.'" type="'.$type.'" minOccurs="0" />'."\n";
        }
        $xml .= "        </xs:sequence></xs:complexType></xs:element>\n"
            ."      </xs:choice></xs:complexType>\n"
            ."    </xs:element>\n  </xs:schema>\n";
        foreach ($records as $record) {
            $xml .= "  <TTWinq>\n";
            foreach (self::FIELDS as $name=>$_type) {
                if (!array_key_exists($name, $record) || $record[$name] === null) continue;
                $value = (string)$record[$name];
                if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
                    throw new InvalidArgumentException('Ongeldige controletekens in Twinq-veld '.$name.'.');
                }
                $xml .= $value === ''
                    ? '    <'.$name." />\n"
                    : '    <'.$name.'>'.htmlspecialchars($value, ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8').'</'.$name.">\n";
            }
            $xml .= "  </TTWinq>\n";
        }
        return $xml."</NewDataSet>\n";
    }
}
