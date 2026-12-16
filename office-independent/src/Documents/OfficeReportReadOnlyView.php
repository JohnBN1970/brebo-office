<?php
declare(strict_types=1);

final class OfficeReportReadOnlyView
{
    public static function render(array $draft,int $revision): string
    {
        $e=static fn($v)=>htmlspecialchars(
            (string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'
        );

        $html='<main class="office-report-readonly">';
        $html.='<h1>Rapportagestudio</h1>';
        $html.='<p role="status">Alleen lezen - revisie '.$revision.'</p>';

        foreach ($draft['chapters']??[] as $chapter) {
            $html.='<section><h2>'.$e($chapter['title']??'Hoofdstuk').'</h2>';

            foreach ($chapter['blocks']??[] as $block) {
                $html.='<article><h3>'.$e($block['type']??'Onderdeel').'</h3>';
                $html.='<pre style="white-space:pre-wrap">';
                $html.=$e(json_encode(
                    $block['data']??$block,
                    JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR
                ));
                $html.='</pre></article>';
            }

            $html.='</section>';
        }

        return $html.'</main>';
    }
}
