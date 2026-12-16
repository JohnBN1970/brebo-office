<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportAnnotation
{
    public static function marker(
        array $data,
        int $number
    ): array {
        if ($number<1) {
            throw new \InvalidArgumentException(
                'invalid_marker_number'
            );
        }

        $coordinates=[];

        foreach (['x','y'] as $axis) {
            $raw=$data[$axis]??null;

            if (!is_string($raw)
                && !is_int($raw)
                && !is_float($raw)) {
                throw new \InvalidArgumentException(
                    'invalid_marker_coordinate'
                );
            }

            $raw=str_replace(',','.',trim((string)$raw));

            if (!is_numeric($raw)
                || !is_finite((float)$raw)
                || (float)$raw<0
                || (float)$raw>100) {
                throw new \InvalidArgumentException(
                    'invalid_marker_coordinate'
                );
            }

            $coordinates[$axis.'_millionths']=
                (int)round((float)$raw*10000);
        }

        return $coordinates+[
            'restpoint_id'=>$number,
            'status'=>'open'
        ];
    }
}
