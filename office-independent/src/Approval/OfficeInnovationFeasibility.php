<?php
declare(strict_types=1);

namespace Brebo\Office\Approval;

use Brebo\Office\Documents\OfficeAiProposalClient;
use Closure;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

require_once __DIR__.'/OfficeInnovationIdeaRepository.php';
require_once __DIR__.'/../Documents/OfficeAiProposalClient.php';

/** Read-only research preparation. No technical clearance, business decision or automatic write. */
final class OfficeInnovationFeasibility
{
    public const CRITERIA=[
        'technical'=>['Techniek','Welke kritieke werking, prestaties en levensduur moeten worden bewezen?'],
        'alternatives_market'=>['Alternatieven en markt','Welke bestaande oplossing, behoefte en concurrentie zijn aantoonbaar?'],
        'businesscase'=>['Kosten en businesscase','Welke kosten, opbrengsten, volumes en gevoeligheden moeten worden onderbouwd?'],
        'regulation'=>['Regelgeving en certificering','Welke toepasselijke eisen, veiligheidsrisico’s en onafhankelijke toetsen gelden?'],
        'ip'=>['Intellectueel eigendom','Welke eerdere oplossingen en rechten vragen vertrouwelijk onderzoek?'],
        'subsidy'=>['Subsidies','Welke actuele regeling, peildatum, voorwaarden en subsidiabele kosten zijn relevant?'],
        'environment'=>['Milieu en circulariteit','Welke vergelijkingsbasis, materiaalstromen en levenscyclusgegevens ontbreken?'],
        'partners'=>['Partners en capaciteit','Welke kennis, leveranciers, middelen en verantwoordelijkheden ontbreken?'],
        'risk'=>['Risico en tegenbewijs','Wat kan de aanname ontkrachten en welke onzekerheid is doorslaggevend?'],
        'pilot'=>['Kleinste toetsbare proef','Welke proef, meetmethode, stopgrens en succescriteria maken een besluit toetsbaar?'],
    ];
    public const STATES=['screening','feasibility'];

    public function __construct(private readonly OfficeInnovationIdeaRepository $ideas,
        private readonly ?Closure $provider=null) {}

    public static function aiAvailable(): bool
    {
        if (getenv('OFFICE_BASE_PATH')!=='/office-test') return false;
        foreach(['OFFICE_TEST_INNOVATION_IDEAS_ENABLED','OFFICE_TEST_AI_PROPOSALS_ENABLED',
            'OFFICE_TEST_AI_INNOVATION_ENABLED','OFFICE_TEST_AI_INNOVATION_PRIVACY_VERIFIED'] as $flag) {
            if(getenv($flag)!=='enabled') return false;
        }
        $secret=getenv('OFFICE_INTEGRATION_SHARED_SECRET');
        return is_string($secret)&&strlen($secret)>=24;
    }

    public static function csrf(string $session,string $idea,int $revision,string $nonce): string
    {
        if(!preg_match('/\A[a-f0-9]{64}\z/D',$session)||!preg_match('/\A[a-f0-9]{32}\z/D',$idea)
            ||!preg_match('/\A[a-f0-9]{32}\z/D',$nonce)||$revision<1||$revision>999999999) {
            throw new InvalidArgumentException('Ongeldige onderzoeksaanvraag.');
        }
        return hash_hmac('sha256','companycontrol-innovation-feasibility-v1:'.$idea.':'.$revision.':'.$nonce,$session);
    }

    private static function text(mixed $value,int $max,int $min=1): string
    {
        if(!is_string($value)||trim($value)!==$value||strlen($value)<$min||strlen($value)>$max
            ||!preg_match('//u',$value)||preg_match('/[\x00-\x1f\x7f]/',$value)) {
            throw new InvalidArgumentException('Controleer de lengte en inhoud van de onderzoekstekst.');
        }
        return $value;
    }

    /** Only independently entered, expressly cleared public/general question is eligible for external processing. */
    public static function request(array $input,string $actor,string $session,string $origin): array
    {
        $id=$input['idea_id']??null;$revision=$input['expected_revision']??null;
        $nonce=$input['research_id']??null;$csrf=$input['research_csrf']??null;$mode=$input['mode']??null;
        if($origin!=='https://office-test.brebobv.nl'||!preg_match('/\A[1-9][0-9]{0,18}\z/D',$actor)
            ||!is_string($id)||!is_string($revision)||!preg_match('/\A[1-9][0-9]{0,8}\z/D',$revision)
            ||!is_string($nonce)||!is_string($csrf)||!in_array($mode,['local','ai'],true)
            ||!hash_equals(self::csrf($session,$id,(int)$revision,$nonce),$csrf)) {
            throw new InvalidArgumentException('Ongeldige onderzoeksaanvraag. Vernieuw het formulier.');
        }
        $question=null;
        if($mode==='ai'){
            if(!self::aiAvailable()||($input['public_scope_confirmed']??null)!=='yes') {
                throw new InvalidArgumentException('Externe AI is niet vrijgegeven of de algemene onderzoeksvraag is niet bevestigd.');
            }
            $question=self::text($input['question']??null,300,10);
        }
        return ['idea_id'=>$id,'revision'=>(int)$revision,'mode'=>$mode,'question'=>$question];
    }

