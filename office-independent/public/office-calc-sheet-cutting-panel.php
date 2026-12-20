<?php
declare(strict_types=1);

use Brebo\Office\Calculation\OfficeCalcSheetCuttingPlan;

require_once dirname(__DIR__).'/src/Calculation/OfficeCalcSheetCuttingPlan.php';

$sheetDefinitions = [
    'length' => ['Plaatlengte (mm)', '2500', 1, 6000],
    'width' => ['Plaatbreedte (mm)', '1220', 1, 3000],
    'kerf' => ['Zaagsnede (mm)', '4', 1, 25],
    'price' => ['Inkoopprijs excl. btw (€/m²)', '', 0.01, 100000],
    'setup' => ['Insteltijd per partij (minuten)', '', 0, 600],
    'feed' => ['Gemeten zaagsnelheid (mm/seconde)', '', 1, 10000],
    'handling' => ['Gemeten handling per snede (seconden)', '', 0, 600],
];
$sheetInput = [];
foreach ($sheetDefinitions as $key => [$label, $default, $min, $max]) {
    $value = $sheetCuttingSubmission[$key] ?? $default;
    $sheetInput[$key] = is_string($value) && strlen($value) <= 16 ? $value : '';
}
$sheetPieces = $sheetCuttingSubmission['pieces'] ?? '';
$sheetPieces = is_string($sheetPieces) ? $sheetPieces : '';
$sheetResult = null;
$sheetTime = null;
$sheetError = '';
if ($sheetCuttingSubmission !== null) {
    try {
        $integer = static function(string $value): int {
            if (preg_match('/^[0-9]{1,6}$/D', $value) !== 1) {
                throw new DomainException('Gebruik hele getallen voor maatvoering en tijdmetingen.');
            }
            return (int)$value;
        };
        $price = str_replace(',', '.', $sheetInput['price']);
        if (preg_match('/^([0-9]{1,6})(?:\.([0-9]{1,2}))?$/D', $price, $priceParts) !== 1) {
            throw new DomainException('Vul de prijs per vierkante meter in met maximaal twee decimalen.');
        }
        $sheetResult = OfficeCalcSheetCuttingPlan::calculate(
            $sheetPieces,
            $integer($sheetInput['length']),
            $integer($sheetInput['width']),
            $integer($sheetInput['kerf']),
            (int)$priceParts[1] * 100 + (int)str_pad($priceParts[2] ?? '', 2, '0')
        );
        if ($sheetInput['setup'] !== '' || $sheetInput['feed'] !== '' || $sheetInput['handling'] !== '') {
            $sheetTime = OfficeCalcSheetCuttingPlan::partySeconds(
                $sheetResult,
                $integer($sheetInput['setup']),
                $integer($sheetInput['feed']),
                $integer($sheetInput['handling'])
            );
        }
    } catch (DomainException $error) {
        $sheetError = $error->getMessage();
    }
}

echo '<details class="calc-section" id="calc-sheet-cutting"'.($sheetCuttingSubmission !== null ? ' open' : '').'>'
    .'<summary>Plaatzaagmodel — voorstel 14 Interplex</summary><section class="panel">';
echo '<p>Voer per regel de breedte, lengte en het aantal stroken in, gescheiden door spaties. De lengterichting van de stroken volgt die van de plaat.</p>';
echo '<form method="post" action="'.$h($workbenchUrl.'#calc-recipes').'">'
    .'<input type="hidden" name="draft_id" value="'.(int)$draft.'">'
    .'<input type="hidden" name="csrf" value="'.$h($csrf).'">'
    .'<input type="hidden" name="action" value="preview_sheet_cutting"><div class="calc-recipe-fields">';
$renderSheetField = static function(string $key) use ($sheetDefinitions, $sheetInput, $h): void {
    [$label, , $min, $max] = $sheetDefinitions[$key];
    $step = $key === 'price' ? '0.01' : '1';
    echo '<label>'.$h($label).'<input type="number" step="'.$step.'" min="'.$min.'" max="'.$max
        .'" name="sheet_cutting['.$key.']" value="'.$h($sheetInput[$key]).'"'
        .(in_array($key, ['length','width','kerf','price'], true) ? ' required' : '').'></label>';
};
foreach (['length','width','kerf','price'] as $key) $renderSheetField($key);
echo '</div><label>Netto stroken (breedte mm, lengte mm, aantal)<textarea name="sheet_cutting[pieces]" rows="6" maxlength="'
    .OfficeCalcSheetCuttingPlan::MAX_INPUT_BYTES.'" required>'
    .$h(strlen($sheetPieces) <= OfficeCalcSheetCuttingPlan::MAX_INPUT_BYTES ? $sheetPieces : '').'</textarea></label>';
echo '<fieldset><legend>Zaagtijd per partij</legend><p>Historische proefreferentie: <strong>'
    .OfficeCalcSheetCuttingPlan::REFERENCE_MINUTES.' minuten</strong>. Vul alle drie gemeten waarden in voor een eigen tijdsberekening.</p><div class="calc-recipe-fields">';
foreach (['setup','feed','handling'] as $key) $renderSheetField($key);
echo '</div></fieldset><button type="submit">Plaatzaagplan berekenen</button></form>';
if ($sheetError !== '') echo '<p class="calc-alert" role="alert">'.$h($sheetError).'</p>';
if ($sheetResult !== null) {
    $sheetMeters = static fn(int $mm): string => number_format($mm / 1000, 3, ',', '.');
    $sheetEuros = static fn(int $cents): string => '€ '.number_format($cents / 100, 2, ',', '.');
    echo '<h3>Zaagvoorstel</h3><p><strong>'.count($sheetResult['sheets']).' platen</strong> voor '.$sheetResult['piece_count']
        .' stroken en '.$sheetMeters($sheetResult['net_length_mm']).' m netto. Inkoop excl. btw '
        .$sheetEuros($sheetResult['material_cents']).' · '.$sheetEuros($sheetResult['material_cents_per_m']).' per strekkende meter.</p>';
    echo '<p>Materiaalrendement '.number_format(100 * $sheetResult['net_area_mm2'] / $sheetResult['gross_area_mm2'], 2, ',', '.')
        .'% · '.$sheetResult['cut_count'].' sneden · '.$sheetMeters($sheetResult['cut_length_mm']).' m zaaglijn.</p>';
    if ($sheetTime !== null) echo '<p>Berekende zaagtijd per partij: <strong>'.intdiv($sheetTime, 60).' min '.($sheetTime % 60).' s</strong>.</p>';
    echo '<p class="muted">De indeling gebruikt rechte langssneden en daarna afkorten per strook. Controleer het voorstel op de werkelijke machine en eventuele extra eindtrim.</p>';
    echo '<div class="calc-scroll"><table><thead><tr><th>Plaat</th><th>Strookbreedte</th><th>Netto zaaglengtes (mm)</th>'
        .'<th>Restlengte</th><th>Rest in plaatbreedte</th></tr></thead><tbody>';
    foreach ($sheetResult['sheets'] as $plateIndex => $sheet) {
        foreach ($sheet['items'] as $stripIndex => $strip) {
            echo '<tr><td>'.($plateIndex + 1).'</td><td>'.$strip['width_mm'].' mm</td><td>'
                .implode(' · ', $strip['lengths_mm']).'</td><td>'.$strip['remaining_mm'].' mm</td><td>'
                .($stripIndex === 0 ? $sheet['remaining_mm'].' mm' : '—').'</td></tr>';
        }
    }
    echo '</tbody></table></div>';
}
echo '</section></details>';
