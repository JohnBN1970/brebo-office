<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportPhotoInstrument
{
    public static function render(
        array $photo,
        array $markers=[],
        array $crop=[]
    ): array {
        $bytes=$photo['bytes']??null;

        if (!is_string($bytes)
            || strlen($bytes)>16000000) {
            throw new \InvalidArgumentException('invalid_photo');
        }

        $info=@getimagesizefromstring($bytes);

        if (!$info
            || !in_array($info['mime'],['image/png','image/jpeg'],true)
            || $info[0]*$info[1]>12000000) {
            throw new \InvalidArgumentException('invalid_photo');
        }

        if (count($markers)>100) {
            throw new \InvalidArgumentException('too_many_markers');
        }

        $positions=[];

        foreach ($markers as $i=>$data) {
            $positions[]=OfficeReportAnnotation::marker($data,$i+1);
        }

        $original=@imagecreatefromstring($bytes);

        if ($original===false) {
            throw new \RuntimeException('photo_decode_failed');
        }

        $left=0;$top=0;$right=$info[0];$bottom=$info[1];
        if ($crop!==[]) {
            foreach (['left','top','right','bottom'] as $key) {
                if (!isset($crop[$key]) || !is_int($crop[$key]) || $crop[$key]<0 || $crop[$key]>100) {
                    imagedestroy($original);
                    throw new \InvalidArgumentException('invalid_photo_crop');
                }
            }
            $left=(int)floor($info[0]*$crop['left']/100);
            $top=(int)floor($info[1]*$crop['top']/100);
            $right=(int)ceil($info[0]*$crop['right']/100);
            $bottom=(int)ceil($info[1]*$crop['bottom']/100);
            if ($right<=$left || $bottom<=$top) {
                imagedestroy($original);
                throw new \InvalidArgumentException('invalid_photo_crop');
            }
        }
        $sourceWidth=$right-$left;$sourceHeight=$bottom-$top;
        $scale=min(1,1600/max($sourceWidth,$sourceHeight));
        $width=max(1,(int)round($sourceWidth*$scale));
        $height=max(1,(int)round($sourceHeight*$scale));

        $canvas=imagecreatetruecolor($width,$height);

        try {
            $white=imagecolorallocate($canvas,255,255,255);
            $red=imagecolorallocate($canvas,180,35,24);

            imagefill($canvas,0,0,$white);

            imagecopyresampled(
                $canvas,$original,
                0,0,$left,$top,
                $width,$height,$sourceWidth,$sourceHeight
            );

            $radius=max(12,(int)round(min($width,$height)*0.025));

            foreach ($positions as $position) {
                $x=(int)round(
                    (($info[0]-1)*$position['x_millionths']/1000000-$left)*$width/$sourceWidth
                );

                $y=(int)round(
                    (($info[1]-1)*$position['y_millionths']/1000000-$top)*$height/$sourceHeight
                );

                if ($x<0 || $y<0 || $x>=$width || $y>=$height) continue;

                imagefilledellipse(
                    $canvas,$x,$y,
                    $radius*2+4,$radius*2+4,$white
                );

                imagefilledellipse(
                    $canvas,$x,$y,
                    $radius*2,$radius*2,$red
                );

                $label=(string)$position['restpoint_id'];
                $font=5;

                imagestring(
                    $canvas,$font,
                    $x-(int)(imagefontwidth($font)*strlen($label)/2),
                    $y-(int)(imagefontheight($font)/2),
                    $label,$white
                );
            }

            ob_start();

            try {
                if (!imagejpeg($canvas,null,90)) {
                    throw new \RuntimeException('photo_encode_failed');
                }

                $output=ob_get_contents();
            } finally {
                ob_end_clean();
            }

            if (!is_string($output) || $output==='') {
                throw new \RuntimeException('photo_encode_failed');
            }

            return [
                'bytes'=>$output,
                'mime_type'=>'image/jpeg',
                'width'=>$width,
                'height'=>$height,
                'original_sha256'=>hash('sha256',$bytes),
                'rendered_sha256'=>hash('sha256',$output),
                'marker_count'=>count($positions)
            ];
        } finally {
            imagedestroy($canvas);
            imagedestroy($original);
        }
    }
}