    public static function localNote(string $category,int $revision): string
    {
        if(!isset(OfficeInnovationIdea::CATEGORIES[$category])||$revision<1) throw new InvalidArgumentException('Ongeldige onderzoekscontext.');
        $focus=$category==='software'
            ?'Begin met bestaande functies, bronrechten en een afgebakende Sandbox-proef; geen automatische ontwikkeling.'
            :'Begin met een afgebakende praktijk- of laboratoriumproef en onafhankelijke bewijsvoering; geen investering.';
        $note="INTERNE ONDERZOEKSOPZET — geen vastgesteld onderzoek\nIdeerevisie ".$revision." · ".gmdate('Y-m-d')." (UTC)\n".$focus."\n";
        foreach(self::CRITERIA as [$label,$question]){
            $note.="\n".$label."\nToetsvraag: ".$question."\nFeit/aanname/onbekend: onbekend; bron en peildatum nog invullen.\nTegenbewijs, vervolgactie en meetcriterium: nog invullen.\n";
        }
        if(strlen($note)>4000) throw new RuntimeException('Onderzoeksopzet te lang.');
        return trim($note);
    }

    /** Verify response source and complete criterion set; never treat model text as verified facts. */
    public static function aiNote(array $proposal,string $category,string $question,int $revision): string
    {
        $source=$proposal['source']??null;$result=$proposal['innovationFeasibility']??null;
        if(($proposal['humanReviewRequired']??null)!==true||($proposal['suggestedTools']??null)!==[]
            ||!is_array($source)||count($source)!==2||($source['category']??null)!==$category
            ||($source['questionSha256']??null)!==hash('sha256',$question)
            ||!is_array($result)||count($result)!==2||($result['human_review_required']??null)!==true
            ||!is_array($result['criteria']??null)||count($result['criteria'])!==count(self::CRITERIA)) {
            throw new RuntimeException('AI-onderzoeksvoorstel niet bevestigd.');
        }
        $note="AI-CONCEPT — uitsluitend hypothesen; geen bronnen geverifieerd, geen vrijgave\nIdeerevisie ".$revision." · ".gmdate('Y-m-d')." (UTC)\nVrijgegeven vraag: ".$question."\n";
        foreach(self::CRITERIA as $key=>[$label,$unused]){
            $row=$result['criteria'][$key]??null;
            if(!is_array($row)||count($row)!==3) throw new RuntimeException('Onvolledige haalbaarheidstoets.');
            $note.="\n".$label." — bewijs onbekend\nAanname: ".self::text($row['hypothesis']??null,85)
                ."\nTegenargument: ".self::text($row['counterpoint']??null,80)
                ."\nTe toetsen: ".self::text($row['verification']??null,95)."\n";
        }
        if(strlen($note)>4000) throw new RuntimeException('AI-onderzoeksvoorstel te lang.');
        return trim($note);
    }

    public function preview(string $actor,string $session,string $origin,array $input): array
    {
        $request=self::request($input,$actor,$session,$origin);
        $context=$this->ideas->feasibilityContext($actor,$request['idea_id'],$request['revision']);
        if(!in_array($context['status'],self::STATES,true)) throw new DomainException('Zet het idee eerst in screening of haalbaarheidsonderzoek.');
        $category=$context['category'];$revision=$request['revision'];
        if($request['mode']==='ai'){
            $question=$request['question'];
            // Only category and manually cleared question leave Office. No title, idea ID,
            // operator ID, dossier description, assessment, documents or project knowledge.
            $payload=['kind'=>'innovation_feasibility','category'=>$category,'question'=>$question,
                'questionSha256'=>hash('sha256',$question),'public_scope_confirmed'=>true];
            $provider=$this->provider??static fn(array $p):array=>OfficeAiProposalClient::proposeInnovationFeasibility($p);
            $proposal=$provider($payload);
            // Do not display a result under a stale idea or revoked administrator grant.
            $current=$this->ideas->feasibilityContext($actor,$request['idea_id'],$revision);
            if($current!==$context) throw new DomainException('Het idee is tijdens het onderzoek gewijzigd.');
            $note=self::aiNote($proposal,$category,$question,$revision);
        }else{
            $note=self::localNote($category,$revision);
        }
        return ['idea_id'=>$request['idea_id'],'revision'=>$revision,'note'=>$note,'mode'=>$request['mode']];
    }
}
