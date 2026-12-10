<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportPhotoHtml
{
    public static function render(
        array $photo,
        array $markers=[],
        string $caption='',
        string $description='', string $size='large', array $crop=[]
    ): string {
        $rendered=OfficeReportPhotoInstrument::render(
            $photo,$markers,$crop
        );

        $escape=static fn(string $value):string =>
            htmlspecialchars(
                $value,
                ENT_QUOTES|ENT_SUBSTITUTE,
                'UTF-8'
            );

        $width=match($size){'small'=>'50%','medium'=>'75%',default=>'100%'};
        return '<figure class="report-print-photo" style="max-width:'.$width.'">'
            .'<img alt="'.$escape($caption).'"'
            .' src="data:image/jpeg;base64,'
            .base64_encode($rendered['bytes']).'">'
            .'<figcaption>'
            .$escape($caption)
            .'<p>'.$escape($description).'</p>'
            .'</figcaption></figure>';
    }
}
