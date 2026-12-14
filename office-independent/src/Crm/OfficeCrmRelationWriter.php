<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

use PDO;
use DomainException;

/** Shared CRM relation writer. Callers authorize and own the transaction. */
final class OfficeCrmRelationWriter
{
    public function __construct(private readonly PDO $db){}
    public function create(array $values,array $roles):int
    {
        if(!$this->db->inTransaction())throw new DomainException('CRM-transactie vereist.');
        $kind=$values['relation_kind']??null;$name=$values['display_name']??null;
        if(!in_array($kind,['company','person'],true)||!is_string($name)||trim($name)===''||mb_strlen($name)>255)
            throw new DomainException('Ongeldige CRM-relatie.');
        foreach($roles as $role)if(!in_array($role,['supplier'],true))throw new DomainException('Ongeldige relatierol.');
        $cols=['relation_kind','display_name','legal_name','chamber_of_commerce','vat_number','email','phone','street','postal_code','city','country_code'];
        $stmt=$this->db->prepare('INSERT INTO office_crm_relations ('.implode(',',$cols).') VALUES ('.implode(',',array_fill(0,count($cols),'?')).')');
        $stmt->execute(array_map(static fn($key)=>($values[$key]??'')!==''?$values[$key]:null,$cols));
        $id=(int)$this->db->lastInsertId();
        foreach(array_unique($roles) as $role)$this->addSupplierRole($id);
        return $id;
    }
    public function addSupplierRole(int $relation):void
    {
        if(!$this->db->inTransaction()||$relation<1)throw new DomainException('CRM-transactie vereist.');
        $q=$this->db->prepare("SELECT 1 FROM office_crm_relation_roles WHERE relation_id=? AND role_code='supplier'");
        $q->execute([$relation]);
        if(!$q->fetchColumn()){
            $q=$this->db->prepare("INSERT INTO office_crm_relation_roles(relation_id,role_code) VALUES(?,'supplier')");
            $q->execute([$relation]);
        }
    }
}
