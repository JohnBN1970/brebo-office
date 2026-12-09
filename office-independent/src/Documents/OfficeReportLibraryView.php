<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportTemplates;

final class OfficeReportLibraryView
{
    public static function render(
        array $reports,
        string $type,
        string $id,
        bool $canEdit, string $csrf = ''
    ): string {
        $e=static fn($v)=>htmlspecialchars(
            (string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'
        );

        $base='/office-test/rapportagestudio?context='
            .rawurlencode($type).'&id='.rawurlencode($id);

        $contextUrl=$type==='project'
            ? '/office-test/documenten?project_id='.rawurlencode($id)
            : '/office-test/crm/verkoopkansen/fase?id='.rawurlencode($id);
        $html='<main><nav class="report-toolbar" aria-label="Rapportagedossier"><a href="'.$e($contextUrl).'">'
            .($type==='project'?'Projectdocumenten':'Terug naar Deal').'</a></nav><h1>Rapportagebibliotheek</h1>';
        $html.='<p>'.count($reports).' rapportages</p>';

        if ($canEdit && $csrf!=='') {
            $html.='<form class="report-create-form" method="post" action="'.$e($base).'">';
            $html.='<input type="hidden" name="action" value="create">';
            $html.='<input type="hidden" name="csrf" value="'.$e($csrf).'">';
            $html.='<h2>Nieuwe rapportage</h2>';
            $html.='<label>Rapportnaam <input name="title" required maxlength="200"></label>';
            $html.='<label>Rapportagetype <select name="report_type">';

            foreach (OfficeReportTemplates::all() as $key=>$template) {
                $html.='<option value="'.$e($key).'">'
                    .$e($template['name']).'</option>';
            }

            $html.='</select></label>';
            $html.='<button type="submit">Rapportage aanmaken</button></form>';
        }

        $html.='<div class="report-library-table"><table><thead><tr>';
        $html.='<th>Rapportage</th><th>Revisie</th>';
        $html.='<th>Gewijzigd</th><th>Actie</th>';
        $html.='</tr></thead><tbody>';

        foreach ($reports as $report) {
            $url=$base.'&report='.rawurlencode($report['report_id']);

            $html.='<tr><td>'.$e($report['title']??$report['report_id']).'</td>';
            $html.='<td>'.$e($report['revision']).'</td>';
            $html.='<td>'.$e($report['updated_at']).'</td>';
            $html.='<td><a href="'.$e($url).'">Openen</a></td></tr>';
        }

        if ($reports===[]) $html.='<tr><td colspan="4">Nog geen rapportages in dit dossier.</td></tr>';
        return $html.'</tbody></table></div></main>';
    }
}
