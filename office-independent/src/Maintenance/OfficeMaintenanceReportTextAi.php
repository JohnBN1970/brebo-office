<?php
declare(strict_types=1);
namespace Brebo\Office\Maintenance;
use Brebo\Office\Documents\OfficeAiProposalClient;
use Closure;
use DomainException;
use Throwable;
require_once __DIR__.'/OfficeMaintenanceReport.php';
require_once dirname(__DIR__).'/Documents/OfficeAiProposalClient.php';

final class OfficeMaintenanceReportTextAi
{
    public static function available():bool
    {
        return getenv('OFFICE_BASE_PATH')==='/office-test'&&getenv('OFFICE_TEST_AI_PROPOSALS_ENABLED')==='enabled'&&getenv('OFFICE_TEST_AI_MAINTENANCE_TEXT_ENABLED')==='enabled';
    }

    public static function suggest(int $actor,array $snapshot,string $chapter,string $draft,bool $confirmed,?Closure $provider=null):array
    {
        if(!self::available()||!$confirmed||!isset(OfficeMaintenanceReport::TEXT_CHAPTERS[$chapter]))throw new DomainException('AI-tekstvoorstel niet beschikbaar of toestemming ontbreekt.');
        $text=$draft!==''?$draft:($snapshot['narrative'][$chapter]??'');
        if(!is_string($text)||trim($text)===''||preg_match('//u',$text)!==1||mb_strlen($text,'UTF-8')>3000||strlen($text)>12000)throw new DomainException('De geselecteerde hoofdstuktekst is te groot of ontbreekt.');
        $source=['buildingId'=>(string)$snapshot['building']['id'],'revision'=>(int)$snapshot['revision'],'chapter'=>$chapter,'contextSha256'=>OfficeMaintenanceReport::textContext($snapshot),'textSha256'=>hash('sha256',$text)];
        $payload=['kind'=>'maintenance_text','actorId'=>(string)$actor,'text'=>$text]+$source;
        try{$result=$provider!==null?$provider($payload):OfficeAiProposalClient::proposeMaintenanceText($payload);}
        catch(Throwable $e){throw new DomainException('AI-tekstvoorstel niet beschikbaar. Er is niets opgeslagen.',0,$e);}
        if(!is_array($result)||($result['humanReviewRequired']??null)!==true||($result['suggestedTools']??null)!==[]||!is_array($result['source']??null)||count($result['source'])!==count($source))throw new DomainException('Ongeldig AI-tekstvoorstel.');
        foreach($source as $key=>$value)if(($result['source'][$key]??null)!==$value)throw new DomainException('AI-tekstvoorstel hoort niet bij deze bron.');
        $answer=$result['text']??null;
        if(!is_string($answer)||trim($answer)===''||preg_match('//u',$answer)!==1||mb_strlen($answer,'UTF-8')>3000||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$answer))throw new DomainException('Ongeldig AI-tekstvoorstel.');
        return ['chapter'=>$chapter,'text'=>$answer,'source'=>$source];
    }
}
