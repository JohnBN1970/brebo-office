<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

final class OfficeCl204KozijnPdfImage
{
    public static function prepare(string $bytes): string
    {
        if (strlen($bytes)<1
            || strlen($bytes)>25*1024*1024) {
            throw new \InvalidArgumentException(
                'Invalid photo size'
            );
        }

        $info = @getimagesizefromstring($bytes);

        if (!$info
            || !in_array(
                $info['mime'],
                ['image/jpeg','image/png'],
                true
            )
            || $info[0]<1
            || $info[1]<1
            || $info[0]*$info[1]>12000000) {
            throw new \InvalidArgumentException(
                'Photo exceeds safe PDF processing limits'
            );
        }

        if (!extension_loaded('gd')) {
            throw new \RuntimeException(
                'GD unavailable'
            );
        }

        $source = @imagecreatefromstring($bytes);

        if (!$source) {
            throw new \RuntimeException(
                'Photo decode failed'
            );
        }

        $target = null;

        try {
            $scale = min(
                1,
                1800/max($info[0],$info[1])
            );

            $width = max(
                1,(int)round($info[0]*$scale)
            );

            $height = max(
                1,(int)round($info[1]*$scale)
            );

            $target = imagecreatetruecolor(
                $width,$height
            );

            if (!$target) {
                throw new \RuntimeException(
                    'Image allocation failed'
                );
            }

            imagefill(
                $target,0,0,
                imagecolorallocate(
                    $target,255,255,255
                )
            );

            imagealphablending($target,true);

            if (!imagecopyresampled(
                $target,$source,
                0,0,0,0,
                $width,$height,
                $info[0],$info[1]
            )) {
                throw new \RuntimeException(
                    'Image resize failed'
                );
            }

            ob_start();

            try {
                if (!imagejpeg($target,null,85)) {
                    throw new \RuntimeException(
                        'JPEG conversion failed'
                    );
                }

                $result = ob_get_contents();
            } finally {
                ob_end_clean();
            }

            if (!is_string($result)
                || $result===''
                || strlen($result)>16000000) {
                throw new \RuntimeException(
                    'Invalid PDF image result'
                );
            }

            return $result;

        } finally {
            imagedestroy($source);

            if ($target instanceof \GdImage) {
                imagedestroy($target);
            }
        }
    }
}
