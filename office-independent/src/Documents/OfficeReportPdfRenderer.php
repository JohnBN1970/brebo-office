<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

require_once __DIR__.'/OfficeReportPhotoInstrument.php';

final class OfficeReportPdfRenderer
{
    /** Avoid splitting a multibyte character in long research notes or URLs. */
    private static function wrapParagraph(string $paragraph): array
    {
        if(!preg_match('/[\x80-\xff]/',$paragraph))return explode("\n",wordwrap($paragraph,80,"\n",true));
        $lines=[];
        while(strlen($paragraph)>80){
            $part=substr($paragraph,0,80);
            while($part!==''&&preg_match('//u',$part)!==1)$part=substr($part,0,-1);
            if($part==='')throw new \InvalidArgumentException('invalid_report_text_encoding');
            $cut=strrpos($part,' ');
            $cut=$cut!==false&&$cut>0?$cut:strlen($part);
            $lines[]=substr($paragraph,0,$cut);
            $paragraph=ltrim(substr($paragraph,$cut),' ');
        }
        $lines[]=$paragraph;
        return $lines;
    }

    public static function render(
        array $draft,
        int $revision,
        ?\Closure $photoResolver=null,
        ?string $issuedNumber=null
    ): string {

        if ($issuedNumber!==null
            && !preg_match('/^R[0-9]{4}-[0-9]{6,}$/D',$issuedNumber)) {
            throw new \InvalidArgumentException('invalid_report_number');
        }

        $label=$issuedNumber===null
            ?'Concept'
            :'Definitief - '.$issuedNumber;

        if ($issuedNumber!==null && $photoResolver===null) {
            foreach ($draft['chapters'] as $chapter) {
                foreach ($chapter['blocks'] as $block) {
                    if (in_array(
                        $block['type'],['photo','annotation'],true
                    )) {
                        throw new \RuntimeException('photo_resolver_required');
                    }
                }
            }
        }

        $pdf=new OfficePdfWriter();

        $title=$draft['title']??'Rapportage';

        $pdf->heading('Rapportage',$label.' - revisie '.$revision);

        $y=180;

        $write=static function(
            string $text,
            float $size=11, bool $bold=false, bool $italic=false, bool $underline=false
        ) use ($pdf,&$y,$label):void {
            foreach (explode("\n",$text) as $paragraph) {
                $lines=self::wrapParagraph($paragraph);

                foreach ($lines as $line) {
                    if ($y>765) {
                        $pdf->finishPage();
                        $pdf->heading('Rapportage',$label.' - vervolg');
                        $y=165;
                    }

                    $pdf->text(42,$y,$line,$size,$bold,$italic,$underline);
                    $y+=max(17,$size+6);
                }
            }

            $y+=5;
        };

        $write($title,18);
        $write('BREBO Bouw en Advies B.V.');
        $write($issuedNumber===null
            ?'CONCEPT - NIET DEFINITIEF VRIJGEGEVEN'
            :'DEFINITIEF - '.$issuedNumber);

        $pdf->finishPage();
        $pdf->heading('Inhoudsopgave');
        $y=165;

        foreach ($draft['chapters'] as $i=>$chapter) {
            $write(($i+1).'. '.$chapter['title']);
        }

        foreach ($draft['chapters'] as $i=>$chapter) {
            $pdf->finishPage();
            $pdf->heading('Rapportage',$label.' - revisie '.$revision);
            $y=165;

            $write(($i+1).'. '.$chapter['title'],16);

            foreach ($chapter['blocks'] as $block) {
                $data=$block['data'];

                $value=static fn($key):string =>
                    is_scalar($data[$key]??null)
                        ?(string)$data[$key]:'';

                switch ($block['type']) {
                    case 'text':
                        $write($value('text'),($data['style']??'')==='heading'?16:11,($data['style']??'')==='heading'||($data['bold']??false)===true,($data['italic']??false)===true,($data['underline']??false)===true);
                        break;

                    case 'table':
                        $write($value('title'),13);
                        foreach (explode("\n",$value('rows')) as $row) {
                            $write(str_replace(';',' | ',$row));
                        }
                        break;

                    case 'chart':
                        $write($value('title'),13);
                        $write('Grafiekwaarden: '.$value('values'));
                        break;

                    case 'risk_matrix':
                        $write($value('description'));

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
                            $write('Risicoscore: '.($p*$impact).'/25');
                        }
                        break;

                    case 'cost_estimate':
                        $write($value('description'));

                        $q=str_replace(',','.',$value('quantity'));
                        $price=str_replace(',','.',$value('unit_price'));

                        if (is_numeric($q) && is_numeric($price)
                            && (float)$q>=0 && (float)$price>=0
                            && is_finite((float)$q*(float)$price)) {
                            $write(
                                $q.' '.$value('unit').' - EUR '.
                                number_format(
                                    (float)$q*(float)$price,
                                    2,',','.'
                                )
                            );
                        }
                        break;

                    case 'photo':
                    case 'annotation':
                        if ($photoResolver!==null) {
                            $photo=$photoResolver($value('document_id'));

                            $markers=$block['type']==='annotation'
                                ?[$data]:[];

                            $rendered=OfficeReportPhotoInstrument::render(
                                $photo,$markers,$data['crop']??[]
                            );

                            $width=min(
                                match($data['size']??'large'){'small'=>250,'medium'=>375,default=>500},
                                340*$rendered['width']/$rendered['height']
                            );

                            $height=$width*$rendered['height']
                                /$rendered['width'];

                            if ($y+$height>765) {
                                $pdf->finishPage();
                                $pdf->heading('Rapportage',$label.' - vervolg');
                                $y=165;
                            }

                            $pdf->image(
                                $rendered['bytes'],
                                42,$y,$width,$height
                            );

                            $y+=$height+18;

                            $write($value('caption'));
                            $write($value('description'));
                            break;
                        }

                        $write(
                            'Afbeeldingsreferentie: '.
                            $value('document_id')
                        );
                        $write($value('caption'));
                        $write($value('description'));
                        break;

                    case 'page_break':
                        $pdf->finishPage();
                        $pdf->heading('Rapportage',$label.' - vervolg');
                        $y=165;
                        break;
                }
            }
        }

        return $pdf->render();
    }
}
