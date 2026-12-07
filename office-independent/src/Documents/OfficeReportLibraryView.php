<?php
declare(strict_types=1);

final class OfficeReportLibraryView
{
    public static function render(
        array $reports,
        string $type,
        string $id,
        bool $canEdit
    ): string {
        $e=static fn($v)=>htmlspecialchars(
            (string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'
        );

        $base='/office-test/rapportagestudio?context='
            .rawurlencode($type).'&id='.rawurlencode($id);

        $html='<main><h1>Rapportagebibliotheek</h1>';
        $html.='<p>'.count($reports).' rapportages</p>';

        if ($canEdit) {
            $url=$base.'&report=R-'.bin2hex(random_bytes(16));
            $html.='<p><a href="'.$e($url).'">Nieuwe rapportage</a></p>';
        }

        $html.='<table><thead><tr>';
        $html.='<th>Rapportage</th><th>Revisie</th>';
        $html.='<th>Gewijzigd</th><th>Actie</th>';
        $html.='</tr></thead><tbody>';

        foreach ($reports as $report) {
            $url=$base.'&report='.rawurlencode($report['report_id']);

            $html.='<tr><td>'.$e($report['report_id']).'</td>';
            $html.='<td>'.$e($report['revision']).'</td>';
            $html.='<td>'.$e($report['updated_at']).'</td>';
            $html.='<td><a href="'.$e($url).'">Openen</a></td></tr>';
        }

        return $html.'</tbody></table></main>';
    }
}
