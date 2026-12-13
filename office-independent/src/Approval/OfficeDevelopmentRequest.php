<?php
declare(strict_types=1);

namespace Brebo\Office\Approval;

require_once __DIR__.'/OfficeDevelopmentContext.php';

/** Provider-independent submission client. Only the local, separately provisioned broker is reachable. */
final class OfficeDevelopmentRequest
{
    private const SOCKET='/run/brebo-office-test-development/requests.sock';
    public const MODULES=['Algemeen','CRM','Calculatie','Projecten','Inzet en OnSite','FinanceCenter','MJOP en DMJOP','Rapportage','Documenten en e-mail','Materialen en voorraad','Beheer'];

    public static function csrf(string $sessionId,string $requestId): string
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/D',$sessionId)||!preg_match('/\A[a-f0-9]{32}\z/D',$requestId)) {
            throw new \InvalidArgumentException('Ongeldige aanvraag.');
        }
        return hash_hmac('sha256','companycontrol-development-request-v1:'.$requestId,$sessionId);
    }

    public static function payload(array $input,string $actor,string $sessionId,string $release,string $origin,string $page=''): array
    {
        $id=$input['request_id']??null;$csrf=$input['csrf']??null;
        $module=$input['module']??null;$title=$input['title']??null;$description=$input['description']??null;
        $mode=$input['delivery']??null;
        $kind=$input['kind']??'improvement';
        if ($origin!=='https://office-test.brebobv.nl'||!is_string($id)||!is_string($csrf)
            ||!hash_equals(self::csrf($sessionId,$id),$csrf)
            ||!preg_match('/\A[1-9][0-9]{0,19}\z/D',$actor)||!preg_match('/\A[a-f0-9]{40}\z/D',$release)
            ||!is_string($module)||!in_array($module,self::MODULES,true)||!is_string($title)||!is_string($description)
            ||!in_array($mode,['local','private','public-consent'],true)
            ||!is_string($kind)||!isset(OfficeDevelopmentContext::KINDS[$kind])
            ||($page!==''&&(!isset(OfficeDevelopmentContext::PAGES[$page])||OfficeDevelopmentContext::PAGES[$page][0]!==$module))) {
            throw new \InvalidArgumentException('Ongeldige aanvraag. Vernieuw het formulier.');
        }
        $title=trim($title);$description=trim(str_replace(["\r\n","\r"],"\n",$description));
        if (strlen($title)<3||strlen($title)>160||strlen($description)<10||strlen($description)>6000
            ||preg_match('/[\x00-\x1f\x7f]/',$title)||preg_match('/[\x00-\x09\x0b-\x1f\x7f]/',$description)
            ||!preg_match('//u',$title)||!preg_match('//u',$description)
            ||($mode!=='local'&&(str_contains($title,'@')||str_contains($description,'@')))) {
            throw new \InvalidArgumentException('Controleer titel en omschrijving. Gebruik bij doorzetten geen e-mailadressen of vermeldingen.');
        }
        if ($mode==='public-consent'&&($input['public_ack']??null)!=='yes') {
            throw new \InvalidArgumentException('Bevestig afzonderlijk dat deze tekst openbaar mag worden.');
        }
        $payload=['action'=>'submit','id'=>$id,'actor'=>$actor,'release'=>$release,'module'=>$module,
            'title'=>$title,'description'=>$description,'delivery'=>$mode,'page_key'=>$page,'kind'=>$kind];
        if (array_key_exists('allow_duplicate',$input)) {
            if ($input['allow_duplicate']!=='yes') throw new \InvalidArgumentException('Ongeldige bevestiging van een vergelijkbare opdracht.');
            $payload['allow_duplicate']=true;
        }
        return $payload;
    }

    public static function call(array $request): array
    {
        $json=json_encode($request,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if (strlen($json)>40000) throw new \RuntimeException('Aanvraag te groot.');
        $socket=@stream_socket_client('unix://'.self::SOCKET,$errno,$error,2);
        if (!is_resource($socket)) throw new \RuntimeException('Ontwikkelkoppeling niet beschikbaar.');
        try {
            stream_set_timeout($socket,3);
            $wire=$json."\n";$offset=0;
            while ($offset<strlen($wire)) {
                $n=fwrite($socket,substr($wire,$offset));
                if ($n===false||$n===0) throw new \RuntimeException('Verbinding onderbroken.');
                $offset+=$n;
            }
            $line=fgets($socket,262145);
            if (!is_string($line)||strlen($line)>262144||!str_ends_with($line,"\n")) throw new \RuntimeException('Ontwikkelkoppeling niet beschikbaar.');
            $result=json_decode($line,true,16,JSON_THROW_ON_ERROR);
            if (!is_array($result)||($result['ok']??false)!==true) throw new \RuntimeException('Aanvraag niet bevestigd. Controleer het overzicht voordat u opnieuw probeert.');
            return $result;
        } finally {fclose($socket);}
    }
}
