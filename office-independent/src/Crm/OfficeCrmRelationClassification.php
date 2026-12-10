<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;
use PDO;
/** Read-only projection; historical commercial records remain evidence after closure. */
final class OfficeCrmRelationClassification {
    public static function forRelation(PDO $db,int $id): array {
        if ($id<1) throw new \InvalidArgumentException('Invalid relation');
        $q=$db->prepare('SELECT role_code FROM office_crm_relation_roles WHERE relation_id=?');
        $q->execute([$id]); $roles=$q->fetchAll(PDO::FETCH_COLUMN);
        $customer=in_array('customer',$roles,true);
        $supplier=in_array('supplier',$roles,true);
        $q=$db->prepare('SELECT CASE WHEN EXISTS(SELECT 1 FROM office_crm_leads WHERE relation_id=?) OR EXISTS(SELECT 1 FROM office_crm_opportunities WHERE relation_id=?) THEN 1 ELSE 0 END');
        $q->execute([$id,$id]); $interested=(int)$q->fetchColumn()===1;
        return ['classification'=>$customer?'Klant':($interested?'Geïnteresseerde':($supplier?'Leverancier':null)), 'also_supplier'=>$supplier&&($customer||$interested)];
    }
}
