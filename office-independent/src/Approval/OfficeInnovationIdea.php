<?php
declare(strict_types=1);

namespace Brebo\Office\Approval;

/** Validation and workflow vocabulary for the native CompanyControl innovation register. */
final class OfficeInnovationIdea
{
    public const CATEGORIES = [
        'product'=>'Productinnovatie', 'material'=>'Materiaalinnovatie', 'process'=>'Procesinnovatie',
        'software'=>'Softwareontwikkeling', 'sustainability'=>'Duurzaamheid',
        'commercial'=>'Commerciële innovatie', 'cost'=>'Kostenbesparing', 'safety'=>'Veiligheid', 'other'=>'Overig',
    ];
    public const STATES = [
        'new'=>'Nieuw', 'screening'=>'Eerste screening', 'feasibility'=>'Haalbaarheid onderzoeken',
        'sandbox'=>'Proef / prototype', 'decision'=>'Besluitvorming', 'approved'=>'Goedgekeurd voor vervolg',
        'deferred'=>'Uitgesteld', 'rejected'=>'Afgewezen',
    ];
    public const TRANSITIONS = [
        'new'=>['screening','deferred','rejected'],
        'screening'=>['feasibility','deferred','rejected'],
        'feasibility'=>['sandbox','decision','deferred','rejected'],
        'sandbox'=>['decision','deferred','rejected'],
        'decision'=>['approved','deferred','rejected','feasibility'],
        'deferred'=>['feasibility','rejected'],
        'approved'=>[], 'rejected'=>[],
    ];
    public const BUSINESSCASE_HEADER = 'BUSINESSCASE — scenario; handmatig ingevoerd en niet financieel geverifieerd';
    public const PRIORITIES = ['low'=>'Laag', 'normal'=>'Normaal', 'high'=>'Hoog'];

    public static function csrf(string $sessionId, string $eventId): string
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $sessionId) || !preg_match('/\A[a-f0-9]{32}\z/D', $eventId)) {
            throw new \InvalidArgumentException('Ongeldige aanvraag.');
        }
        return hash_hmac('sha256', 'companycontrol-innovation-idea-v1:'.$eventId, $sessionId);
    }

    private static function cleanText(mixed $value, int $min, int $max, bool $allowEmpty=false): string
    {
        if (!is_string($value)) throw new \InvalidArgumentException('Controleer de ingevulde tekst.');
        $value=trim(str_replace(["\r\n","\r"],"\n",$value));
        if ((!$allowEmpty && strlen($value)<$min) || strlen($value)>$max
            || preg_match('/[\x00-\x08\x0b-\x1f\x7f]/',$value) || !preg_match('//u',$value)) {
            throw new \InvalidArgumentException('Controleer de lengte en inhoud van de ingevulde tekst.');
        }
        return $value;
    }

    public static function submitPayload(array $input, string $actor, string $sessionId, string $origin): array
    {
        $id=$input['request_id']??null;
        $csrf=$input['csrf']??null;
        if ($origin!=='https://office-test.brebobv.nl' || !is_string($id) || !is_string($csrf)
            || !hash_equals(self::csrf($sessionId,$id),$csrf)
            || !preg_match('/\A[1-9][0-9]{0,19}\z/D',$actor)) {
            throw new \InvalidArgumentException('Ongeldige aanvraag. Vernieuw het formulier.');
        }
        $category=$input['category']??null;
        if (!is_string($category)||!isset(self::CATEGORIES[$category])) {
            throw new \InvalidArgumentException('Kies een geldige categorie.');
        }
        $payload=[
            'idea_uuid'=>$id,'created_by_operator_id'=>(int)$actor,'category'=>$category,
            'title'=>self::cleanText($input['title']??null,3,160),
            'problem'=>self::cleanText($input['problem']??null,10,4000),
            'proposal'=>self::cleanText($input['proposal']??null,10,4000),
            'expected_benefit'=>self::cleanText($input['benefit']??'',0,2000,true),
        ];
        if (array_key_exists('allow_duplicate',$input)) {
            if ($input['allow_duplicate']!=='yes') throw new \InvalidArgumentException('Ongeldige duplicaatbevestiging.');
            $payload['allow_duplicate']=true;
        } else {
            $payload['allow_duplicate']=false;
        }
        return $payload;
    }

    public static function transitionPayload(array $input, string $actor, string $sessionId, string $origin, bool $admin): array
    {
        $eventId=$input['event_id']??null;
        $csrf=$input['csrf']??null;
        if (!$admin || $origin!=='https://office-test.brebobv.nl' || !is_string($eventId) || !is_string($csrf)
            || !hash_equals(self::csrf($sessionId,$eventId),$csrf)
            || !preg_match('/\A[1-9][0-9]{0,19}\z/D',$actor)) {
            throw new \InvalidArgumentException('Geen bevoegdheid of ongeldige aanvraag.');
        }
        $ideaUuid=$input['idea_id']??null;
        $status=$input['status']??null;
        $priority=$input['priority']??null;
        $revision=$input['expected_revision']??null;
        if (!is_string($ideaUuid)||!preg_match('/\A[a-f0-9]{32}\z/D',$ideaUuid)
            ||!is_string($status)||!isset(self::STATES[$status])
            ||!is_string($priority)||!isset(self::PRIORITIES[$priority])
            ||!is_string($revision)||!preg_match('/\A[1-9][0-9]{0,8}\z/D',$revision)) {
            throw new \InvalidArgumentException('Ongeldige statuswijziging.');
        }
        $reason=self::cleanText($input['reason']??'',0,2000,true);
        if (in_array($status,['decision','approved','deferred','rejected'],true)&&strlen($reason)<5) {
            throw new \InvalidArgumentException('Leg de beoordeling of besluitreden vast.');
        }
        return [
            'idea_uuid'=>$ideaUuid,'event_uuid'=>$eventId,'actor_operator_id'=>(int)$actor,
            'status'=>$status,'assessment'=>self::cleanText($input['assessment']??'',0,4000,true),
            'reason'=>$reason,'priority'=>$priority,'expected_revision'=>(int)$revision,
        ];
    }
}
