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
}
