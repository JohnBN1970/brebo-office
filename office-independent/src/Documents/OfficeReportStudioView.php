<?php
declare(strict_types=1);

final class OfficeReportStudioView
{
    public static function render(array $draft, string $assetUrl = '/report-studio.js'): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $json = json_encode($draft, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        return '<section class="office-report-studio" data-report-studio aria-label="Rapportagestudio" data-draft="' . $e($json) . '">'
            . '<h1>Rapportagestudio</h1><p role="status" data-report-status>Concept — wijzigingen nog niet opgeslagen</p>'
            . '<div style="display:grid;grid-template-columns:minmax(10rem,1fr) minmax(0,3fr) minmax(10rem,1fr);gap:1rem">'
            . '<nav aria-label="Hoofdstukken"><h2>Hoofdstukken</h2><div data-report-chapters></div><button type="button" data-report-add-chapter>Hoofdstuk toevoegen</button></nav>'
            . '<div data-report-pages aria-label="Rapportvoorbeeld"></div>'
            . '<aside aria-label="Instrumenten"><h2>Instrumenten</h2><div data-report-tools></div></aside></div>'
            . '<noscript>JavaScript is vereist voor de concepteditor.</noscript></section>'
            . '<script defer src="' . $e($assetUrl) . '"></script>';
    }
}
