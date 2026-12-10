<?php
declare(strict_types=1);

namespace Brebo\Office\Engineering;

/** Project-scoped engineering draft form. Controller owns access, CSRF and writes. */
final class OfficeEngineeringDraftFormView
{
    public static function render(int $projectId, string $csrf, string $action, array $buildings): string
    {
        if ($projectId < 1 || strlen($csrf) !== 64 || !ctype_xdigit($csrf)) {
            throw new \InvalidArgumentException('Ongeldige formuliercontext');
        }
        $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $options = '';
        foreach (OfficeEngineeringReview::DISCIPLINES as $discipline) {
            $options .= '<option value="'.$e($discipline).'">'.$e(ucfirst($discipline)).'</option>';
        }
        $buildingOptions = '';
        foreach ($buildings as $building) {
            $id = filter_var($building['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_int($id)) continue;
            $name = trim((string) ($building['name'] ?? ''));
            $buildingOptions .= '<option value="'.$id.'">'.$e($name !== '' ? $name : 'Gebouw '.$id).'</option>';
        }
        if ($buildingOptions === '') {
            return '<section><h3>Engineeringvraag toevoegen</h3><p>Koppel eerst een gebouw aan dit project.</p></section>';
        }
        return '<section aria-labelledby="engineering-new-title"><h3 id="engineering-new-title">Engineeringvraag toevoegen</h3>'
            .'<form method="post" action="'.$e($action).'">'
            .'<input type="hidden" name="engineering_action" value="create_draft">'
            .'<input type="hidden" name="csrf" value="'.$e($csrf).'">'
            .'<input type="hidden" name="engineering_project_id" value="'.$projectId.'">'
            .'<label>Gebouw <select name="engineering_building_id" required><option value="">Selecteer gebouw</option>'.$buildingOptions.'</select></label>'
            .'<label>Discipline <select name="engineering_discipline" required>'.$options.'</select></label>'
            .'<label>Technische vraag <textarea name="engineering_question" maxlength="4000" required></textarea></label>'
            .'<label>Bronverwijzing <input name="engineering_source_ref" maxlength="512" required></label>'
            .'<label>Bouwdeelreferentie (optioneel) <input name="engineering_building_part_ref" maxlength="190"></label>'
            .'<button type="submit">Engineeringconcept opslaan</button></form></section>';
    }
}
