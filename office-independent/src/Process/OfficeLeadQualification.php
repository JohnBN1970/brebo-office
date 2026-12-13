<?php
declare(strict_types=1);
namespace Brebo\Office\Process;

use InvalidArgumentException;
use PDO;
use DomainException;

/** Short internal qualification; detailed questions belong to Deal. */
final class OfficeLeadQualification
{
    // Match the existing Deal category codes. No second stored service master.
    public const SERVICES=[
        'montage'=>'Montage','kozijnen'=>'Kozijnen leveren en/of plaatsen','glas'=>'Glas leveren en/of plaatsen',
        'inspectie'=>'Inspectie / opname / onderzoek','advies'=>'Advies','onderhoud'=>'Onderhoud / renovatie',
        'mjop'=>'MJOP / DMJOP','projectmanagement'=>'Projectmanagement / directievoering / toezicht',
    ];
    private const ANSWERS=['unknown'=>'Nog onbekend','yes'=>'Ja','no'=>'Nee'];
    public static function questions(): array
    {
        return [
            'qual_company'=>['label'=>'Klantgegevens gecontroleerd in Relaties?','options'=>self::ANSWERS],
            'qual_scope'=>['label'=>'Globale klantvraag duidelijk?','options'=>self::ANSWERS],
            'qual_credit'=>['label'=>'Creditcheck noodzakelijk? (intern)','options'=>self::ANSWERS],
            'qual_credit_result'=>['label'=>'Stand creditcheck (intern)','options'=>[
                'unknown'=>'Nog niet beoordeeld','pending'=>'Aangevraagd','positive'=>'Positieve beoordeling vastgelegd',
                'review'=>'Nader beoordelen','negative'=>'Negatief',
            ]],
            'qual_budget'=>['label'=>'Indicatief budget bekend?','options'=>self::ANSWERS],
            'qual_planning'=>['label'=>'Gewenste planning bekend?','options'=>self::ANSWERS],
        ];
    }
    public static function details(): array
    {
        return [
            'qual_credit_ref'=>'Interne referentie creditbeoordeling (geen rapportinhoud)',
            'qual_followup_date'=>'Eerstvolgende opvolgdatum',
        ];
    }
    public static function accepts(string $key): bool
    {
        return $key==='qual_services'||isset(self::questions()[$key])||isset(self::details()[$key]);
    }
    public static function encodeServices(array $values): string
    {
        if (count($values)>count(self::SERVICES)+1) throw new InvalidArgumentException('Te veel diensten');
        foreach ($values as $v) if (!is_string($v)||($v!==''&&!isset(self::SERVICES[$v]))) throw new InvalidArgumentException('Onbekende dienst');
        return implode(',',array_intersect(array_keys(self::SERVICES),$values));
    }
    public static function services(array $data): array
    {
        $raw=$data['qual_services']??'';
        return is_string($raw)?array_values(array_intersect(array_keys(self::SERVICES),explode(',',$raw))):[];
    }
    public static function normalize(string $key,mixed $value): string
    {
        if ($key==='qual_services'&&is_array($value)) return self::encodeServices($value);
        if (!is_string($value)||!self::accepts($key)) throw new InvalidArgumentException('Ongeldig kwalificatieveld');
        $value=trim($value);
        if ($key==='qual_services') {
            if ($value!==''&&self::encodeServices(explode(',',$value))!==$value) throw new InvalidArgumentException('Ongeldige dienstselectie');
        } elseif (isset(self::questions()[$key])&&!isset(self::questions()[$key]['options'][$value])) {
            throw new InvalidArgumentException('Ongeldig kwalificatieantwoord');
        } elseif ($key==='qual_followup_date'&&$value!=='') {
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$m)||(int)$m[1]<1900||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])) throw new InvalidArgumentException('Ongeldige opvolgdatum');
        }
        if (strlen($value)>2000) throw new InvalidArgumentException('Kwalificatieveld te lang');
        return $value;
    }
    public static function answer(array $data,string $key): string
    {
        $value=$data[$key]??'unknown';
        return is_string($value)&&isset(self::questions()[$key]['options'][$value])?$value:'unknown';
    }
    public static function present(array $data,string $key): bool
    {
        return is_string($data[$key]??null)&&trim($data[$key])!=='';
    }
    /** Derived attention list, not a financial approval or new persisted task. */
    public static function actions(array $data): array
    {
        $actions=[];
        if (self::services($data)===[]) $actions['service']='Gevraagde dienstverlening vaststellen';
        if (self::answer($data,'qual_company')!=='yes') $actions['company']='Klantgegevens ophalen en controleren';
        if (self::answer($data,'qual_scope')!=='yes') $actions['scope']='Globale klantvraag bespreken';
        $credit=self::answer($data,'qual_credit');
        if ($credit==='unknown') $actions['credit_decide']='Noodzaak creditcheck bepalen';
        if ($credit==='yes') {
            $result=self::answer($data,'qual_credit_result');
            if (in_array($result,['negative','review'],true)) $actions['credit_review']='Creditrisico beoordelen vóór commerciële verplichtingen';
            elseif ($result!=='positive'||!self::present($data,'qual_credit_ref')) $actions['credit_check']='Creditcheck uitvoeren en beoordeeld bewijs vastleggen vóór commerciële verplichtingen';
        }
        if (self::answer($data,'qual_budget')!=='yes'||!self::present($data,'budget')) $actions['budget']='Indicatief budget bespreken (geen automatische blokkade)';
        if (self::answer($data,'qual_planning')!=='yes'||!self::present($data,'planning')) $actions['planning']='Gewenste planning bespreken';
        return $actions;
    }

    /** Caller holds the lead lock and creates the Deal in the same transaction. */
    public static function seedDealCategories(PDO $db,int $leadId,int $dealId,string $actor): void
    {
        if (getenv('OFFICE_TEST_FR201_SCHEMA_VERIFIED')!=='enabled') return;
        if (!$db->inTransaction()||$leadId<1||$dealId<1||$actor==='') throw new DomainException('Ongeldige dienstenoverdracht');
        $q=$db->prepare('SELECT data_json FROM office_crm_lead_fr201 WHERE lead_id=? FOR UPDATE');
        $q->execute([$leadId]);$raw=$q->fetchColumn();
        if ($raw===false) return;
        $data=json_decode((string)$raw,true,512,JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new DomainException('Lead-aanvulling ongeldig');
        $services=self::services($data);
        if ($services===[]) return; // historical leads unchanged
        if (getenv('OFFICE_CRM_DEAL_CATEGORIES_SCHEMA_VERIFIED')!=='enabled') throw new DomainException('Gekozen diensten kunnen nog niet naar Deal worden overgedragen.');
        $q=$db->prepare('INSERT INTO office_crm_deal_categories (opportunity_id,category_code,assigned_by) VALUES (?,?,?)');
        foreach ($services as $service) $q->execute([$dealId,$service,$actor]);
    }
}
