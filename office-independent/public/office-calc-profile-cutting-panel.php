<?php
declare(strict_types=1);

use Brebo\Office\Calculation\OfficeCalcProfileCuttingPlan;

require_once dirname(__DIR__).'/src/Calculation/OfficeCalcProfileCuttingPlan.php';

$search = $_GET['profile_q'] ?? '';
$search = is_string($search) ? mb_substr(trim($search), 0, 120) : '';
echo '<details class="calc-section" id="calc-profile-cutting"'.($search !== '' || $profileCuttingSubmission !== null ? ' open' : '').'>'
    .'<summary>Zaaglijst vensterbanken en stelkozijnen</summary><section class="panel">';
if ($catalog === null || $materialSource === null) {
    echo '<p>De beoordeelde materialenprijslijst is voor deze calculatie niet beschikbaar.</p></section></details>';
    return;
}

$actionUrl = $workbenchUrl.'#calc-recipes';
echo '<form method="get" action="'.$h($actionUrl).'" class="calc-recipe-fields">'
    .'<input type="hidden" name="draft_id" value="'.(int)$draft.'">'
    .'<label>Zoek materiaal of leverancier<input name="profile_q" maxlength="120" value="'.$h($search).'" placeholder="Werzalit" required></label>'
    .'<div><button type="submit">Bevestigde prijzen laden</button></div></form>';
if ($search === '') {
    echo '</section></details>';
    return;
}

