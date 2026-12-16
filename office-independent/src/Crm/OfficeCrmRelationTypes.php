<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;
use PDO;
final class OfficeCrmRelationTypes {
    public function __construct(private PDO $db) {}
    public function options(): array {
        return $this->db->query('SELECT code,label FROM office_crm_relation_types WHERE active=1 ORDER BY sort_order,code')->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    public function current(int $id): ?array {
        $q=$this->db->prepare('SELECT t.code,t.label,t.active FROM office_crm_relation_type_links l JOIN office_crm_relation_types t ON t.code=l.type_code WHERE l.relation_id=?');
        $q->execute([$id]); return $q->fetch(PDO::FETCH_ASSOC)?:null;
    }
    public function save(int $id,string $code): void {
        if (!$this->db->inTransaction()||$id<1) throw new \DomainException('Relation transaction required');
        $current=$this->current($id);
        if ($current!==null && $current['code']===$code) return;
        if ($code!==''&&!array_key_exists($code,$this->options())) throw new \DomainException('Ongeldig relatietype');
        $q=$this->db->prepare('DELETE FROM office_crm_relation_type_links WHERE relation_id=?'); $q->execute([$id]);
        if ($code!=='') {
            $q=$this->db->prepare('INSERT INTO office_crm_relation_type_links(relation_id,type_code) VALUES(?,?)'); $q->execute([$id,$code]);
        }
    }
    public function catalog(): array {
        return $this->db->query('SELECT code,label,active,sort_order FROM office_crm_relation_types ORDER BY sort_order,code')->fetchAll(PDO::FETCH_ASSOC);
    }
    /** Caller must authorize central settings management. Codes remain immutable. */
    public function configure(string $code,string $label,int $order,bool $active,bool $create): void {
        $label=trim($label);
        if (!$this->db->inTransaction() || !preg_match('/^[a-z][a-z0-9_]{0,31}$/D',$code) || $label==='' || strlen($label)>100 || $order<0 || $order>10000) throw new \DomainException('Ongeldige relatietype-instelling');
        if ($create) {
            $q=$this->db->prepare('INSERT INTO office_crm_relation_types(code,label,sort_order,active) VALUES(?,?,?,?)');
            $q->execute([$code,$label,$order,(int)$active]);
        } else {
            $q=$this->db->prepare('UPDATE office_crm_relation_types SET label=?,sort_order=?,active=? WHERE code=?');
            $q->execute([$label,$order,(int)$active,$code]);
        }
    }
}
