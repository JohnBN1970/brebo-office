<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use DomainException;
use ZipArchive;

/** Bounded, read-only transport adapter for ZIP and single-member gzip.
 * No filesystem extraction, nested decompression, executable content or import
 * side effects. An ambiguous archive always needs an exact entry selection.
 */
final class OfficeCompressedSource
{
    public const MAX_BYTES = 20000000;
    public const MAX_ENTRIES = 1000;

    public function read(string $filename,string $bytes,?string $selection=null):array
    {
        if($bytes===''||strlen($bytes)>self::MAX_BYTES)throw new DomainException('Archief ontbreekt of is groter dan 20 MB.');
        $extension=strtolower(pathinfo($filename,PATHINFO_EXTENSION));
        $result=match($extension){
            'zip'=>$this->zip($bytes,$selection),
            'gz','gzip'=>$this->gzip($filename,$bytes,$selection),
            default=>throw new DomainException('Dit archiefformaat wordt nog niet ondersteund. Gebruik ZIP of gzip.'),
        };
        return $result+['archive_sha256'=>hash('sha256',$bytes),'archive_bytes'=>strlen($bytes)];
    }

    private function name(string $name,bool $directory=false):void
    {
        if($directory)$name=rtrim($name,'/');
        if($name===''||strlen($name)>512||!mb_check_encoding($name,'UTF-8')
            ||preg_match('~[\x00-\x1f\x7f\\\\:]~',$name)||str_starts_with($name,'/'))throw new DomainException('Onveilige archiefnaam.');
        foreach(explode('/',$name)as$part)if($part===''||$part==='.'||$part==='..')throw new DomainException('Onveilig archiefpad.');
    }

    private function zip(string $bytes,?string $selection):array
    {
        if(!class_exists(ZipArchive::class))throw new DomainException('ZIP-ondersteuning ontbreekt.');
        $temporary=tempnam(sys_get_temp_dir(),'office-archive-');
        if($temporary===false)throw new DomainException('Tijdelijke archiefbron ontbreekt.');
        $zip=new ZipArchive();$opened=false;
        try{
            if(!chmod($temporary,0600)||file_put_contents($temporary,$bytes,LOCK_EX)!==strlen($bytes))throw new DomainException('Archief kon niet worden geopend.');
            if($zip->open($temporary,ZipArchive::RDONLY|ZipArchive::CHECKCONS)!==true)throw new DomainException('Ongeldig ZIP-archief.');
            $opened=true;
            if($zip->numFiles<1||$zip->numFiles>self::MAX_ENTRIES)throw new DomainException('Ongeldig aantal archiefonderdelen.');
            $entries=[];$seen=[];$total=0;
            for($i=0;$i<$zip->numFiles;$i++){
                $stat=$zip->statIndex($i);if(!is_array($stat))throw new DomainException('Ongeldige archiefmetadata.');
                $name=$stat['name'];$directory=str_ends_with($name,'/');$this->name($name,$directory);
                $key=mb_strtolower(rtrim($name,'/'),'UTF-8');
                if(isset($seen[$key]))throw new DomainException('Dubbele archiefnaam.');
                $seen[$key]=true;
                if(($stat['encryption_method']??null)!==ZipArchive::EM_NONE
                    ||!in_array($stat['comp_method']??null,[ZipArchive::CM_STORE,ZipArchive::CM_DEFLATE],true))throw new DomainException('Versleutelde of niet-ondersteunde archiefonderdelen.');
                $system=0;$attributes=0;
                if(!$zip->getExternalAttributesIndex($i,$system,$attributes))throw new DomainException('Archieftype niet verifieerbaar.');
                if($system===ZipArchive::OPSYS_UNIX){
                    $type=($attributes>>16)&0170000;
                    if(!in_array($type,$directory?[0,0040000]:[0,0100000],true))throw new DomainException('Links en speciale archiefbestanden zijn niet toegestaan.');
                }
                $size=$stat['size']??null;
                if(!is_int($size)||$size<0||$size>self::MAX_BYTES-$total||($directory&&$size!==0))throw new DomainException('Uitgepakte archiefgrootte overschrijdt 20 MB.');
                $total+=$size;
                if(!$directory)$entries[$name]=['name'=>$name,'size'=>$size,'index'=>$i,'crc'=>$stat['crc']];
            }
            if($entries===[])throw new DomainException('Geen bestanden in het archief.');
            $manifest=array_map(static fn(array $e):array=>['name'=>$e['name'],'size'=>$e['size']],array_values($entries));
            $result=['format'=>'zip','entries'=>$manifest,'expanded_bytes'=>$total];
            if($selection===null&&count($entries)!==1)return $result+['status'=>'selection_required'];
            $selection??=(string)array_key_first($entries);
            if(!isset($entries[$selection]))throw new DomainException('Gekozen archiefbestand bestaat niet.');
            $entry=$entries[$selection];
            $stream=$zip->getStreamIndex($entry['index']);
            if(!is_resource($stream))throw new DomainException('Archiefbestand is niet leesbaar.');
            $content='';
            try{
                while(!feof($stream)){
                    $chunk=fread($stream,65536);
                    if($chunk===false||($chunk===''&&!feof($stream))||strlen($chunk)>$entry['size']-strlen($content))throw new DomainException('Archiefbestand wijkt af van opgegeven grootte.');
                    $content.=$chunk;
                }
            }finally{fclose($stream);}
            if(strlen($content)!==$entry['size']||!hash_equals(sprintf('%08x',$entry['crc']&0xffffffff),hash('crc32b',$content)))throw new DomainException('Archiefintegriteit niet bevestigd.');
            return $result+['status'=>'read','entry'=>$selection,'bytes'=>$content,'entry_sha256'=>hash('sha256',$content)];
        }finally{
            if($opened)$zip->close();
            @unlink($temporary);
        }
    }

    private function gzip(string $filename,string $bytes,?string $selection):array
    {
        // The untrusted original filename inside the gzip header is not used.
        $name=preg_replace('/\.(?:gz|gzip)$/i','',basename($filename))??'';
        $this->name($name);
        if($selection!==null&&$selection!==$name)throw new DomainException('Gekozen archiefbestand bestaat niet.');
        $context=inflate_init(ZLIB_ENCODING_GZIP);
        if($context===false)throw new DomainException('gzip-ondersteuning ontbreekt.');
        $content='';$length=strlen($bytes);
        for($offset=0;$offset<$length;$offset+=4096){
            $piece=substr($bytes,$offset,4096);$last=$offset+strlen($piece)===$length;
            $chunk=@inflate_add($context,$piece,$last?ZLIB_FINISH:ZLIB_SYNC_FLUSH);
            if($chunk===false||strlen($chunk)>self::MAX_BYTES-strlen($content))throw new DomainException('Ongeldig of te groot uitgepakt gzip-bestand.');
            $content.=$chunk;
            if(inflate_get_status($context)===ZLIB_STREAM_END&&(!$last||inflate_get_read_len($context)!==$length))throw new DomainException('Meerdere gzip-leden of extra gegevens zijn niet toegestaan.');
        }
        if(inflate_get_status($context)!==ZLIB_STREAM_END||inflate_get_read_len($context)!==$length)throw new DomainException('gzip-integriteit niet bevestigd.');
        return ['format'=>'gzip','entries'=>[['name'=>$name,'size'=>strlen($content)]],'expanded_bytes'=>strlen($content),
            'status'=>'read','entry'=>$name,'bytes'=>$content,'entry_sha256'=>hash('sha256',$content)];
    }
}
