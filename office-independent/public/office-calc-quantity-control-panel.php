<?php
declare(strict_types=1);

/** Read-only partial. The workbench supplies an already authorized source. */
if (!isset($typedQuantitySource) || !is_array($typedQuantitySource)) return;
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcQuantityControl.php';
$quantityEscape = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$quantityValue = static fn(mixed $value): string => $value === null ? '—' : (string)$value;
$quantityRequestValues = is_array($quantityRequestValues ?? null) ? $quantityRequestValues : [];
$quantityRequestReference = is_string($quantityRequestReference ?? null) ? $quantityRequestReference : 'Aanvraag';
$quantityControlError = is_string($quantityControlError ?? null) ? $quantityControlError : '';
$quantitySourceLines = $typedQuantitySource['lines'] ?? [];
$quantityEmptyComparison = \Brebo\Office\Calculation\OfficeCalcQuantityControl::compare([], $quantitySourceLines);
$quantityControlComparison = is_array($quantityControlComparison ?? null) ? $quantityControlComparison : null;
$quantityComparisonRows = $quantityControlComparison === null ? [] : array_column($quantityControlComparison['rows'], null, 'key');
$quantityCoverage = \Brebo\Office\Calculation\OfficeCalcQuantityControl::recipeCoverage($quantitySourceLines, $recipeGroups ?? []);
$quantityStatus = [
    'equal' => 'Gelijk', 'different' => 'Verschil', 'missing_request' => 'Geen aanvraaghoeveelheid',
    'missing_measurement' => 'Geen gebouwbron', 'conflicting_recipes' => 'Recepten verschillen onderling',
];

echo '<details class="calc-support-panel" id="calc-quantity-control"'.($quantityControlComparison!==null||$quantityControlError!==''?' open':'').'><summary><strong>Hoeveelhedencontrole · gebouw, woningtype en merk</strong></summary><section class="panel">';
if ($quantityControlError !== '') echo '<p class="calc-alert" role="alert">'.$quantityEscape($quantityControlError).'</p>';
foreach (($typedQuantitySource['notices'] ?? []) as $notice) echo '<p class="muted">'.$quantityEscape($notice).'</p>';
if (($typedQuantitySource['buildings'] ?? []) !== []) {
    echo '<h3>Woningen en woningtypen</h3><div class="calc-scroll"><table><thead><tr><th>Gebouw / blok</th><th>Woningtype</th><th>Actieve woningen in register</th><th>Projectaantal</th></tr></thead><tbody>';
    foreach ($typedQuantitySource['buildings'] as $quantityBuilding) {
        $quantityCountLabel = match ($quantityBuilding['count_status']) {
            'verified' => (string)$quantityBuilding['concrete_dwelling_count'],
            'not_authorized' => 'Register niet toegankelijk',
            default => 'Register nog niet beschikbaar',
        };
        echo '<tr><th>'.$quantityEscape($quantityBuilding['name']).'</th><td>Gehele gebouw</td><td>'.$quantityEscape($quantityCountLabel).'</td><td>—</td></tr>';
        foreach ($quantityBuilding['housing_types'] as $quantityType) {
            echo '<tr><td>'.$quantityEscape($quantityBuilding['name']).'</td><td>'.$quantityEscape($quantityType['code'].' · '.$quantityType['name']).'</td><td>'
                .$quantityEscape($quantityValue($quantityType['concrete_dwelling_count'])).'</td><td>'
                .$quantityEscape($quantityValue($quantityType['dwelling_count'] ?? null)).'</td></tr>';
        }
        if (($quantityBuilding['untyped_dwelling_count'] ?? 0) > 0) echo '<tr><td>'.$quantityEscape($quantityBuilding['name']).'</td><td>Nog zonder geldig woningtype</td><td>'.(int)$quantityBuilding['untyped_dwelling_count'].'</td><td>—</td></tr>';
    }
    echo '</tbody></table></div>';
    foreach ($typedQuantitySource['buildings'] as $quantityBuilding) if (($quantityBuilding['dwellings'] ?? []) !== []) {
        $quantityTypeNames = [];
        foreach ($quantityBuilding['housing_types'] as $quantityType) $quantityTypeNames[$quantityType['id']] = $quantityType['code'];
        echo '<details><summary>Concrete woningen · '.$quantityEscape($quantityBuilding['name']).'</summary><ul>';
        foreach ($quantityBuilding['dwellings'] as $quantityDwelling) echo '<li>'.$quantityEscape($quantityDwelling['code']).' · '
            .$quantityEscape($quantityTypeNames[$quantityDwelling['housing_type_id']] ?? $quantityDwelling['housing_type_name'] ?? 'Nog geen woningtype').'</li>';
        echo '</ul></details>';
    }
}
if ($quantitySourceLines === []) {
    echo '<p>Nog geen hoeveelhedenregels beschikbaar voor de gekoppelde scope.</p></section></details>';
    return;
}

echo '<h3>Aanvraag naast de gebouwbron</h3><p>Vul de aanvraag in per gebouw, woningtype, merk en eenheid. Leeg betekent onbekend; nul is een gecontroleerde hoeveelheid. Deze controle bewaart geen nieuwe calculatiehoeveelheden.</p>';
echo '<form method="post" action="'.$quantityEscape($workbenchUrl).'#calc-quantity-control">'
    .'<input type="hidden" name="action" value="quantity_control"><input type="hidden" name="draft_id" value="'.(int)$draft.'">'
    .'<input type="hidden" name="csrf" value="'.$quantityEscape($csrf).'">'
    .'<input type="hidden" name="quantity_source_hash" value="'.$quantityEscape($typedQuantitySource['source_hash']).'">'
    .'<label>Bron / revisie van de aanvraag<input name="quantity_request_reference" maxlength="255" required value="'.$quantityEscape($quantityRequestReference).'" placeholder="Bijvoorbeeld aanvraag 9 december, revisie B"></label>';
