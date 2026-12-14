<?php

declare(strict_types=1);

namespace Brebo\Office\Inzet;

/**
 * Read-only personnel profile preview for an already authorized manager.
 * No POST route, account creation or OnSite activation is exposed.
 */
final class OfficePersonnelProfileForm {
  public static function render(int $personId, string $displayName, ?string $personnelNumber = null, ?bool $active = null): string {
    if ($personId < 1 || trim($displayName) === '') {
      throw new \InvalidArgumentException('Verified employee required');
    }
    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $countries = ['NL' => ['Nederland', '+31'], 'BE' => ['België', '+32'], 'DE' => ['Duitsland', '+49'], 'PL' => ['Polen', '+48'], 'RO' => ['Roemenië', '+40'], 'TR' => ['Turkije', '+90']];
    // Inline SVG is compatible with Office's restrictive CSP; native select options cannot reliably render flags.
    $flags = [
      'NL' => ['#ae1c28','#ffffff','#21468b'],
      'DE' => ['#000000','#dd0000','#ffce00'],
      'PL' => ['#ffffff','#dc143c'],
      'RO' => ['#002b7f','#fcd116','#ce1126'],
      'BE' => ['#000000','#fdda24','#ef3340'],
    ];
    $flag = static function (string $country) use ($flags): string {
      $svg = '<svg aria-hidden="true" width="30" height="20" viewBox="0 0 30 20" xmlns="http://www.w3.org/2000/svg">';
      if ($country === 'TR') {
        return $svg . '<rect width="30" height="20" fill="#e30a17"/><circle cx="12" cy="10" r="6" fill="#fff"/><circle cx="14" cy="10" r="4.7" fill="#e30a17"/><path d="M19 5.8l1.2 2.7 3 .2-2.3 2 0.7 3-2.6-1.6-2.6 1.6.7-3-2.3-2 3-.2z" fill="#fff"/></svg>';
      }
      $colors = $flags[$country];
      foreach ($colors as $i => $color) {
        $vertical = in_array($country, ['BE','RO'], true);
        $size = ($vertical ? 30 : 20) / count($colors);
        $svg .= '<rect ' . ($vertical ? 'x="' . ($i * $size) . '" width="' . $size . '" height="20"' : 'y="' . ($i * $size) . '" height="' . $size . '" width="30"') . ' fill="' . $color . '"/>';
      }
      return $svg . '</svg>';
    };
    $languages = ['nl' => 'Nederlands', 'en' => 'English', 'pl' => 'Polski', 'ro' => 'Română', 'tr' => 'Türkçe', 'de' => 'Deutsch'];
    $skills = ['Glaszetten', 'Kozijnmontage', 'Timmeren', 'Schilderen', 'Kitten', 'Projectleiding'];
    $html = '<section aria-label="Medewerkersdossier" class="office-personnel-preview">'
      . '<h3>Medewerkersdossier · ' . $e($displayName) . '</h3>'
      . '<p class="office-personnel-meta">Personeelsnummer: <strong>' . $e($personnelNumber ?: 'Niet toegewezen') . '</strong></p>'
      . '<p class="office-personnel-meta">Status: <strong>' . ($active === true ? 'Actief' : ($active === false ? 'Inactief' : 'Nog niet bevestigd')) . '</strong></p>'
      . '<p class="office-personnel-hint">Conceptweergave. Opslaan en OnSite-activatie zijn nog niet beschikbaar vanuit dit formulier.</p>'
      . '<fieldset disabled class="office-personnel-preview-fields">'
      . '<section class="office-personnel-fieldset"><h4>Dienstverband</h4><label class="office-personnel-check"><input type="checkbox" name="active" value="1"' . ($active === true ? ' checked' : '') . '> Actief</label></section>'
      . '<section class="office-personnel-fieldset"><h4>Contactgegevens</h4>'
      . '<div class="office-personnel-grid"><label class="office-personnel-field">Landcode telefoon<span class="phone-code-picker">';
    foreach ($countries as $code => [$name, $dial]) {
      $html .= '<span class="phone-flag phone-flag-' . $e($code) . '">' . $flag($code) . '</span>';
    }
    $html .= '<select name="phone_country" aria-label="Landcode telefoon">';
    foreach ($countries as $code => [$name, $dial]) {
      $html .= '<option value="' . $e($code) . '"' . ($code === 'NL' ? ' selected' : '') . '>' . $e($name . ' (' . $dial . ')') . '</option>';
    }
    $html .= '</select></span></label><label class="office-personnel-field">Telefoonnummer<input name="phone_number" type="tel" autocomplete="tel" placeholder="06 12345678"></label></div></section>'
      . '<section class="office-personnel-fieldset"><h4>Nationaliteit en taal</h4><div class="office-personnel-grid">'
      . '<label class="office-personnel-field">Nationaliteit<select name="nationality"><option value="">Kies nationaliteit</option>';
    foreach ($countries as $code => [$name, $dial]) {
      $html .= '<option value="' . $e($code) . '">' . $e($name) . '</option>';
    }
    $html .= '</select></label>'
      . '<label class="office-personnel-field">Voorkeurstaal<select name="preferred_language">';
    foreach ($languages as $code => $label) {
      $html .= '<option value="' . $e($code) . '">' . $e($label) . '</option>';
    }
    $html .= '</select></label></div></section>'
      . '<section class="office-personnel-fieldset"><h4>Skills</h4>'
      . '<div class="office-personnel-grid">';
    foreach ($skills as $skill) {
      $html .= '<label class="office-personnel-check office-personnel-skill">'
        . '<input type="checkbox" name="skills[]" value="' . $e($skill) . '"> ' . $e($skill) . '</label>';
    }
    $html .= '</div></section><section><h4>Certificaten</h4>'
      . '<div class="office-personnel-grid"><label class="office-personnel-field">VCA geldig tot<input type="date" name="vca_expiry"></label></div></section>'
      . '</fieldset><p class="office-personnel-hint">Gevoelige identiteitsgegevens worden pas toegevoegd met afzonderlijke toegangscontrole.</p>'
      . '</section>';
    return $html;
  }
}
