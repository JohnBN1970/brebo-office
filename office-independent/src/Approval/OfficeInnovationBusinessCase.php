<?php
declare(strict_types=1);

namespace Brebo\Office\Approval;

use DomainException;
use InvalidArgumentException;
use Brebo\Office\Finance\OfficeInvestmentScenario;

require_once __DIR__.'/OfficeInnovationFeasibility.php';
require_once __DIR__.'/../Finance/OfficeInvestmentScenario.php';

/** Local, explicitly entered, undiscounted scenario. Preview only; no AI or writes. */
final class OfficeInnovationBusinessCase
{
    /** Existing innovation contract delegates to the shared investment calculator. */
    public static function calculate(array $input): array
    {
        return OfficeInvestmentScenario::calculate($input);
    }

    private static function scenarioLines(array $r): array
    {
        return [
            'Valuta: EUR excl. btw; vaste jaarlijkse bedragen vanaf jaar 1, zonder discontering, inflatie, financiering, belasting, restwaarde of onzekere subsidies.',
            'Initiële investering: '.OfficeInvestmentScenario::euros($r['investment']),
            'Jaarlijkse bruto-opbrengst of besparing: '.OfficeInvestmentScenario::euros($r['annual_benefit']),
            'Jaarlijkse extra exploitatiekosten: '.OfficeInvestmentScenario::euros($r['annual_cost']),
            'Jaarlijkse netto kasstroom (opbrengst min exploitatiekosten): '.OfficeInvestmentScenario::euros($r['annual_net']),
            'Horizon: '.$r['horizon'].' jaar',
            'Cumulatief saldo (jaarnetto × horizon min investering): '.OfficeInvestmentScenario::euros($r['net_over_horizon']),
            'Eenvoudige terugverdientijd (investering gedeeld door jaarnetto): '.OfficeInvestmentScenario::paybackDetail($r),
        ];
    }

    /** Read old and new human-saved notes without promoting editable text to financial evidence.
     * Only show cards if the fixed scenario lines exactly match a fresh calculation of the saved inputs.
     * Never infer missing figures or silently replace inconsistent totals.
     */
    public static function fromSavedNote(string $note): ?array
    {
        if(strlen($note)>4000||!str_starts_with($note,OfficeInnovationIdea::BUSINESSCASE_HEADER."\n"))return null;
        $lines=explode("\n",$note);
        $input=[];
        foreach([3=>['investment','Initiële investering: '],4=>['annual_benefit','Jaarlijkse bruto-opbrengst of besparing: '],
            5=>['annual_cost','Jaarlijkse extra exploitatiekosten: ']] as $i=>[$key,$prefix]){
            $line=$lines[$i]??'';
            if(!str_starts_with($line,$prefix.'EUR '))return null;
            $input[$key]=str_replace('.','',substr($line,strlen($prefix.'EUR ')));
        }
        if(!preg_match('/\AHorizon: ([1-9]|1[0-9]|20) jaar\z/D',$lines[7]??'',$m))return null;
        $input['horizon']=$m[1];
        try{
            $result=self::calculate($input);
        }catch(InvalidArgumentException $e){return null;}
        return array_slice($lines,2,8)===self::scenarioLines($result)?$result:null;
    }

    public static function note(array $input,int $revision): string
    {
        return self::noteFromResult(self::calculate($input),$revision);
    }

    private static function noteFromResult(array $r,int $revision): string
    {
        return OfficeInnovationIdea::BUSINESSCASE_HEADER."\nIdeerevisie ".$revision." · ".gmdate('Y-m-d')." (UTC)\n"
            .implode("\n",self::scenarioLines($r))."\n\n"
            ."Handmatig opgegeven grondslag en onzekerheden:\n".($r['assumptions']===''?'Nog niet onderbouwd: geen grondslag of bronnen opgegeven.':$r['assumptions'])."\n\n"
            ."Toets de volumes, prijzen, kosten, tijdpad en gevoeligheden onafhankelijk. Dit is een scenario, geen investeringsbegroting, gegarandeerd rendement of GO-besluit.";
    }

    public function __construct(private readonly OfficeInnovationIdeaRepository $ideas){}

    public function preview(string $actor,string $session,string $origin,array $input): array
    {
        // Reuse the revision-bound internal preparation token, never the external AI mode.
        $request=OfficeInnovationFeasibility::request(array_replace($input,['mode'=>'local']),$actor,$session,$origin);
        $context=$this->ideas->feasibilityContext($actor,$request['idea_id'],$request['revision']);
        if(!in_array($context['status'],OfficeInnovationFeasibility::STATES,true)){
            throw new DomainException('Zet het idee eerst in screening of haalbaarheidsonderzoek.');
        }
        $scenario=self::calculate($input);
        $note=self::noteFromResult($scenario,$request['revision']);
        if(strlen($note)>4000)throw new InvalidArgumentException('Businesscaseconcept is te lang.');
        if($this->ideas->feasibilityContext($actor,$request['idea_id'],$request['revision'])!==$context){
            throw new DomainException('Het idee is gewijzigd.');
        }
        return ['idea_id'=>$request['idea_id'],'revision'=>$request['revision'],'note'=>$note,'mode'=>'businesscase','research'=>null,'scenario'=>$scenario];
    }
}
