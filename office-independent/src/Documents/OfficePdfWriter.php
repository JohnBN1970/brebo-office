<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

final class OfficePdfWriter
{
    private array $objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>',2=>'',3=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>'];
    private array $pages=[];
    private string $stream='';
    private array $images=[];
    private int $pageWidth=595;
    private array $pageMarks=[];
    private array $pendingPageReferences=[];
    private array $pageReferenceStreams=[];

    /** References use actual pagination, including intervening landscape pages. */
    public function markPage(string $key):void
    {
        if(!preg_match('/^[a-z0-9-]{1,60}$/D',$key)||isset($this->pageMarks[$key]))throw new \InvalidArgumentException('Invalid or duplicate PDF page mark.');
        $this->pageMarks[$key]=count($this->pages)+1;
    }

    public function pageReference(float $x,float $y,string $key,float $size=11):void
    {
        if(!preg_match('/^[a-z0-9-]{1,60}$/D',$key))throw new \InvalidArgumentException('Invalid PDF page reference.');
        $start=strlen($this->stream);
        $this->text($x,$y,'000000',$size,true);
        $offset=strpos($this->stream,'(000000) Tj',$start);
        if($offset===false)throw new \LogicException('PDF reference placeholder missing.');
        $this->pendingPageReferences[]=['offset'=>$offset+1,'key'=>$key];
    }
    /** Both supported layouts have the same 842pt height; existing A4 coordinates stay unchanged. */
    public function setPageFormat(string $format):void
    {
        $width=match($format){'a4-portrait'=>595,'a3-landscape'=>1191,default=>throw new \InvalidArgumentException('Unsupported PDF page format.')};
        $this->finishPage();
        $this->pageWidth=$width;
    }
    /** Vector primitives use the same top-left page coordinates as text(). */
    public function rectangle(float $x,float $top,float $width,float $height,array $rgb=[0.08,0.18,0.27]): void
    {
        $color=$this->vectorColor($rgb);
        foreach ([$x,$top,$width,$height] as $v) if (!is_finite($v)) throw new \InvalidArgumentException('Invalid PDF coordinates.');
        if ($width<0 || $height<0) throw new \InvalidArgumentException('Invalid PDF rectangle.');
        $this->stream.=sprintf("q %s rg %.2F %.2F %.2F %.2F re f Q\n",$color,$x,842-$top-$height,$width,$height);
    }
    public function line(float $x1,float $y1,float $x2,float $y2,array $rgb=[0.78,0.83,0.86],float $width=1): void
    {
        $color=$this->vectorColor($rgb);
        foreach ([$x1,$y1,$x2,$y2,$width] as $v) if (!is_finite($v)) throw new \InvalidArgumentException('Invalid PDF coordinates.');
        if ($width<=0 || $width>20) throw new \InvalidArgumentException('Invalid PDF line width.');
        $this->stream.=sprintf("q %s RG %.2F w %.2F %.2F m %.2F %.2F l S Q\n",$color,$width,$x1,842-$y1,$x2,842-$y2);
    }
    public function coloredText(float $x,float $y,string $text,float $size=10,bool $bold=false,array $rgb=[0.08,0.18,0.27]): void
    {
        $color=$this->vectorColor($rgb);
        $bytes=iconv('UTF-8','Windows-1252//TRANSLIT',$text);
        if ($bytes===false) throw new \RuntimeException('PDF encoding failed.');
        $bytes=str_replace(['\\','(',')',"\r","\n"],['\\\\','\\(','\\)',' ',' '],$bytes);
        $this->stream.=sprintf("q %s rg BT /%s %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET Q\n",$color,$bold?'F2':'F1',$size,$x,842-$y,$bytes);
    }
    private function vectorColor(array $rgb):string
    {
        if (count($rgb)!==3) throw new \InvalidArgumentException('Invalid PDF color.');
        foreach ($rgb as $v) if (!is_numeric($v) || !is_finite((float)$v) || $v<0 || $v>1) throw new \InvalidArgumentException('Invalid PDF color.');
        return sprintf('%.3F %.3F %.3F',...array_values($rgb));
    }
    public function text(float $x,float $y,string $text,float $size=10,bool $bold=false,bool $italic=false,bool $underline=false): void
    {
        $bytes=iconv('UTF-8','Windows-1252//TRANSLIT',$text);
        if ($bytes===false) throw new \RuntimeException('PDF encoding failed.');
        $bytes=str_replace(['\\','(',')',"\r","\n"],['\\\\','\\(','\\)',' ',' '],$bytes);
        $font=$bold?($italic?'F4':'F2'):($italic?'F3':'F1');
        $this->stream.=sprintf("0 g BT /%s %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET\n",$font,$size,$x,842-$y,$bytes);
        if ($underline) {
            $width=strlen(iconv('UTF-8','Windows-1252//TRANSLIT',$text))*$size*0.5;
            $this->stream.=sprintf("q 0 G 0.5 w %.2F %.2F m %.2F %.2F l S Q\n",$x,840-$y,$x+$width,840-$y);
        }
    }
    public function image(string $bytes,float $x,float $top,float $width,float $height,array $markers=[]): void
    {
        if (strlen($bytes)>16000000) throw new \InvalidArgumentException('Image too large.');
        $info=@getimagesizefromstring($bytes);
        if (!$info || !in_array($info['mime'],['image/jpeg','image/png'],true) || $info[0]*$info[1]>12000000) throw new \InvalidArgumentException('Invalid image.');
        if (!extension_loaded('gd')) throw new \RuntimeException('GD image conversion unavailable.');
        $source=@imagecreatefromstring($bytes);
        if (!$source) throw new \RuntimeException('Image decode failed.');
        $scale=min(1,2400/max($info[0],$info[1]));
        $w=max(1,(int)round($info[0]*$scale));$h=max(1,(int)round($info[1]*$scale));
        $target=imagecreatetruecolor($w,$h);
        if (!$target) throw new \RuntimeException('Image allocation failed.');
        imagefill($target,0,0,imagecolorallocate($target,255,255,255));
        imagealphablending($target,true);
        if (!imagecopyresampled($target,$source,0,0,0,0,$w,$h,$info[0],$info[1])) throw new \RuntimeException('Image resize failed.');
        ob_start();
        try {
            if (!imagejpeg($target,null,90)) throw new \RuntimeException('Image conversion failed.');
            $jpeg=ob_get_contents();
        } finally { ob_end_clean(); }
        if (!is_string($jpeg)) throw new \RuntimeException('Image conversion failed.');
        $this->jpeg($jpeg,$x,$top,$width,$height,$markers);
    }
    public function jpeg(string $bytes,float $x,float $top,float $width,float $height,array $markers=[]): void
    {
        $info=@getimagesizefromstring($bytes);
        if (!$info || $info['mime']!=='image/jpeg' || ($info['channels']??0)!==3 || strlen($bytes)>16000000 || $info[0]*$info[1]>25000000) throw new \InvalidArgumentException('Invalid RGB JPEG.');
        $scale=min($width/$info[0],$height/$info[1]);
        $w=$info[0]*$scale;$h=$info[1]*$scale;
        $id=count($this->objects)+1;$name='Im'.$id;
        $this->objects[$id]='<< /Type /XObject /Subtype /Image /Width '.$info[0].' /Height '.$info[1].' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '.strlen($bytes)." >>\nstream\n".$bytes."\nendstream";
        $this->images[$name]=$id;
        $this->stream.=sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n",$w,$h,$x,842-$top-$h,$name);
        foreach ($markers as $m) {
            $a=(int)$m['x_millionths'];$b=(int)$m['y_millionths'];
            if (min($a,$b)<0 || max($a,$b)>1000000) throw new \InvalidArgumentException('Invalid marker.');
            $cx=$x+$w*$a/1000000;$cy=842-$top-$h*$b/1000000;
            $color=match($m['status']){'accepted'=>'0.09 0.45 0.24','recheck'=>'0.64 0.35 0',default=>'0.71 0.14 0.09'};
            $this->stream.=sprintf("q %s rg %.2F %.2F 16 14 re f 1 g BT /F1 8 Tf 1 0 0 1 %.2F %.2F Tm (%d) Tj ET Q\n",$color,$cx-8,$cy-7,$cx-6,$cy-3,(int)$m['restpoint_id']);
        }
    }
    public function heading(string $title,string $subtitle=''): void
    {
        $logo=json_decode(file_get_contents(dirname(__DIR__).'/Sales/brebo-logo.rgb.json'),true,8,JSON_THROW_ON_ERROR);
        $bytes=base64_decode($logo['data'],true);
        if ($bytes===false) throw new \RuntimeException('Invalid BREBO logo.');
        $id=count($this->objects)+1;
        $this->objects[$id]='<< /Type /XObject /Subtype /Image /Width '.(int)$logo['width'].' /Height '.(int)$logo['height'].' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode /Length '.strlen($bytes)." >>\nstream\n".$bytes."\nendstream";
        $name='Im'.$id;$this->images[$name]=$id;
        $this->stream.=sprintf("q 150 0 0 45 42 755 cm /%s Do Q\n",$name);
        $this->text(42,115,$title,18);
        $this->text(42,134,$subtitle,10);
        $this->stream.='0.7 G 42 695 m '.($this->pageWidth-42)." 695 l S\n";
    }
    public function finishPage(): void
    {
        if ($this->stream==='') return;
        $this->stream.='0.7 G 42 42 m '.($this->pageWidth-42)." 42 l S\n";
        $this->text(42,817,'BREBO Bouw en Advies B.V.',8);
        $this->text($this->pageWidth-100,817,'Pagina '.(count($this->pages)+1),8);
        $fonts='/F1 3 0 R ';
        foreach (['F2'=>'Helvetica-Bold','F3'=>'Helvetica-Oblique','F4'=>'Helvetica-BoldOblique'] as $name=>$base) {
            $fontId=count($this->objects)+1;
            $this->objects[$fontId]='<< /Type /Font /Subtype /Type1 /BaseFont /'.$base.' /Encoding /WinAnsiEncoding >>';
            $fonts.='/'.$name.' '.$fontId.' 0 R ';
        }
        $id=count($this->objects)+1;$streamId=$id+1;
        $resources='';foreach($this->images as $name=>$imageId)$resources.='/'.$name.' '.$imageId.' 0 R ';
        $this->objects[$id]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.$this->pageWidth.' 842] /Resources << /Font << '.$fonts.' >> /XObject << '.$resources.' >> >> /Contents '.$streamId.' 0 R >>';
        $this->objects[$streamId]='<< /Length '.strlen($this->stream)." >>\nstream\n".$this->stream."endstream";
        if($this->pendingPageReferences!==[]){
            $this->pageReferenceStreams[$streamId]=['stream'=>$this->stream,'references'=>$this->pendingPageReferences];
        }
        $this->pages[]=$id.' 0 R';$this->stream='';$this->images=[];$this->pendingPageReferences=[];
    }
    public function render(): string
    {
        $this->finishPage();
        if (!$this->pages) throw new \LogicException('No PDF pages.');
        foreach($this->pageReferenceStreams as $id=>$record){
            $stream=$record['stream'];
            foreach(array_reverse($record['references']) as $reference){
                $page=$this->pageMarks[$reference['key']]??null;
                if($page===null||$page>count($this->pages))throw new \LogicException('Unresolved PDF page reference.');
                $stream=substr_replace($stream,(string)$page,$reference['offset'],6);
            }
            $this->objects[$id]='<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
        }
        $this->objects[2]='<< /Type /Pages /Kids ['.implode(' ',$this->pages).'] /Count '.count($this->pages).' >>';
        $out="%PDF-1.4\n%\xe2\xe3\xcf\xd3\n";$offsets=[];
        foreach($this->objects as $id=>$object){$offsets[$id]=strlen($out);$out.=$id." 0 obj\n".$object."\nendobj\n";}
        $xref=strlen($out);$count=count($this->objects)+1;
        $out.="xref\n0 ".$count."\n0000000000 65535 f \n";
        for($id=1;$id<$count;$id++)$out.=sprintf("%010d 00000 n \n",$offsets[$id]);
        return $out."trailer\n<< /Size ".$count." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }
}
