<?php
declare(strict_types=1);
namespace Brebo\Office\Process;

use InvalidArgumentException;

/**
 * Question-driven lead qualification in the existing FR-201 supplement.
 * Answers are operator declarations, not proof of registry, credit, document
 * or CL-204 verification. No external requests or new task/data stores.
 */
final class OfficeLeadQualification
{
    private const ANSWERS = ['unknown'=>'Nog onbekend','yes'=>'Ja','no'=>'Nee'];
    private const CREDIT = ['unknown'=>'Niet beoordeeld','pending'=>'Aangevraagd','positive'=>'Positief volgens vastgelegde beoordeling','review'=>'Nader beoordelen','negative'=>'Negatief'];
    private const SURVEY = ['unknown'=>'Nog niet ingepland','planned'=>'Ingepland','reported'=>'Opname gerapporteerd'];

    /** @return array<string,array{label:string,options:array<string,string>}> */
    public static function questions(): array
    {
        $questions = [
            'qual_company'=>'Bedrijfs- of klantgegevens gecontroleerd in Relaties?',
            'qual_scope'=>'Is de klantvraag en voorlopige scope duidelijk?',
            'qual_credit'=>'Is een creditcheck noodzakelijk?',
            'qual_drawings'=>'Zijn er tekeningen aanwezig?',
            'qual_photos'=>'Zijn er foto’s aanwezig?',
            'qual_measurements'=>'Is betrouwbare maatvoering beschikbaar?',
            'qual_survey'=>'Is een opname noodzakelijk?',
            'qual_budget'=>'Is het budget bekend?',
            'qual_planning'=>'Is de gewenste planning bekend?',
            'qual_decider'=>'Is de beslisser bekend?',
        ];
        $fields=[];
        foreach ($questions as $key=>$label) $fields[$key]=['label'=>$label,'options'=>self::ANSWERS];
        $fields['qual_credit_result']=['label'=>'Resultaat creditcheck','options'=>self::CREDIT];
        $fields['qual_survey_status']=['label'=>'Stand van opname','options'=>self::SURVEY];
        return $fields;
    }

    /** @return array<string,string> */
    public static function details(): array
    {
        return [
            'qual_credit_ref'=>'Creditcheck: referentie van beoordeeld bewijs (geen gevoelige rapportinhoud)',
            'qual_drawing_ref'=>'Tekeningen: bestaande dossier- of bronverwijzing',
            'qual_photo_ref'=>'Foto’s: bestaande dossier- of bronverwijzing',
            'qual_survey_ref'=>'Opname: bestaande CL-204- of dossierverwijzing',
            'qual_decider_ref'=>'Beslisser: CRM-contactverwijzing of naam',
            'qual_followup_date'=>'Uiterste datum eerstvolgende opvolging',
        ];
    }

    public static function accepts(string $key): bool
    {
        return isset(self::questions()[$key]) || isset(self::details()[$key]);
    }

    /** Validate untrusted POST before the existing revision/audit write. */
    public static function validateValue(string $key,string $value): void
    {
        $question=self::questions()[$key]??null;
        if ($question!==null && !array_key_exists($keyValue=trim($value),$question['options'])) {
            throw new InvalidArgumentException('Ongeldig kwalificatieantwoord');
        }
        if ($key==='qual_followup_date' && $value!=='') {
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$m)
                || (int)$m[1]<1900 || !checkdate((int)$m[2],(int)$m[3],(int)$m[1])) {
                throw new InvalidArgumentException('Ongeldige opvolgdatum');
            }
        }
        if (isset(self::details()[$key]) && strlen($value)>2000) {
            throw new InvalidArgumentException('Kwalificatieverwijzing te lang');
        }
    }

    public static function answer(array $data,string $key): string
    {
        $value=$data[$key]??'unknown';
        return is_string($value) && isset(self::questions()[$key]['options'][$value]) ? $value : 'unknown';
    }

    private static function present(array $data,string $key): bool
    {
        return is_string($data[$key]??null) && trim($data[$key])!=='';
    }

    public static function surveyRequired(array $data): bool
    {
        return self::answer($data,'qual_survey')==='yes'
            || self::answer($data,'qual_drawings')==='no'
            || self::answer($data,'qual_measurements')==='no';
    }

    /** @return list<array{code:string,label:string,priority:string}> */
    public static function actions(array $data): array
    {
        $actions=[];
        $add=static function(string $code,string $label,string $priority='opvolgen') use (&$actions): void {
            $actions[]=['code'=>$code,'label'=>$label,'priority'=>$priority];
        };
        $a=static fn(string $key): string=>self::answer($data,$key);
        $p=static fn(string $key): bool=>self::present($data,$key);
        if ($a('qual_company')!=='yes') $add('company','Bedrijfs- of klantgegevens ophalen, koppelen en controleren','kwalificatie');
        if ($a('qual_scope')!=='yes' || !$p('scope')) $add('scope','Klantvraag en voorlopige scope vastleggen','kwalificatie');
        if ($a('qual_credit')==='unknown') $add('credit_decide','Noodzaak creditcheck bepalen','kwalificatie');
        if ($a('qual_credit')==='yes') {
            $result=$a('qual_credit_result');
            if ($result==='negative' || $result==='review') $add('credit_review','Creditrisico beoordelen; geen commerciële vrijgave claimen','controle');
            elseif ($result!=='positive' || !$p('qual_credit_ref')) $add('credit_check','Creditcheck uitvoeren en beoordeeld bewijs registreren','controle');
        }
        if ($a('qual_drawings')==='unknown') $add('drawings_ask','Beschikbaarheid tekeningen vaststellen');
        elseif ($a('qual_drawings')==='yes' && !$p('qual_drawing_ref')) $add('drawings_add','Tekeningen toevoegen via bestaande dossierroute en verwijzing registreren');
        if ($a('qual_photos')==='unknown') $add('photos_ask','Beschikbaarheid foto’s vaststellen');
        elseif ($a('qual_photos')==='yes' && !$p('qual_photo_ref')) $add('photos_add','Foto’s toevoegen via bestaande dossierroute en verwijzing registreren');
        elseif ($a('qual_photos')==='no') $add('photos_collect','Foto’s opvragen of tijdens opname maken');
        if ($a('qual_measurements')==='unknown') $add('measurements','Beschikbaarheid betrouwbare maatvoering vaststellen');
        elseif ($a('qual_measurements')==='yes' && !$p('quantities')) $add('quantities','Beschikbare hoeveelheden en afmetingen vastleggen');
        if (self::surveyRequired($data)) {
            if ($a('qual_survey_status')==='reported' && $p('qual_survey_ref')) $add('survey_verify','Verplichte opname: CL-204-bewijs en scope controleren','controle');
            elseif ($a('qual_survey_status')==='planned') $add('survey_execute','Verplichte opname uitvoeren, inclusief maatvoering en foto’s','verplicht');
            else $add('survey_plan','Verplichte opname inplannen','verplicht');
        } elseif ($a('qual_survey')==='unknown') $add('survey_decide','Noodzaak opname beoordelen');
        if ($a('qual_budget')!=='yes' || !$p('budget')) $add('budget','Budget bespreken en bewaken');
        if ($a('qual_planning')!=='yes' || !$p('planning')) $add('planning','Gewenste planning en termijnen opvragen');
        if ($a('qual_decider')!=='yes' || !$p('qual_decider_ref')) $add('decider','Beslisser en bevoegdheid achterhalen');
        return $actions;
    }
}
