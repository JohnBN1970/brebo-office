<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportWordRenderer
{
    public static function render(
        array $draft,
        int $revision
    ): string {
        $e=static fn($value):string =>
            htmlspecialchars(
                preg_replace(
                    '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u',
                    '',
                    (string)$value
                )??'',
                ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,
                'UTF-8'
            );

        $paragraph=static function(
            string $text,
            int $size=22,
            bool $bold=false
        ) use ($e):string {
            return '<w:p><w:r><w:rPr>'
                .($bold?'<w:b/>':'')
                .'<w:sz w:val="'.$size.'"/>'
                .'</w:rPr><w:t xml:space="preserve">'
                .$e($text).'</w:t></w:r></w:p>';
        };

        $pageBreak='<w:p><w:r><w:br w:type="page"/></w:r></w:p>';

        $body=$paragraph('BREBO Bouw en Advies B.V.',28,true);
        $body.=$paragraph($draft['title']??'Rapportage',44,true);
        $body.=$paragraph('Concept - revisie '.$revision);
        $body.=$paragraph('NIET DEFINITIEF VRIJGEGEVEN',22,true);
        $body.=$pageBreak;

        $body.=$paragraph('Inhoudsopgave',32,true);

        foreach ($draft['chapters'] as $i=>$chapter) {
            $body.=$paragraph(($i+1).'. '.$chapter['title']);
        }

        foreach ($draft['chapters'] as $i=>$chapter) {
            $body.=$pageBreak;
            $body.=$paragraph(
                ($i+1).'. '.$chapter['title'],32,true
            );

            foreach ($chapter['blocks'] as $block) {
                $data=$block['data'];

                $value=static fn($key):string =>
                    is_scalar($data[$key]??null)
                        ?(string)$data[$key]:'';

                switch ($block['type']) {
                    case 'text':
                        foreach (explode("\n",$value('text')) as $line) {
                            $body.=$paragraph($line);
                        }
                        break;

                    case 'table':
                        $body.=$paragraph($value('title'),26,true);
                        $body.='<w:tbl><w:tblPr><w:tblBorders>';

                        foreach ([
                            'top','left','bottom','right',
                            'insideH','insideV'
                        ] as $edge) {
                            $body.='<w:'.$edge
                                .' w:val="single" w:sz="4" w:color="B8C5D3"/>';
                        }

                        $body.='</w:tblBorders></w:tblPr>';

                        foreach (explode("\n",$value('rows')) as $row) {
                            if (trim($row)==='') continue;

                            $body.='<w:tr>';

                            foreach (explode(';',$row) as $cell) {
                                $body.='<w:tc>'
                                    .$paragraph(trim($cell))
                                    .'</w:tc>';
                            }

                            $body.='</w:tr>';
                        }

                        $body.='</w:tbl>';
                        break;

                    case 'chart':
                        $body.=$paragraph($value('title'),26,true);
                        $body.=$paragraph(
                            'Grafiekwaarden: '.$value('values')
                        );
                        break;

                    case 'risk_matrix':
                        $body.=$paragraph($value('description'));

                        $p=filter_var(
                            $value('probability'),
                            FILTER_VALIDATE_INT
                        );

                        $impact=filter_var(
                            $value('impact'),
                            FILTER_VALIDATE_INT
                        );

                        if ($p>=1 && $p<=5
                            && $impact>=1 && $impact<=5) {
                            $body.=$paragraph(
                                'Risicoscore: '.($p*$impact).'/25',
                                24,true
                            );
                        }
                        break;

                    case 'cost_estimate':
                        $body.=$paragraph($value('description'));

                        $q=str_replace(',','.',$value('quantity'));
                        $price=str_replace(',','.',$value('unit_price'));

                        if (is_numeric($q) && is_numeric($price)
                            && (float)$q>=0 && (float)$price>=0
                            && is_finite((float)$q*(float)$price)) {
                            $body.=$paragraph(
                                $q.' '.$value('unit').' - EUR '.
                                number_format(
                                    (float)$q*(float)$price,
                                    2,',','.'
                                ),24,true
                            );
                        }
                        break;

                    case 'photo':
                    case 'annotation':
                        $body.=$paragraph(
                            'Afbeeldingsreferentie: '.$value('document_id')
                        );
                        $body.=$paragraph($value('caption'));
                        $body.=$paragraph($value('description'));
                        break;

                    case 'page_break':
                        $body.=$pageBreak;
                        break;
                }
            }
        }

        $document='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:body>'.$body
            .'<w:sectPr>'
            .'<w:pgSz w:w="11906" w:h="16838"/>'
            .'<w:pgMar w:top="1020" w:right="1020" w:bottom="1020" w:left="1020"/>'
            .'</w:sectPr></w:body></w:document>';

        $types='<?xml version="1.0" encoding="UTF-8"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .'</Types>';

        $rels='<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'</Relationships>';

        $path=tempnam(sys_get_temp_dir(),'brebo-docx-');

        if ($path===false) {
            throw new \RuntimeException('docx_temp_failed');
        }

        try {
            $zip=new \ZipArchive();

            if ($zip->open($path,\ZipArchive::OVERWRITE)!==true) {
                throw new \RuntimeException('docx_zip_failed');
            }

            $ok=$zip->addFromString('[Content_Types].xml',$types)
                && $zip->addFromString('_rels/.rels',$rels)
                && $zip->addFromString('word/document.xml',$document);

            $closed=$zip->close();

            if (!$ok || !$closed) {
                throw new \RuntimeException('docx_write_failed');
            }

            $bytes=file_get_contents($path);

            if ($bytes===false) {
                throw new \RuntimeException('docx_read_failed');
            }

            return $bytes;
        } finally {
            @unlink($path);
        }
    }
}
