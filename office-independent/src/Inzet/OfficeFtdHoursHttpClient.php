<?php
declare(strict_types=1);
namespace Brebo\Office\Inzet;

use Brebo\Office\Intake\OfficeMount;
use RuntimeException;

require_once dirname(__DIR__).'/Intake/OfficeMount.php';

/** Test-only, private server-configured transport. No browser-supplied host,
 * credentials, arbitrary paths or redirects. Never logs response/secret.
 */
final class OfficeFtdHoursHttpClient
{
    private const MAX_BODY=16777216;

    /** Public pure URL contract for regression testing; no requests performed. */
    public static function url(string $origin,int $year,int $week): string
    {
        if (!preg_match('/^https:\/\/([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$origin)
            ||strlen($origin)>260||$year<2020||$year>2100||$week<1||$week>53
            ||(int)(new \DateTimeImmutable('2000-01-03',new \DateTimeZone('UTC')))->setISODate($year,$week)->format('o')!==$year) {
            throw new \InvalidArgumentException('Ongeldige FTD-bronconfiguratie.');
        }
        return $origin.'/integrations/companycontrol/v1/hours/'.$year.'/'.$week;
    }

    /** Caller owns authorization and scope. No database or financial mutations. */
    public static function fetch(int $year,int $week): string
    {
        if (!OfficeMount::isTest()||getenv('OFFICE_TEST_FTD_HOURS_FEED_ENABLED')!=='enabled')
            throw new RuntimeException('FTD-urenfeed niet vrijgegeven.');
        $origin=(string)getenv('OFFICE_TEST_FTD_HOURS_FEED_ORIGIN');
        $token=(string)getenv('OFFICE_TEST_FTD_HOURS_FEED_TOKEN');
        if(!preg_match('/^[a-f0-9]{64}$/D',$token)||!function_exists('curl_init'))
            throw new RuntimeException('FTD-urenfeed niet geconfigureerd.');
        $url=self::url($origin,$year,$week);
        $ch=curl_init($url);
        if($ch===false) throw new RuntimeException('FTD-verbinding niet beschikbaar.');
        $body='';$overflow=false;
        try {
            $ok=curl_setopt_array($ch,[
                CURLOPT_HTTPGET=>true,
                CURLOPT_HTTPHEADER=>['Accept: application/json','Authorization: Bearer '.$token],
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,CURLOPT_PROXY=>'',
                CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>30,
                CURLOPT_FAILONERROR=>false,CURLOPT_VERBOSE=>false,CURLOPT_HEADER=>false,
                CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$body,&$overflow):int {
                    if(strlen($body)+strlen($chunk)>self::MAX_BODY) {$overflow=true;return 0;}
                    $body.=$chunk;return strlen($chunk);
                },
            ]);
            if(!$ok||curl_exec($ch)!==true||$overflow
                ||(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==200)
                throw new RuntimeException('FTD-urenbron niet beschikbaar of onvolledig.');
            $type=curl_getinfo($ch,CURLINFO_CONTENT_TYPE);
            if(!is_string($type)||strtolower(trim(explode(';',$type,2)[0]))!=='application/json'||$body==='')
                throw new RuntimeException('Ongeldig FTD-bronantwoord.');
            return $body;
        } finally {curl_close($ch);}
    }
}
