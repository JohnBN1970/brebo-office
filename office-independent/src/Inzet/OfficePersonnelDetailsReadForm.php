<?php

declare(strict_types=1);

namespace Brebo\Office\Inzet;

/**
 * Form values from a manager-authorized details read.
 * Rendering is separate from the existing read-only employee identity view.
 */
final class OfficePersonnelDetailsReadForm {
  /** @param array<string,mixed> $details */
  public static function render(array $details, int $personId, int $projectId, string $csrfToken): string {
    if ($personId < 1 || $projectId < 0 || preg_match('/^[a-f0-9]{64}$/D', $csrfToken) !== 1) {
      throw new \InvalidArgumentException('Verified personnel form context required');
    }
    $e = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $countries = ['NL'=>'Nederland (+31)','BE'=>'Belgie (+32)','DE'=>'Duitsland (+49)','PL'=>'Polen (+48)','RO'=>'Roemenie (+40)','TR'=>'Turkije (+90)'];
    $languages = ['nl'=>'Nederlands','en'=>'English','pl'=>'Polski','ro'=>'Romana','tr'=>'Turkce','de'=>'Deutsch'];
    $skills = ['Glaszetten','Kozijnmontage','Timmeren','Schilderen','Kitten','Projectleiding'];
    $country = (string)($details['phone_country'] ?? 'NL');
    $phone = (string)($details['phone_e164'] ?? '');
    $html = '<section aria-label="Medewerkersgegevens bewerken"><h3>Medewerkersgegevens</h3>'
      . '<form class="office-personnel-edit" method="post" action="/office-test/personeel/medewerkers">'
      . '<input type="hidden" name="person_id" value="' . $personId . '">'
      . '<input type="hidden" name="project_id" value="' . $projectId . '">'
      . '<input type="hidden" name="csrf_token" value="' . $e($csrfToken) . '">'
      . '<label>Landcode telefoon <select name="phone_country">';
    foreach ($countries as $key=>$label) $html .= '<option value="' . $key . '"' . ($country === $key ? ' selected' : '') . '>' . $e($label) . '</option>';

    $html .= '</select></label><fieldset><legend>Persoonsgegevens en dienstverband</legend>';

    $fields = [
      'first_name'=>['Voornaam','text',100],
      'last_name'=>['Achternaam','text',150],
      'email'=>['E-mailadres','email',190],
      'street'=>['Straat','text',190],
      'house_number'=>['Huisnummer','text',20],
      'postal_code'=>['Postcode','text',20],
      'city'=>['Woonplaats','text',120],
      'country'=>['Landcode','text',2],
      'job_title'=>['Functie','text',150],
      'department'=>['Afdeling','text',150],
      'employment_start'=>['Datum in dienst','date',10],
    ];

    foreach ($fields as $key=>$field) {
      $html .= '<label>'.$e($field[0])
        .' <input name="'.$e($key)
        .'" type="'.$e($field[1])
        .'" maxlength="'.$field[2]
        .'" value="'.$e($details[$key] ?? '').'"></label> ';
    }

    $html .= '<label>Uren per week <input type="number" name="weekly_hours" min="0" max="60" step="0.25" value="'.$e($details['weekly_hours'] ?? '').'"></label>';

    $html .= '<label>Dienstverband <select name="employment_type"><option value="">Niet opgegeven</option>';

    foreach ([
      'employee'=>'Werknemer',
      'self_employed'=>'ZZP',
      'agency'=>'Uitzendkracht',
      'intern'=>'Stagiair',
      'other'=>'Overig'
    ] as $key=>$label) {
      $html .= '<option value="'.$e($key).'"'
        .(($details['employment_type'] ?? '') === $key ? ' selected' : '')
        .'>'.$e($label).'</option>';
    }

    $html .= '</select></label></fieldset>';
    $html .= '<label>Telefoonnummer <input type="tel" name="phone_number" value="'.$e($phone).'"></label>';

    $html .= '<label>Nationaliteit <select name="nationality"><option value="">Niet opgegeven</option>';
    foreach ($countries as $key=>$label) $html .= '<option value="' . $key . '"' . (($details['nationality'] ?? '') === $key ? ' selected' : '') . '>' . $e($label) . '</option>';
    $html .= '</select></label><label>Voorkeurstaal <input name="preferred_language" list="onsite-language-suggestions" maxlength="8" required value="'.$e($details['preferred_language']??'nl').'" placeholder="Taalcode, bijv. uk, ar, hi"></label><datalist id="onsite-language-suggestions">';
    foreach ($languages + ['uk'=>'Українська','ar'=>'العربية','hi'=>'हिन्दी','zh'=>'中文','bg'=>'Български','sr'=>'Srpski'] as $key=>$label) $html .= '<option value="'.$e($key).'">'.$e($label).'</option>';
    $html .= '</datalist><fieldset><legend>Vaardigheden</legend>';
    $selected = is_array($details['skills'] ?? null) ? $details['skills'] : [];
    foreach ($skills as $skill) $html .= '<label><input type="checkbox" name="skills[]" value="' . $e($skill) . '"' . (in_array($skill, $selected, true) ? ' checked' : '') . '> ' . $e($skill) . '</label> ';
    $html .= '</fieldset><label>VCA geldig tot <input type="date" name="vca_expiry" value="' . $e($details['vca_expiry'] ?? '') . '"></label>'
      . '<button type="submit">Opslaan</button></form></section>';
    return $html;
  }
}
