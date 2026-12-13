<?php
declare(strict_types=1);
namespace Brebo\Office\Mail;

/** Optional local text layer of the already authorized, hash-verified PDF.
 * No shell, external provider, new service, permanent file or privileged command.
 */
final class OfficeMailPdfLayout
{
    private const MAX_PDF=10485760;
    private const MAX_TEXT=65536;

    public static function available(): bool
    {
        return function_exists('proc_open')&&function_exists('proc_close')
            &&is_executable('/usr/bin/pdftotext')&&is_executable('/usr/bin/timeout')&&is_executable('/usr/bin/prlimit');
    }

    public static function extract(string $bytes): ?string
    {
        if(!self::available()||strlen($bytes)>self::MAX_PDF||!str_starts_with($bytes,'%PDF-'))return null;
        $dir=sys_get_temp_dir().'/office-mail-layout-'.bin2hex(random_bytes(16));
        if(!@mkdir($dir,0700))return null;
        $input=$dir.'/document.pdf';$output=$dir.'/layout.txt';
        try{
            if(@file_put_contents($input,$bytes,LOCK_EX)!==strlen($bytes)||!@chmod($input,0600)
                ||@file_put_contents($output,'')!==0||!@chmod($output,0600))return null;
            // Whole document or no proposal. Do not silently truncate to the first pages.
            $command=['/usr/bin/timeout','--signal=TERM','--kill-after=1s','8s',
                '/usr/bin/prlimit','--as=536870912','--fsize='.self::MAX_TEXT,'--cpu=6','--',
                '/usr/bin/pdftotext','-layout','-enc','UTF-8',$input,$output];
            $process=@proc_open($command,[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],
                $pipes,$dir,['PATH'=>'/usr/bin:/bin','LANG'=>'C.UTF-8','HOME'=>'/nonexistent','XDG_CACHE_HOME'=>'/nonexistent']);
            if(!is_resource($process))return null;
            if(proc_close($process)!==0||is_link($output)||!is_file($output))return null;
            clearstatcache(true,$output);
            $size=filesize($output);
            if($size===false||$size<1||$size>=self::MAX_TEXT)return null;
            $text=@file_get_contents($output,false,null,0,self::MAX_TEXT);
            if(!is_string($text)||strlen($text)!==$size||!mb_check_encoding($text,'UTF-8')
                ||preg_match('/[\x00-\x08\x0B\x0E-\x1F\x7F]/u',$text)||trim($text)==='')return null;
            return $text;
        }catch(\Throwable){
            return null;
        }finally{
            @unlink($input);@unlink($output);@rmdir($dir);
        }
    }
}
