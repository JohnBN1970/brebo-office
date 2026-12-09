<?php
declare(strict_types=1);

final class OfficeReportPrintView
{
    public static function render(
        array $draft,
        int $revision,
        ?\Closure $photoResolver=null
    ): string {
        $e=static fn($value):string =>
            htmlspecialchars(
                (string)$value,
                ENT_QUOTES|ENT_SUBSTITUTE,
                'UTF-8'
            );

        $title=$draft['title']??'Rapportage';

        $html='<main class="report-print">';
        $html.='<section class="report-cover">';
        $html.='<h2>BREBO Bouw en Advies</h2>';
        $html.='<h1>'.$e($title).'</h1>';
        $html.='<p>Concept - revisie '.$revision.'</p>';
        $html.='</section>';

        $html.='<section class="report-contents">';
        $html.='<h2>Inhoudsopgave</h2><ol>';

        foreach ($draft['chapters'] as $chapter) {
            $html.='<li>'.$e($chapter['title']).'</li>';
        }

        $html.='</ol></section>';

        foreach ($draft['chapters'] as $i=>$chapter) {
            $html.='<section class="report-print-chapter">';
            $html.='<h2>'.($i+1).'. '.$e($chapter['title']).'</h2>';

            foreach ($chapter['blocks'] as $block) {
                $data=$block['data'];
                $value=static fn($key):string =>
                    is_scalar($data[$key]??null)
                        ?(string)$data[$key]:'';

                switch ($block['type']) {
                    case 'text':
                        $tag=($data['style']??'')==='heading'?'h3':'p';
                        $content=nl2br($e($value('text')));
                        foreach (['bold'=>'strong','italic'=>'em','underline'=>'u'] as $flag=>$element) {
                            if (($data[$flag]??false)===true) $content='<'.$element.'>'.$content.'</'.$element.'>';
                        }
                        $html.='<'.$tag.'>'.$content.'</'.$tag.'>';
                        break;

                    case 'table':
                        $html.='<h3>'.$e($value('title')).'</h3>';
                        $html.='<table>';
                        foreach (explode("\n",$value('rows')) as $row) {
                            if (trim($row)==='') continue;
                            $html.='<tr>';
                            foreach (explode(';',$row) as $cell) {
                                $html.='<td>'.$e(trim($cell)).'</td>';
                            }
                            $html.='</tr>';
                        }
                        $html.='</table>';
                        break;

                    case 'chart':
                        $html.='<h3>'.$e($value('title')).'</h3>';
                        $values=[];
                        foreach (preg_split('/[;\n]/',$value('values')) as $raw) {
                            $raw=str_replace(',','.',trim($raw));
                            if (is_numeric($raw)
                                && is_finite((float)$raw)
                                && (float)$raw>=0) {
                                $values[]=(float)$raw;
                            }
                        }
                        $max=max(1,...$values);
                        foreach ($values as $v) {
                            $html.='<div class="report-print-bar">'
                                .'<span style="display:inline-block;background:#315b91;height:16px;width:'
                                .round(80*$v/$max,2).'%"></span> '
                                .$e($v).'</div>';
                        }
                        break;

                    case 'risk_matrix':
                        $html.='<p>'.$e($value('description')).'</p>';
                        $p=filter_var($value('probability'),FILTER_VALIDATE_INT);
                        $impact=filter_var($value('impact'),FILTER_VALIDATE_INT);
                        if ($p>=1 && $p<=5 && $impact>=1 && $impact<=5) {
                            $html.='<strong>Risicoscore: '.($p*$impact).'/25</strong>';
                        }
                        break;

                    case 'cost_estimate':
                        $q=str_replace(',','.',$value('quantity'));
                        $price=str_replace(',','.',$value('unit_price'));
                        $html.='<p>'.$e($value('description')).'</p>';
                        if (is_numeric($q) && is_numeric($price)
                            && (float)$q>=0 && (float)$price>=0
                            && is_finite((float)$q*(float)$price)) {
                            $html.='<p>'.$e($q).' '.$e($value('unit'))
                                .' - EUR '.number_format(
                                    (float)$q*(float)$price,2,',','.'
                                ).'</p>';
                        }
                        break;

                    case 'photo':
                    case 'annotation':
                        if ($photoResolver!==null) {
                            $photo=$photoResolver(
                                $value('document_id')
                            );

                            $html.=\Brebo\Office\Documents\OfficeReportPhotoHtml::render(
                                $photo,
                                $block['type']==='annotation'?[$data]:[],
                                $value('caption'),
                                $value('description'),
                                $value('size'),
                                 $data['crop']??[]
                            );

                            break;
                        }

                        $html.='<p>Afbeeldingsreferentie: '
                            .$e($value('document_id')).'</p>';
                        $html.='<p>'.$e($value('caption')).' '
                            .$e($value('description')).'</p>';
                        break;

                    case 'page_break':
                        $html.='<div class="report-page-break"></div>';
                        break;
                }
            }

            $html.='</section>';
        }

        return $html.'</main>';
    }
}