try {
    $today = (new DateTimeImmutable('today', new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
    $profiles = [];
    for ($page = 0; $page < 2; $page++) {
        $matches = $catalog->search($search, null, $today, $page, reviewedOnly: true);
        foreach (array_slice($matches, 0, 50) as $article) {
            try {
                $stock = $materialSource->chooseLinearStock((string)$actor, (int)$article['supplier_article_id'],
                    (int)$article['price_id'], $today);
            } catch (DomainException) {
                continue;
            }
            $profiles[$stock['profile_key']][] = $stock;
        }
        if (count($matches) <= 50) {
            break;
        }
        if ($page === 1) {
            throw new DomainException('Deze zoekopdracht geeft meer dan 100 artikelen. Zoek op een specifieker materiaal of profiel.');
        }
    }
} catch (DomainException $error) {
    echo '<p role="alert" class="calc-alert">'.$h($error->getMessage()).'</p></section></details>';
    return;
} catch (Throwable) {
    echo '<p role="alert" class="calc-alert">De beoordeelde materialenprijslijst is tijdelijk niet beschikbaar.</p></section></details>';
    return;
}
if ($profiles === []) {
    echo '<p>Geen actuele beoordeelde prijs met bevestigde profielcode en handelslengte gevonden.</p></section></details>';
    return;
}

$value = static fn(string $key): string => is_string($profileCuttingSubmission[$key] ?? null) ? $profileCuttingSubmission[$key] : '';
$profile = $value('profile');
$pieceList = $value('pieces');
$product = $value('product');
$formUrl = $workbenchUrl.'?'.http_build_query(['profile_q' => $search]).'#calc-recipes';
echo '<form method="post" action="'.$h($formUrl).'"><input type="hidden" name="draft_id" value="'.(int)$draft.'">'
    .'<input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="action" value="preview_profile_cutting">'
    .'<div class="calc-recipe-fields"><label>Toepassing<select name="profile_cutting[product]">'
    .'<option value="sill"'.($product !== 'subframe' ? ' selected' : '').'>Vensterbanken</option>'
    .'<option value="subframe"'.($product === 'subframe' ? ' selected' : '').'>Stelkozijnen</option></select></label>'
    .'<label>Profiel<select name="profile_cutting[profile]" required><option value="">Kies een profiel</option>';
foreach ($profiles as $key => $stocks) {
    $key = (string)$key;
    echo '<option value="'.$h($key).'"'.($key === $profile ? ' selected' : '').'>'
        .$h($key.' · '.$stocks[0]['description'].' · '.count($stocks).' prijsvarianten').'</option>';
}
echo '</select></label>';
$fields = ['width' => ['Breedte (mm)', '1', 3000], 'kerf' => ['Zaagsnede (mm)', '1', 100],
    'minutes' => ['Arbeidsnorm (minuten per netto meter)', '0.0001', 600], 'rate' => ['Uurtarief (€)', '0.01', 10000]];
foreach ($fields as $key => [$label, $step, $max]) {
    echo '<label>'.$h($label).'<input type="number" required min="'.$step.'" max="'.$max.'" step="'.$step
        .'" name="profile_cutting['.$key.']" value="'.$h($value($key)).'"></label>';
}
echo '</div><label>Zaaglijst per kozijn<textarea required name="profile_cutting[pieces]" rows="6" maxlength="40000"'
    .' placeholder="K01; 3870">'.$h(strlen($pieceList) <= 40000 ? $pieceList : '').'</textarea></label>'
    .'<p>Vul één regel per recht zaagstuk in met kozijnkenmerk en netto lengte in millimeters. Vul bij stelkozijnen ook de positie in, bijvoorbeeld K02; 2100; linker stijl. Verstek en verbindingen vragen een eigen gecontroleerde maatvoering.</p>'
    .'<button type="submit">Goedkoopste zaagplan berekenen</button></form>';
if ($profileCuttingSubmission === null) {
    echo '</section></details>';
    return;
}

try {
    if (!isset($profiles[$profile]) || !in_array($product, ['sill', 'subframe'], true) || strlen($pieceList) > 40000) {
        throw new DomainException('Kies een beschikbaar profiel en controleer de lengte van de zaaglijst.');
    }
    $integer = static function(string $value, int $maximum): int {
        if (!preg_match('/^[1-9][0-9]{0,5}$/D', $value) || (int)$value > $maximum) {
            throw new DomainException('Controleer breedte en zaagsnede in hele millimeters.');
        }
        return (int)$value;
    };
    $decimal = static function(string $value, int $places, int $maximum): int {
        $value = str_replace(',', '.', $value);
        if (!preg_match('/^([0-9]{1,5})(?:\.([0-9]{1,'.$places.'}))?$/D', $value, $match)) {
            throw new DomainException('Vul de bevestigde arbeidsnorm en het uurtarief in.');
        }
        $amount = (int)$match[1] * 10 ** $places + (int)str_pad($match[2] ?? '', $places, '0');
        if ($amount < 1 || $amount > $maximum * 10 ** $places) {
            throw new DomainException('Controleer arbeidsnorm en uurtarief.');
        }
        return $amount;
    };
    $width = $integer($value('width'), 3000);
    $kerf = $integer($value('kerf'), 100);
    $minutes = $decimal($value('minutes'), 4, 600);
    $rate = $decimal($value('rate'), 2, 10000);
    $pieces = [];
    foreach (preg_split('/\R/u', trim($pieceList)) ?: [] as $index => $line) {
        if (trim($line) === '') {
            continue;
        }
        if (!preg_match('/^([^;\p{C}]{1,60});\h*([1-9][0-9]{0,5})\h*(?:;([^;\p{C}]{1,60}))?$/uD', $line, $match)
            || trim($match[1]) === '' || (int)$match[2] > 100000
            || ($product === 'subframe' && trim($match[3] ?? '') === '')) {
            throw new DomainException('Regel '.($index + 1).': vul kozijnkenmerk, netto millimeters en bij stelkozijnen de positie in.');
        }
        $pieces[] = ['window' => trim($match[1]), 'length_mm' => (int)$match[2], 'position' => trim($match[3] ?? '')];
    }

    $stock = $profiles[$profile];
    $plan = OfficeCalcProfileCuttingPlan::calculate($pieces, $stock, $kerf);
    $cents = static fn(int $amount): int => intdiv($amount + 50000, 100000);
    $money = static fn(int $amount): string => '€ '.number_format($amount / 100, 2, ',', '.');
    $metres = static fn(int $mm): string => number_format($mm / 1000, 3, ',', '.').' m';
    $labour = static fn(int $mm): int => OfficeCalcProfileCuttingPlan::labourCents($mm, $minutes, $rate);
    $hours = static fn(int $mm): string => number_format($mm * $minutes / 600000000, 4, ',', '.').' uur';
    $materialTotal = $cents($plan['cost']);
    echo '<h3>Zaagplan</h3><p>Profiel '.$h($profile).' · breedte '.$width.' mm · netto '.$metres($plan['net_mm'])
        .' · materiaal '.$money($materialTotal).' · arbeid '.$hours($plan['net_mm']).' / '.$money($labour($plan['net_mm'])).'.</p>';
    echo '<div class="calc-scroll"><table><thead><tr><th>Artikel en prijsbron</th><th>Handelslengte</th>'
        .'<th>Prijsbasis</th><th>Inkoop</th><th>Gebruikte stuks</th><th>Materiaal excl. btw</th></tr></thead><tbody>';
    foreach ($stock as $index => $item) {
        $order = $plan['purchased'][$index];
        $basis = ['m' => 'm', 'stock' => 'stuk', 'package' => 'verpakking'][$item['price_basis']];
        echo '<tr><td>'.$h($item['supplier'].' · '.$item['article_code'].' · '.$item['source_reference'].' · '.$item['source_price_date'])
            .'</td><td>'.(int)$item['stock_length_mm'].' mm</td><td>€ '.$h(str_replace('.', ',', $item['unit_price'])).' / '.$basis
            .'</td><td>'.$order['sticks'].' st / '.$order['packs'].' verp.</td><td>'.$order['used'].'</td><td>'
            .$money($cents($order['cost'])).'</td></tr>';
    }
    echo '</tbody></table></div>';

    $windows = [];
    echo '<div class="calc-scroll"><table><thead><tr><th>Staf</th><th>Handelslengte</th><th>Zaagvolgorde</th><th>Sneden</th><th>Rest</th></tr></thead><tbody>';
    foreach ($plan['sticks'] as $index => $stick) {
        $parts = [];
        foreach ($stick['pieces'] as $piece) {
            $parts[] = $piece['window'].($piece['position'] === '' ? '' : ' '.$piece['position']).' '.$piece['length_mm'].' mm';
            $window = $piece['window'];
            $windows[$window] ??= ['net' => 0, 'sticks' => []];
            $windows[$window]['net'] += $piece['length_mm'];
            $windows[$window]['sticks'][$index + 1] = $index + 1;
        }
        echo '<tr><td>'.($index + 1).'</td><td>'.(int)$stock[$stick['variant']]['stock_length_mm'].' mm</td><td>'
            .$h(implode(' · ', $parts)).'</td><td>'.$stick['cuts'].'</td><td>'.$stick['rest_mm'].' mm</td></tr>';
    }
    echo '</tbody></table></div><h3>Per kozijn</h3><p>De materiaalprijs van de partij wordt naar netto lengte verdeeld. De arbeid volgt de netto lengte per kozijn.</p>'
       .'<div class="calc-scroll"><table><thead><tr><th>Kozijn</th><th>Netto lengte</th><th>Staven</th>'
        .'<th>Materiaal excl. btw</th><th>Arbeidsuren</th><th>Arbeidskosten</th></tr></thead><tbody>';
    $cumulative = 0;
    $assignedMaterial = 0;
    $assignedLabour = 0;
    ksort($windows, SORT_NATURAL);
    foreach ($windows as $window => $row) {
        $cumulative += $row['net'];
        $materialShare = (int)bcdiv(bcmul((string)$materialTotal, (string)$cumulative, 0), (string)$plan['net_mm'], 0);
        $labourShare = $labour($cumulative);
        echo '<tr><td>'.$h((string)$window).'</td><td>'.$metres($row['net']).'</td><td>'.$h(implode(', ', $row['sticks']))
            .'</td><td>'.$money($materialShare - $assignedMaterial).'</td><td>'.$hours($row['net']).'</td><td>'.$money($labourShare - $assignedLabour).'</td></tr>';
        $assignedMaterial = $materialShare;
        $assignedLabour = $labourShare;
    }
    echo '</tbody></table></div>';
} catch (DomainException $error) {
    echo '<p role="alert" class="calc-alert">'.$h($error->getMessage()).'</p>';
}
echo '</section></details>';
