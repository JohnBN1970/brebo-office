<?php
declare(strict_types=1);

namespace Brebo\Office\Approval;

use DomainException;
use InvalidArgumentException;

require_once __DIR__.'/OfficeInnovationFeasibility.php';

/** Local, explicitly entered, undiscounted scenario. Preview only; no AI or writes. */
final class OfficeInnovationBusinessCase
{
    /** Strict euro input, no grouping, scientific notation, negative or silent empty-as-zero. */
    private static function cents(mixed $raw): int
    {
        if(!is_string($raw)||!preg_match('/\A(0|[1-9][0-9]{0,7})(?:[,.]([0-9]{1,2}))?\z/D',$raw,$m)){
            throw new InvalidArgumentException('Vul alle bedragen in (EUR, maximaal twee decimalen; 0 alleen indien bewust nul).');
        }
        return (int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
    }

    private static function euros(int $cents): string
    {
        return ($cents<0?'-':'').'EUR '.number_format(abs($cents)/100,2,',','.');
    }

    public static function calculate(array $input): array
    {
        $investment=self::cents($input['investment']??null);
        $benefit=self::cents($input['annual_benefit']??null);
        $cost=self::cents($input['annual_cost']??null);
        $years=$input['horizon']??null;
        $assumptions=array_key_exists('assumptions',$input)?$input['assumptions']:'';
        if(is_string($assumptions))$assumptions=str_replace(["\r\n","\r"],"\n",$assumptions);
        if(!is_string($years)||!preg_match('/\A(?:[1-9]|1[0-9]|20)\z/D',$years)
            ||!is_string($assumptions)||strlen($assumptions)>1000
            ||!preg_match('//u',$assumptions)||preg_match('/[\x00-\x08\x0b-\x1f\x7f]/',$assumptions)){
            throw new InvalidArgumentException('Kies 1 tot 20 jaar. Een eventuele toelichting mag maximaal 1000 bytes bevatten en geen ongeldige tekens.');
        }
        // Bounds keep all monetary arithmetic in exact 64-bit cents.
        $annual=$benefit-$cost;
        $total=$annual*(int)$years-$investment;
        return ['investment'=>$investment,'annual_benefit'=>$benefit,'annual_cost'=>$cost,'annual_net'=>$annual,
            'horizon'=>(int)$years,'net_over_horizon'=>$total,'assumptions'=>trim($assumptions),
            'payback_years'=>$investment>0&&$annual>0?$investment/$annual:null];
    }

    public static function note(array $input,int $revision): string
    {
        $r=self::calculate($input);
        $payback=$r['investment']===0
            ?'Niet van toepassing: geen initiële investering ingevoerd.'
            :($r['annual_net']<=0?'Geen terugverdientijd bij een niet-positieve jaarlijkse kasstroom.'
                :number_format($r['payback_years'],2,',','.').' jaar ('.($r['payback_years']>$r['horizon']?'buiten':'binnen').' de gekozen horizon).');
        return OfficeInnovationIdea::BUSINESSCASE_HEADER."\nIdeerevisie ".$revision." · ".gmdate('Y-m-d')." (UTC)\n"
            ."Valuta: EUR excl. btw; vaste jaarlijkse bedragen vanaf jaar 1, zonder discontering, inflatie, financiering, belasting, restwaarde of onzekere subsidies.\n"
            ."Initiële investering: ".self::euros($r['investment'])."\n"
            ."Jaarlijkse bruto-opbrengst of besparing: ".self::euros($r['annual_benefit'])."\n"
            ."Jaarlijkse extra exploitatiekosten: ".self::euros($r['annual_cost'])."\n"
            ."Jaarlijkse netto kasstroom (opbrengst min exploitatiekosten): ".self::euros($r['annual_net'])."\n"
            ."Horizon: ".$r['horizon']." jaar\n"
            ."Cumulatief saldo (jaarnetto × horizon min investering): ".self::euros($r['net_over_horizon'])."\n"
            ."Eenvoudige terugverdientijd (investering gedeeld door jaarnetto): ".$payback."\n\n"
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
        $note=self::note($input,$request['revision']);
        if(strlen($note)>4000)throw new InvalidArgumentException('Businesscaseconcept is te lang.');
        if($this->ideas->feasibilityContext($actor,$request['idea_id'],$request['revision'])!==$context){
            throw new DomainException('Het idee is gewijzigd.');
        }
        return ['idea_id'=>$request['idea_id'],'revision'=>$request['revision'],'note'=>$note,'mode'=>'businesscase','research'=>null];
    }
}
