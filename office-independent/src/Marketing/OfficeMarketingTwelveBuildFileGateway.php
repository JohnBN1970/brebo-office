<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

use Brebo\Office\Integrations\TwelveBuild\TwelveBuildDocumentSelection;

/** The authenticated web process can reach only the local protected socket, never the API credentials. */
final class OfficeMarketingTwelveBuildFileGateway
{
    public const SOCKET='unix:///run/brebo-office-test-twelvebuild-files.sock';
    private readonly \Closure $connect;

    public function __construct(?\Closure $connect=null)
    {
        $this->connect=$connect??static function(){
            $errno=0;$error='';
            return @stream_socket_client(self::SOCKET,$errno,$error,3,STREAM_CLIENT_CONNECT);
        };
    }

    public function fetch(array $source,array $doc): array
    {
        if(!TwelveBuildDocumentSelection::eligible($doc)||!is_string($source['external_id']??null)
            ||!TwelveBuildDocumentSelection::validId($source['external_id'])||!is_string($source['source_last_updated']??null)
            ||!preg_match('/^[0-9]{1,20}$/D',$source['source_last_updated']))
            throw new \InvalidArgumentException('Invalid file reference.');
        $size=TwelveBuildDocumentSelection::size($doc);
        $pdf=TwelveBuildDocumentSelection::pdf($doc);
        $request=json_encode(['invitation'=>$source['external_id'],'revision'=>$source['source_last_updated'],
            'type'=>$doc['type'],'document'=>$doc['id']],JSON_THROW_ON_ERROR)."\n";
        $socket=($this->connect)();
        if(!is_resource($socket))throw new \RuntimeException('Private file service unavailable.');
        $file=null;
        try{
            stream_set_timeout($socket,150);
            if(fwrite($socket,$request)!==strlen($request))throw new \RuntimeException('Private file request failed.');
            $header=fgets($socket,512);
            if(!is_string($header)||!str_ends_with($header,"\n"))throw new \RuntimeException('Invalid file service response.');
            $response=json_decode($header,true,8,JSON_THROW_ON_ERROR);
            if($response!==['status'=>'ok','size'=>$size,'pdf'=>$pdf])throw new \RuntimeException('File service did not verify requested document.');
            $file=tmpfile();
            if($file===false||stream_copy_to_stream($socket,$file,$size)!==$size
                ||fread($socket,1)!==''||!feof($socket)||stream_get_meta_data($socket)['timed_out'])
                throw new \RuntimeException('Incomplete file service response.');
            rewind($file);
            if($pdf&&fread($file,5)!=='%PDF-')throw new \RuntimeException('Invalid PDF response.');
            rewind($file);
            return ['stream'=>$file,'size'=>$size,'pdf'=>$pdf,'filename'=>TwelveBuildDocumentSelection::filename($doc)];
        }catch(\Throwable $error){
            if(is_resource($file))fclose($file);throw $error;
        }finally{fclose($socket);}
    }

    public static function emit(array $file): void
    {
        $name=$file['filename'];
        $fallback=preg_replace('/[^A-Za-z0-9._ -]/','_', $name);
        if(!is_string($fallback)||trim($fallback)==='')$fallback='12build-document';
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: sandbox; default-src 'none'; base-uri 'none'; frame-ancestors 'none'");
        header('Content-Type: '.($file['pdf']?'application/pdf':'application/octet-stream'));
        header('Content-Length: '.(string)$file['size']);
        header('Content-Disposition: '.($file['pdf']?'inline':'attachment').'; filename="'.$fallback.'"; filename*=UTF-8\'\''.rawurlencode($name));
        try{fpassthru($file['stream']);}finally{fclose($file['stream']);}
    }
}