echo '<div class="calc-scroll"><table><thead><tr><th>Gebouw / blok</th><th>Woningtype</th><th>Merk / onderdeel</th><th>Eenheid</th><th>Aanvraag</th><th>Gebouwbron</th><th>Verschil bron − aanvraag</th><th>Controle</th></tr></thead><tbody>';
foreach ($quantityEmptyComparison['rows'] as $quantityRow) {
    $quantityCompared = $quantityComparisonRows[$quantityRow['key']] ?? null;
    $quantityInput = $quantityRequestValues[$quantityRow['key']] ?? '';
    if (!is_string($quantityInput) && !is_int($quantityInput)) $quantityInput = '';
    echo '<tr><td>'.$quantityEscape($quantityRow['building_name']).'</td><td>'.$quantityEscape($quantityRow['housing_type_name'] ?: 'Gehele gebouw').'</td><td>'
        .$quantityEscape($quantityRow['mark']).'</td><td>'.$quantityEscape($quantityRow['unit']).'</td><td><input inputmode="decimal" maxlength="23" '
        .'name="quantity_request['.$quantityEscape($quantityRow['key']).']" value="'.$quantityEscape($quantityInput).'" aria-label="Aanvraag '.$quantityEscape($quantityRow['mark']).'" placeholder="Onbekend"></td><td>'
        .$quantityEscape($quantityRow['measured']).'</td><td>'.$quantityEscape($quantityValue($quantityCompared['difference'] ?? null)).'</td><td>'
        .$quantityEscape($quantityCompared === null ? 'Nog niet vergeleken' : ($quantityStatus[$quantityCompared['status']] ?? $quantityCompared['status'])).'</td></tr>';
}
echo '</tbody></table></div><button type="submit">Aanvraag vergelijken</button></form>';
if ($quantityControlComparison !== null) {
    echo '<h4>Totalen per eenheid</h4><table><thead><tr><th>Eenheid</th><th>Aanvraag</th><th>Gebouwbron</th><th>Verschil</th><th>Volledigheid</th></tr></thead><tbody>';
    foreach ($quantityControlComparison['totals'] as $quantityTotal) echo '<tr><td>'.$quantityEscape($quantityTotal['unit']).'</td><td>'
        .$quantityEscape($quantityValue($quantityTotal['requested'])).'</td><td>'.$quantityEscape($quantityValue($quantityTotal['measured'])).'</td><td>'
        .$quantityEscape($quantityValue($quantityTotal['difference'])).'</td><td>'.($quantityTotal['complete'] ? 'Alle merken vergeleken' : 'Onvolledige vergelijking').'</td></tr>';
    echo '</tbody></table>';
}

if (($typedQuantitySource['context']['kind'] ?? '') === 'deal') {
    echo '<h3>Receptgebruik naast de gebouwbron</h3><p>Meerdere werkzaamheden voor hetzelfde bouwdeel tellen eenmaal mee. Verschillende recepthoeveelheden voor dat bouwdeel vragen controle.</p><div class="calc-scroll"><table><thead><tr><th>Gebouw / blok</th><th>Woningtype</th><th>Merk</th><th>Eenheid</th><th>Gebouwbron</th><th>Receptgebruik</th><th>Verschil</th><th>Controle</th></tr></thead><tbody>';
    foreach ($quantityCoverage['rows'] as $quantityRow) {
        $quantityLabel = $quantityRow['status'] === 'missing_measurement' ? 'Nog geen gekoppeld recept' : ($quantityStatus[$quantityRow['status']] ?? $quantityRow['status']);
        echo '<tr><td>'.$quantityEscape($quantityRow['building_name']).'</td><td>'.$quantityEscape($quantityRow['housing_type_name'] ?: 'Gehele gebouw').'</td><td>'
            .$quantityEscape($quantityRow['mark']).'</td><td>'.$quantityEscape($quantityRow['unit']).'</td><td>'.$quantityEscape($quantityValue($quantityRow['requested'])).'</td><td>'
            .$quantityEscape($quantityValue($quantityRow['measured'])).'</td><td>'.$quantityEscape($quantityValue($quantityRow['difference'])).'</td><td>'
            .$quantityEscape($quantityLabel).(isset($quantityRow['issue']) ? '<br>'.$quantityEscape($quantityRow['issue']) : '').'</td></tr>';
    }
    echo '</tbody></table></div>';
    foreach ($quantityCoverage['issues'] as $quantityIssue) echo '<p class="calc-alert">'.$quantityEscape($quantityIssue['instance_id'].' · '.$quantityIssue['message']).'</p>';
}
echo '<details><summary>Herkomst en hoeveelheidsbasis</summary><table><thead><tr><th>Gebouw / merk</th><th>Basis</th><th>Bron</th></tr></thead><tbody>';
foreach ($quantitySourceLines as $quantityLine) {
    $quantityBasis = $quantityLine['basis'] === 'per_dwelling'
        ? $quantityLine['quantity_per_dwelling'].' × '.$quantityLine['dwelling_count'].' woningen = '.$quantityLine['quantity'].' '.$quantityLine['unit']
        : 'Totaal voor deze scope: '.$quantityLine['quantity'].' '.$quantityLine['unit'];
    echo '<tr><td>'.$quantityEscape($quantityLine['building_name'].' · '.$quantityLine['mark']).'</td><td>'.$quantityEscape($quantityBasis).'</td><td>'
        .$quantityEscape($quantityLine['measurement_source_reference'] ?? $quantityLine['source_ref']).'</td></tr>';
}
echo '</tbody></table></details></section></details>';
