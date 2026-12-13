<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

use PDO;
use DomainException;

/** Deal-owned supplementary intake facts. Controller enforces CRM ACL and CSRF. */
final class OfficeCrmDealIntake
{
    public const FIELDS = [
        'scope'=>'Werkzaamheden',
        'materials'=>'Materialen en specificaties',
        'quantities'=>'Hoeveelheden en afmetingen',
        'documents'=>'Tekeningen, foto’s en dossierverwijzingen',
        'planning'=>'Planning',
        'uncertainties'=>'Ontbrekende gegevens en onzekerheden',
    ];

    public function __construct(private PDO $db) {}

    public function load(int $dealId): array
    {
        $q=$this->db->prepare('SELECT revision,data_json FROM office_crm_deal_intake WHERE opportunity_id=?');
        $q->execute([$dealId]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        return $row ? ['revision'=>(int)$row['revision'],'data'=>json_decode($row['data_json'],true,512,JSON_THROW_ON_ERROR)] : ['revision'=>0,'data'=>[]];
    }

    /** Existing authorized caller may own an outer transaction for proposal review. */
    public function save(int $dealId,int $actor,int $revision,array $values,string $reason): int
    {
        if ($dealId<1 || $actor<1 || $revision<0 || trim($reason)==='' || mb_strlen($reason)>500) throw new DomainException('Ongeldige wijziging');
        $questionChanges=[];
        foreach ($values as $key=>$value) {
            if (!is_string($key)||!is_string($value)||mb_strlen($value)>10000) throw new DomainException('Ongeldig veld');
            if (str_starts_with($key,'q_')) $questionChanges[$key]=trim($value);
            elseif (!array_key_exists($key,self::FIELDS)) throw new DomainException('Ongeldig veld');
            $values[$key]=trim($value);
        }
        $ownsTransaction=!$this->db->inTransaction();
        if ($ownsTransaction) $this->db->beginTransaction();
        try {
            $deal=$this->db->prepare("SELECT id FROM office_crm_opportunities WHERE id=? AND status='open' FOR UPDATE");
            $deal->execute([$dealId]);
            if (!$deal->fetchColumn()) throw new DomainException('Deal niet bewerkbaar');
            $q=$this->db->prepare('SELECT revision,data_json FROM office_crm_deal_intake WHERE opportunity_id=? FOR UPDATE');
            $q->execute([$dealId]);$row=$q->fetch(PDO::FETCH_ASSOC);
            $current=$row?(int)$row['revision']:0;
            if ($current!==$revision) throw new DomainException('Gegevens gewijzigd; vernieuw de pagina');
            $previous=$row?json_decode($row['data_json'],true,512,JSON_THROW_ON_ERROR):[];
            if ($questionChanges!==[]) {
                if (getenv('OFFICE_CRM_DEAL_CATEGORIES_SCHEMA_VERIFIED')!=='enabled') throw new DomainException('Deal-categorieën niet vrijgegeven');
                require_once __DIR__.'/OfficeDealQuestionnaire.php';
                $categoryQuery=$this->db->prepare('SELECT category_code FROM office_crm_deal_categories WHERE opportunity_id=? ORDER BY category_code FOR UPDATE');
                $categoryQuery->execute([$dealId]);
                OfficeDealQuestionnaire::validate($categoryQuery->fetchAll(PDO::FETCH_COLUMN),$previous,$questionChanges);
            }
            $data=array_replace($previous,$values);
            $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            $next=$revision+1;
            if ($row) {
                $q=$this->db->prepare('UPDATE office_crm_deal_intake SET revision=?,data_json=?,updated_by=? WHERE opportunity_id=?');
                $q->execute([$next,$json,$actor,$dealId]);
            } else {
                $q=$this->db->prepare('INSERT INTO office_crm_deal_intake (opportunity_id,revision,data_json,updated_by) VALUES (?,?,?,?)');
                $q->execute([$dealId,$next,$json,$actor]);
            }
            $q=$this->db->prepare('INSERT INTO office_crm_deal_intake_events (opportunity_id,revision,actor_operator_id,reason,data_json) VALUES (?,?,?,?,?)');
            $q->execute([$dealId,$next,$actor,trim($reason),$json]);
            if ($ownsTransaction) $this->db->commit();
            return $next;
        } catch (\Throwable $e) {
            if ($ownsTransaction&&$this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
