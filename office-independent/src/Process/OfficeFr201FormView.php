<?php
declare(strict_types=1);
namespace Brebo\Office\Process;

/**
 * FR-201 supplement form for the existing CRM lead.
 * Controller must authenticate, authorize lead access, validate CSRF and
 * dispatch to OfficeFr201Repository. This renderer performs NO writes.
 */
final class OfficeFr201FormView
{
    /** Lead master fields are displayed by CRM, never duplicated here. */
    private const MASTER_FIELDS = [
        'channel', 'source_reference', 'contact_name', 'contact_email',
        'customer_question', 'relation_id', 'owner_user_id', 'received_at',
    ];

    public static function render(
        int $leadId,
        array $supplement,
        int $revision,
        string $trustedActionUrl,
        string $csrfToken,
        bool $canEdit
    ): string {
        if ($leadId < 1 || $revision < 0 || $trustedActionUrl === '' || $csrfToken === '') return '';
        require_once __DIR__.'/OfficeFr201Intake.php';
        require_once __DIR__.'/OfficeLeadQualification.php';
        $h = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<section class="office-fr201 office-dossier-panel" aria-label="FR-201 klantvraag en intake">'
            .'<h3>FR-201 · Klantvraag en intake <small>v1.0</small></h3>'
             .'<p>Beantwoord wat al bekend is. Ontbrekende gegevens kunnen later worden aangevuld; de oorspronkelijke lead en herkomst blijven leidend.</p>';
        if (!$canEdit) {
            $html .= '<p>Alleen lezen; geen bewerkrechten.</p><dl>';
            foreach (OfficeFr201Intake::fields() as $key => $field) {
                if (in_array($key, self::MASTER_FIELDS, true)) continue;
                $value=$supplement[$key]??'';
                if (!is_string($value) || trim($value)==='') continue;
                $html .= '<dt>'.$h($field['label']).'</dt><dd>'.nl2br($h($value),false).'</dd>';
            }
            return $html.'</dl>'.self::qualification($supplement,false).'</section>';
        }
        $html .= '<form class="office-dossier-form" method="post" action="'.$h($trustedActionUrl).'">'
            .'<input type="hidden" name="csrf_token" value="'.$h($csrfToken).'">'
            .'<input type="hidden" name="lead_id" value="'.$leadId.'">'
            .'<input type="hidden" name="expected_revision" value="'.$revision.'">'
            .'<input type="hidden" name="fr201_action" value="save_supplement">'.self::qualification($supplement,true);
        $sections = [
            'Opdracht en gewenste uitkomst' => ['desired_result', 'scope', 'reason'],
            'Gebouw, materialen en bewijsstukken' => ['location', 'materials', 'quantities', 'documents'],
            'Planning, budget en ontbrekende informatie' => ['planning', 'budget', 'uncertainties', 'next_action'],
        ];
        $rendered = [];
        foreach ($sections as $heading => $keys) {
            $technical=$heading==='Gebouw, materialen en bewijsstukken';
            if ($technical) $html.='<details><summary>Reeds ontvangen technische gegevens (optioneel; verdere uitwerking in Deal)</summary>';
            $html .= '<fieldset><legend>'.$h($heading).'</legend><div class="office-fr201-fields">';
            foreach ($keys as $key) {
                $field = OfficeFr201Intake::fields()[$key] ?? null;
                if ($field === null || in_array($key, self::MASTER_FIELDS, true)) continue;
                $value = $supplement[$key] ?? '';
                if (!is_string($value)) $value = '';
                $html .= '<label>'.$h($field['label']).'<textarea name="fr201['.$h($key).']" rows="2" maxlength="10000">'.$h($value).'</textarea></label>';
                $rendered[$key] = true;
            }
            $html .= '</div></fieldset>';
            if ($technical) $html.='</details>';
        }
        $html .= '<details><summary>Aanvullende FR-201 registratie</summary><fieldset><legend>Contact en registratie</legend><div class="office-fr201-fields">';
        foreach (OfficeFr201Intake::fields() as $key => $field) {
            if (isset($rendered[$key]) || in_array($key, self::MASTER_FIELDS, true)) continue;
            $value = $supplement[$key] ?? '';
            if (!is_string($value)) $value = '';
            $html .= '<label>'.$h($field['label']).'<textarea name="fr201['.$h($key).']" rows="2" maxlength="10000">'.$h($value).'</textarea></label>';
        }
        $html .= '</div></fieldset></details>';
        $html .= '<label>Reden van wijziging <input type="text" name="change_reason" maxlength="500" required></label>'
            .'<button type="submit">Aanvullingen opslaan</button></form></section>';
        return $html;
    }

    private static function qualification(array $data,bool $editable): string
    {
        $h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<fieldset><legend>Lead kwalificeren</legend><p>Willen en kunnen we de aanvraag behandelen? Technische uitwerking hoort bij de Deal.</p>';
        $services=OfficeLeadQualification::services($data);
        $html.='<h4>Gevraagde dienstverlening</h4><div class="office-fr201-services">';
        if ($editable) {
            $html.='<input type="hidden" name="fr201[qual_services][]" value="">';
            foreach (OfficeLeadQualification::SERVICES as $code=>$label) {
                $html.='<label><input type="checkbox" name="fr201[qual_services][]" value="'.$h($code).'"'.(in_array($code,$services,true)?' checked':'').'> '.$h($label).'</label>';
            }
        } else {
            $html.='<p>'.$h($services===[]?'Nog onbekend':implode(', ',array_map(static fn(string $s):string=>OfficeLeadQualification::SERVICES[$s],$services))).'</p>';
        }
        $html.='</div><div class="office-fr201-fields">';
        foreach (OfficeLeadQualification::questions() as $key=>$field) {
            $answer=OfficeLeadQualification::answer($data,$key);
            if ($key==='qual_credit_result'&&OfficeLeadQualification::answer($data,'qual_credit')!=='yes') continue;
            $html.='<label>'.$h($field['label']);
            if ($editable) {
                $html.='<select name="fr201['.$h($key).']">';
                foreach ($field['options'] as $code=>$label) $html.='<option value="'.$h($code).'"'.($answer===$code?' selected':'').'>'.$h($label).'</option>';
                $html.='</select>';
            } else $html.='<span>'.$h($field['options'][$answer]).'</span>';
            $html.='</label>';
        }
        foreach (OfficeLeadQualification::details() as $key=>$label) {
            if ($key==='qual_credit_ref'&&OfficeLeadQualification::answer($data,'qual_credit')!=='yes') continue;
            $value=is_string($data[$key]??null)?$data[$key]:'';
            $html.='<label>'.$h($label).($editable?'<input type="'.($key==='qual_followup_date'?'date':'text').'" name="fr201['.$h($key).']" maxlength="2000" value="'.$h($value).'">':'<span>'.$h($value).'</span>').'</label>';
        }
        $html.='</div><div class="office-fr201-actions"><h4>Openstaande acties</h4><p>Na opslaan worden de acties opnieuw bepaald. Creditbeoordeling blijft intern.</p>';
        $actions=OfficeLeadQualification::actions($data);
        if ($actions===[]) $html.='<p>Geen open vragen volgens de huidige antwoorden. Dit is geen automatische vrijgave.</p>';
        else { $html.='<ul>';foreach ($actions as $action) $html.='<li>'.$h($action).'</li>';$html.='</ul>'; }
        return $html.'</div></fieldset>';
    }
}
