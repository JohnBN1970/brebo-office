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

    public static function webAvailable(): bool
    {
        return self::aiAvailable()&&getenv('OFFICE_TEST_AI_INNOVATION_WEB_ENABLED')==='enabled'
            &&getenv('OFFICE_TEST_AI_INNOVATION_WEB_PRIVACY_VERIFIED')==='enabled';
    }

    public static function webCriteria(): array
    {
        return ['overview'=>'Eerste brede scan']+array_map(static fn(array $row):string=>$row[0],self::CRITERIA);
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
            ||!is_string($nonce)||!is_string($csrf)||!in_array($mode,['local','ai','web'],true)
            ||!hash_equals(self::csrf($session,$id,(int)$revision,$nonce),$csrf)) {
            throw new InvalidArgumentException('Ongeldige onderzoeksaanvraag. Vernieuw het formulier.');
        }
        $question=null;$criterion=null;
        if(in_array($mode,['ai','web'],true)){
            if(!self::aiAvailable()||($input['public_scope_confirmed']??null)!=='yes') {
                throw new InvalidArgumentException('Externe AI is niet vrijgegeven of de algemene onderzoeksvraag is niet bevestigd.');
            }
            $question=self::text($input['question']??null,300,10);
            if($mode==='web'){
                $criterion=$input['criterion']??null;
                if(!self::webAvailable()||($input['web_scope_confirmed']??null)!=='yes'
                    ||!is_string($criterion)||!isset(self::webCriteria()[$criterion])){
                    throw new InvalidArgumentException('Openbaar bronnenonderzoek is niet vrijgegeven of de zoektoestemming ontbreekt.');
                }
            }
        }
        return ['idea_id'=>$id,'revision'=>(int)$revision,'mode'=>$mode,'question'=>$question,'criterion'=>$criterion];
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

    /** HTTPS source links are never fetched by Office and must be escaped by the view. */
    public static function isSourceUrl(mixed $value): bool
    {
        if(!is_string($value)||strlen($value)>320||!preg_match('~\Ahttps://[^\s\x00-\x1f\x7f\\\\]+\z~D',$value))return false;
        $url=parse_url($value);
        return is_array($url)&&($url['scheme']??null)==='https'&&!isset($url['user'],$url['pass'])
            &&!isset($url['user'])&&!isset($url['pass'])&&(!isset($url['port'])||$url['port']===443)
            &&is_string($url['host']??null)&&preg_match('/\A[a-z0-9.-]+\.[a-z]{2,}\z/iD',$url['host'])===1;
    }

    /** Retain links in the human-editable note. These are stored URLs, not a verified evidence ledger. */
    public static function savedSourceUrls(string $note): array
    {
        $urls=[];
        if(!str_starts_with($note,'WEBONDERZOEK — concept'))return $urls;
        $pos=strrpos($note,"\nBronnen (geraadpleegd ");
        if($pos===false)return $urls;
        foreach(explode("\n",substr($note,$pos)) as $line){
            if(preg_match('/\ABron ([1-3]): (.+)\z/D',$line,$m)&&self::isSourceUrl($m[2]))$urls[(int)$m[1]]=$m[2];
        }
        return $urls;
    }

    /**
     * Remove inline URL tokens from generated prose AFTER validation of original citation IDs.
     * Map byte ranges across segment boundaries; never create a new source from model prose.
     * The validated URLs/titles and their original numbered citation links remain separate.
     */
    public static function compactWebSegments(array $segments): array
    {
        $plain=implode('',array_column($segments,'text'));
        if(!preg_match_all('~https?://[^\s<>()\[\]{}"\x27]+~iu',$plain,$matches,PREG_OFFSET_CAPTURE))return $segments;
        $ranges=[];
        foreach($matches[0] as [$url,$offset])$ranges[]=[$offset,$offset+strlen($url)];
        $offset=0;
        foreach($segments as &$segment){
            $text=$segment['text'];$end=$offset+strlen($text);$cursor=$offset;$compact='';
            foreach($ranges as [$from,$to]){
                if($to<=$offset||$from>=$end)continue;
                $left=max($offset,$from);$right=min($end,$to);
                if($left>$cursor)$compact.=substr($plain,$cursor,$left-$cursor);
                if($from>=$offset)$compact.='[URL: zie bronverwijzingen]';
                $cursor=max($cursor,$right);
            }
            if($cursor<$end)$compact.=substr($plain,$cursor,$end-$cursor);
            $segment['text']=$compact;$offset=$end;
        }
        unset($segment);
        return $segments;
    }

    /** Validate the signed response before presenting provider-attributed, independently unverified findings. */
    public static function webNote(array $proposal,string $category,string $question,string $criterion,int $revision): array
    {
        $source=$proposal['source']??null;$result=$proposal['innovationWebResearch']??null;
        $labels=self::webCriteria();
        if(($proposal['humanReviewRequired']??null)!==true||($proposal['suggestedTools']??null)!==[]
            ||!isset($labels[$criterion])||!is_array($source)||count($source)!==3
            ||($source['category']??null)!==$category||($source['criterion']??null)!==$criterion
            ||($source['questionSha256']??null)!==hash('sha256',$question)
            ||!is_array($result)||count($result)!==3||!in_array($result['status']??null,['sources_found','no_sources'],true)
            ||!is_array($result['sources']??null)||!array_is_list($result['sources'])||count($result['sources'])>3
            ||!is_array($result['segments']??null)||!array_is_list($result['segments'])||count($result['segments'])<1||count($result['segments'])>13){
            throw new RuntimeException('Bronnenonderzoek niet bevestigd.');
        }
        $sources=$result['sources'];$segments=$result['segments'];
        $urls=[];
        foreach($sources as $row){
            if(!is_array($row)||count($row)!==2||!self::isSourceUrl($row['url']??null)
                ||isset($urls[$row['url']]))throw new RuntimeException('Ongeldige bronverwijzing.');
            self::text($row['title']??null,100);
            $urls[$row['url']]=true;
        }
        $body='';$plain='';$used=[];
        foreach($segments as $segment){
            $text=$segment['text']??null;$refs=$segment['citations']??null;
            if(!is_array($segment)||count($segment)!==2||!is_string($text)||$text===''
                ||!preg_match('//u',$text)||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$text)
                ||!is_array($refs)||!array_is_list($refs)||count($refs)>3)throw new RuntimeException('Ongeldige onderzoeksbevinding.');
            $plain.=$text;$body.=$text;
            foreach($refs as $id){
                if(!is_int($id)||$id<1||$id>count($sources))throw new RuntimeException('Onbekende bronverwijzing.');
                $used[$id]=true;$body.=' [bron '.$id.']';
            }
        }
        if(strlen($plain)>1800||trim($plain)===''||count($used)!==count($sources)
            ||($result['status']==='sources_found')!==($sources!==[]))throw new RuntimeException('Onvolledig bronnenonderzoek.');
        if($result['status']==='no_sources'){
            $plain='Geen bruikbare bronverwijzing ontvangen. De onderzoeksvraag blijft onbeantwoord; handmatige broncontrole is nodig.';
            $body=$plain;$segments=[['text'=>$plain,'citations'=>[]]];
        }
        if($result['status']==='sources_found'){
            $compact=self::compactWebSegments($segments);
            $compactBody='';
            foreach($compact as $segment){
                $compactBody.=$segment['text'];
                foreach($segment['citations'] as $id)$compactBody.=' [bron '.$id.']';
            }
            // Avoid an expansion on malformed very short URL tokens; original limits stay authoritative.
            if(strlen($compactBody)<=strlen($body)+128){$segments=$compact;$body=$compactBody;}
        }
        $date=gmdate('Y-m-d');
        $note="WEBONDERZOEK — concept; bronnen nog niet onafhankelijk gecontroleerd\nIdeerevisie ".$revision." · ".$date." (UTC)\n"
            ."Criterium: ".$labels[$criterion]."\nVrijgegeven vraag: ".$question."\n\n".$body;
        if($sources!==[]){
            $note.="\n\nBronnen (geraadpleegd ".$date." UTC):\n";
            foreach($sources as $i=>$row)$note.='Bron '.($i+1).': '.$row['url']."\n";
        }
        if(strlen($note)>4000)throw new RuntimeException('Bronnenonderzoek te lang voor de beoordelingsnotitie.');
        return ['note'=>trim($note),'research'=>['status'=>$result['status'],'segments'=>$segments,'sources'=>$sources,'criterion'=>$labels[$criterion],'date'=>$date]];
    }

    public function preview(string $actor,string $session,string $origin,array $input): array
    {
        $request=self::request($input,$actor,$session,$origin);
        $context=$this->ideas->feasibilityContext($actor,$request['idea_id'],$request['revision']);
        if(!in_array($context['status'],self::STATES,true)) throw new DomainException('Zet het idee eerst in screening of haalbaarheidsonderzoek.');
        $category=$context['category'];$revision=$request['revision'];
        $research=null;
        if(in_array($request['mode'],['ai','web'],true)){
            $question=$request['question'];
            // Only category and manually cleared question leave Office. No title, idea ID,
            // operator ID, dossier description, assessment, documents or project knowledge.
            $payload=['kind'=>'innovation_feasibility','category'=>$category,'question'=>$question,
                'questionSha256'=>hash('sha256',$question),'public_scope_confirmed'=>true];
            if($request['mode']==='web'){
                $payload['kind']='innovation_web_research';$payload['criterion']=$request['criterion'];
            }
            $provider=$this->provider??static fn(array $p):array=>$p['kind']==='innovation_web_research'
                ?OfficeAiProposalClient::researchInnovationWeb($p):OfficeAiProposalClient::proposeInnovationFeasibility($p);
            $proposal=$provider($payload);
            // Do not display a result under a stale idea or revoked administrator grant.
            $current=$this->ideas->feasibilityContext($actor,$request['idea_id'],$revision);
            if($current!==$context) throw new DomainException('Het idee is tijdens het onderzoek gewijzigd.');
            if($request['mode']==='web'){
                $validated=self::webNote($proposal,$category,$question,$request['criterion'],$revision);
                $note=$validated['note'];$research=$validated['research'];
            }else{
                $note=self::aiNote($proposal,$category,$question,$revision);
            }
        }else{
            $note=self::localNote($category,$revision);
        }
        return ['idea_id'=>$request['idea_id'],'revision'=>$revision,'note'=>$note,'mode'=>$request['mode'],'research'=>$research];
    }
}
