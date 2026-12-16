<?php
declare(strict_types=1);

namespace Brebo\Office\Integrations\TwelveBuild;

/** Fixed HTTPS route candidate; never follow provider paths, redirects or user URLs. */
final class TwelveBuildFileTransport
{
    public function __invoke(#[\SensitiveParameter] string $url,#[\SensitiveParameter] array $request,#[\SensitiveParameter] array $headers): array
    {
        $base=TwelveBuildPrivateConfig::BASE_URL;
        if(!str_starts_with($url,$base.'/file/')){
            // The same reviewed JSON transport authenticates and rechecks invitation membership.
            if(!str_starts_with($url,$base.'/')||!preg_match('~^/(?:tokens|invitation/[1-9][0-9]{0,127}/(?:projectDocuments|communication))$~D',substr($url,strlen($base))))
                throw new \RuntimeException('TWELVEBUILD_FILE_ROUTE_DENIED');
            return (new TwelveBuildHttpTransport())($url,$request,$headers);
        }
        $path=substr($url,strlen($base));
        if(!preg_match('~^/file/([A-Za-z]+)/([1-9][0-9]{0,127})$~D',$path,$m)
            ||!TwelveBuildDocumentSelection::validType($m[1])||$request!==['method'=>'GET']
            ||array_keys($headers)!==['X-Auth-Token']||!is_string($headers['X-Auth-Token'])
            ||trim($headers['X-Auth-Token'])===''||preg_match('/[\x00-\x1f\x7f]/',$headers['X-Auth-Token']))
            throw new \RuntimeException('TWELVEBUILD_FILE_ROUTE_DENIED');

        $stream=tmpfile();
        if($stream===false)throw new \RuntimeException('TWELVEBUILD_FILE_TEMP_UNAVAILABLE');
        $curl=curl_init($url);$size=0;
        if($curl===false){fclose($stream);throw new \RuntimeException('TWELVEBUILD_FILE_TRANSPORT_UNAVAILABLE');}
        try{
            $ok=curl_setopt_array($curl,[
                CURLOPT_RETURNTRANSFER=>false,CURLOPT_CUSTOMREQUEST=>'GET',
                CURLOPT_HTTPHEADER=>['Accept: application/octet-stream, application/pdf, */*','X-Auth-Token: '.$headers['X-Auth-Token']],
                CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>90,CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_VERBOSE=>false,CURLOPT_PROXY=>'',
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_WRITEFUNCTION=>static function($curl,string $chunk)use($stream,&$size):int{
                    $length=strlen($chunk);
                    if($size+$length>TwelveBuildDocumentSelection::MAX_BYTES)return 0;
                    $written=fwrite($stream,$chunk);
                    if($written!==$length)return 0;
                    $size+=$length;return $length;
                },
            ]);
            if(!$ok||curl_exec($curl)!==true||curl_errno($curl)!==0||(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE)!==200)
                throw new \RuntimeException('TWELVEBUILD_FILE_FETCH_UNAVAILABLE');
            $mime=strtolower(trim(explode(';',(string)curl_getinfo($curl,CURLINFO_CONTENT_TYPE),2)[0]));
            if($size<1||in_array($mime,['text/html','application/xhtml+xml','application/json','text/json'],true)||str_ends_with($mime,'+json'))
                throw new \RuntimeException('TWELVEBUILD_FILE_RESPONSE_DENIED');
            rewind($stream);
            return ['stream'=>$stream,'size'=>$size];
        }catch(\Throwable $error){
            fclose($stream);throw $error;
        }finally{curl_close($curl);}
    }
}
