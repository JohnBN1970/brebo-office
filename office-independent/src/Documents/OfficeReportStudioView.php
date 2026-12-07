<?php
declare(strict_types=1);

final class OfficeReportStudioView
{
    public static function render(array $draft): string
    {
        $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<section class="office-report-studio" aria-label="Rapportagestudio"><h1>Rapportagestudio</h1><p>Conceptweergave</p><div class="report-studio-layout" style="display:grid;grid-template-columns:minmax(10rem,1fr) minmax(0,3fr) minmax(10rem,1fr);gap:1rem">';
        $html .= '<nav aria-label="Hoofdstukken"><h2>Hoofdstukken</h2>';
        foreach (($draft['chapters'] ?? []) as $index => $chapter) {
            $html .= '<p><a href="#report-chapter-' . (int)$index . '">' . $escape((string)$chapter['title']) . '</a></p>';
        }
        $html .= '</nav><main aria-label="Rapportvoorbeeld">';
        foreach (($draft['chapters'] ?? []) as $index => $chapter) {
            $html .= '<article id="report-chapter-' . (int)$index . '" style="background:white;color:#24354a;max-width:210mm;min-height:297mm;padding:8%;box-sizing:border-box;margin-bottom:1rem;border:1px solid #ddd"><h2>' . $escape((string)$chapter['title']) . '</h2>';
            foreach (($chapter['blocks'] ?? []) as $block) {
                if ($block['type'] === 'text') {
                    $html .= '<p>' . nl2br($escape((string)($block['data']['text'] ?? ''))) . '</p>';
                } else {
                    $html .= '<p>' . $escape((string)$block['type']) . ' — weergave nog niet beschikbaar</p>';
                }
            }
            $html .= '</article>';
        }
        $html .= '</main><aside aria-label="Instrumenten"><h2>Instrumenten</h2><p>Beschikbare bloktypen (bediening volgt)</p><ul>';
        foreach (['Tekst','Foto','Annotatie','Tabel','Grafiek','Risicomatrix','Kostenraming','Pagina-einde'] as $label) {
            $html .= '<li>' . $escape($label) . '</li>';
        }
        return $html . '</ul></aside></div></section>';
    }
}
