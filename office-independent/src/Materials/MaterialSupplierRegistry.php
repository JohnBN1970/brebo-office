<?php
declare(strict_types=1);
namespace Brebo\Office\Materials;
use PDO;
use DomainException;
use Throwable;
use Brebo\Office\Approval\OfficeTestSiteAdministratorAccess;

require_once __DIR__.'/OfficeMaterialAccess.php';

/** Catalog supplier identity is bound once to the existing CRM supplier; no second relationship master. */
final class MaterialSupplierRegistry
{
    private const PROVIDER='material_catalog';
    public function __construct(private readonly PDO $db,private readonly string $actor){}
    private function query(string $sql,array $args=[]):\PDOStatement{
        $q=$this->db->prepare($sql);$q->execute($args);return $q;
    }
    public static function nativeTarget(PDO $db):bool{
        $name=$db->query('SELECT DATABASE()')->fetchColumn();
        if($name==='brebo_office_test')return true;
        return $name==='office_material_import_test'&&PHP_SAPI==='cli-server'
            &&getenv('OFFICE_PUBLIC_HOST')==='office-materials.test'
            &&in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true);
    }
    public function sourceReady():bool{
        try{
            if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_TEST_MATERIAL_SOURCE_RECONCILED')!=='enabled'
                ||getenv('OFFICE_TEST_MATERIAL_SUPPLIER_MANAGEMENT_ENABLED')!=='enabled'
                ||!self::nativeTarget($this->db)
                ||(getenv('OFFICE_MATERIALS_CANONICAL_TABLE_PREFIX')?:'')!==''
                ||getenv('OFFICE_MATERIALS_CANONICAL_SCHEMA_VERIFIED')!=='enabled'
                ||!is_string(getenv('OFFICE_INTAKE_PDO_DSN'))
                ||getenv('OFFICE_INTAKE_PDO_DSN')!==getenv('OFFICE_MATERIALS_CANONICAL_PDO_DSN'))return false;
            $schema=dirname(__DIR__,2).'/schema/office-material-supplier-events.sql';
            $expected=is_file($schema)?hash_file('sha256',$schema):false;
            $actual=$this->query('SELECT checksum FROM office_development_migrations WHERE migration_id=?',['material-supplier-events-20261213-v1'])->fetchColumn();
            $catalogue=$this->query('SELECT checksum FROM office_development_migrations WHERE migration_id=?',['canonical-material-catalog-20261212-v1'])->fetchColumn();
            if(!is_string($expected)||!is_string($actual)||!hash_equals($expected,$actual)
                ||!hash_equals('ce1dc45b2656f669103ab79cd21dd7d48a6b5112b00f7c6cb035ae4f8b65214b',(string)$catalogue))return false;
            $this->query('SELECT supplier_id,relation_id,actor_operator_id,action,supplier_code,supplier_name,relation_name,reason,created_at FROM office_material_supplier_events LIMIT 0');
            $this->query('SELECT provider_code,external_id,relation_id FROM office_crm_external_identities LIMIT 0');
            $this->query('SELECT id,display_name,status FROM office_crm_relations LIMIT 0');
            $this->query('SELECT relation_id,role_code FROM office_crm_relation_roles LIMIT 0');
            return true;
        }catch(Throwable $e){return false;}
    }
    public function canManage():bool{
        if(!$this->sourceReady())return false;
        require_once dirname(__DIR__).'/Approval/OfficeTestSiteAdministratorAccess.php';
        return (new OfficeMaterialAccess($this->db))->allows($this->actor,'read')
            &&(new OfficeMaterialAccess($this->db))->allows($this->actor,'import')
            &&(new OfficeTestSiteAdministratorAccess($this->db))->isAuthorized($this->actor,true);
    }
    private function requireManage():void{
        if(!$this->canManage())throw new DomainException('Leveranciersbeheer is niet vrijgegeven of niet toegestaan.');
    }
    private static function clean(string $s,int $max,bool $required=true):string{
        $s=trim($s);
        if(($required&&$s==='')||!mb_check_encoding($s,'UTF-8')||mb_strlen($s)>$max||preg_match('/[\x00-\x1f\x7f]/',$s))throw new DomainException('Ongeldige leveranciersinvoer.');
        return $s;
    }
    public function candidates(string $search):array{
        $this->requireManage();
        $search=mb_substr(trim($search),0,120);
        return $this->query("SELECT r.id,r.display_name FROM office_crm_relations r
            JOIN office_crm_relation_roles roles ON roles.relation_id=r.id AND roles.role_code='supplier'
            WHERE r.status='active' AND NOT EXISTS(SELECT 1 FROM office_crm_external_identities e WHERE e.provider_code=? AND e.relation_id=r.id)
            AND (?='' OR LOCATE(?,r.display_name)>0 OR CAST(r.id AS CHAR)=?) ORDER BY r.display_name,r.id LIMIT 50",
            [self::PROVIDER,$search,$search,$search])->fetchAll(PDO::FETCH_ASSOC);
    }
    /** One read projection for the list and import choices; publication rechecks the selected identity. */
    public function bindings():array{
        if(!$this->sourceReady())return [];
        $rows=$this->query("SELECT a.supplier_id,r.id,r.display_name,r.status,
            EXISTS(SELECT 1 FROM office_crm_relation_roles roles WHERE roles.relation_id=r.id AND roles.role_code='supplier') AS supplier_role
            FROM office_material_supplier_events a JOIN office_crm_external_identities e
            ON e.provider_code=? AND e.external_id=CAST(a.supplier_id AS CHAR) AND e.relation_id=a.relation_id
            JOIN office_crm_relations r ON r.id=e.relation_id",[self::PROVIDER])->fetchAll(PDO::FETCH_ASSOC);
        return array_column($rows,null,'supplier_id');
    }
    public function relationForSupplier(int $supplier):?array{
        if(!$this->sourceReady())return null;
        $r=$this->query("SELECT r.id,r.display_name,r.status,EXISTS(SELECT 1 FROM office_crm_relation_roles roles WHERE roles.relation_id=r.id AND roles.role_code='supplier') AS supplier_role
            FROM office_crm_external_identities e JOIN office_crm_relations r ON r.id=e.relation_id
            JOIN office_material_supplier_events a ON a.relation_id=r.id AND a.supplier_id=?
            WHERE e.provider_code=? AND e.external_id=?",[$supplier,self::PROVIDER,(string)$supplier])->fetch(PDO::FETCH_ASSOC);
        return $r?:null;
    }
    public function importAllowed(int $supplier):bool{
        $r=$this->relationForSupplier($supplier);
        return $r!==null&&$r['status']==='active'&&(int)$r['supplier_role']===1;
    }
    /** Canonical supplier creation or explicit existing code binding; no automatic name matching. */
    public function bind(int $relation,string $mode,string $code,string $reason):int{
        $this->requireManage();
        $code=self::clean($code,64,$mode==='link');$reason=self::clean($reason,500);
        if($relation<1||!in_array($mode,['create','link'],true)||($mode==='create'&&$code!==''))throw new DomainException('Kies een CRM-leverancier en een geldige actie.');
        if($this->db->inTransaction())throw new DomainException('Leveranciersbeheer vereist een eigen transactie.');
        if((int)$this->db->query("SELECT GET_LOCK('office_test_material_supplier_bind',5)")->fetchColumn()!==1)throw new DomainException('Leveranciersbeheer is bezet. Probeer opnieuw.');
        try{
            $this->db->beginTransaction();$this->requireManage();
            $r=$this->query("SELECT r.id,r.display_name FROM office_crm_relations r
                JOIN office_crm_relation_roles roles ON roles.relation_id=r.id AND roles.role_code='supplier'
                WHERE r.id=? AND r.status='active' FOR UPDATE",[$relation])->fetch(PDO::FETCH_ASSOC);
            if(!$r)throw new DomainException('Kies een actieve CRM-relatie met leveranciersrol.');
            if($this->query('SELECT 1 FROM office_crm_external_identities WHERE provider_code=? AND relation_id=?',[self::PROVIDER,$relation])->fetchColumn()!==false
                ||$this->query('SELECT 1 FROM office_material_supplier_events WHERE relation_id=?',[$relation])->fetchColumn()!==false)throw new DomainException('Deze CRM-leverancier is al gekoppeld.');
            $name=self::clean((string)$r['display_name'],255);
            if($mode==='create'){
                // Reconcile legacy active records first; do not silently duplicate a former supplier.
                if($this->query("SELECT 1 FROM brebo_supplier s WHERE s.active=1 AND NOT EXISTS(
                    SELECT 1 FROM office_crm_external_identities e JOIN office_material_supplier_events a ON a.relation_id=e.relation_id AND a.supplier_id=s.id
                    WHERE e.provider_code=? AND e.external_id=CAST(s.id AS CHAR)) LIMIT 1",[self::PROVIDER])->fetchColumn()!==false)
                    throw new DomainException('Koppel eerst de bestaande actieve catalogusleveranciers.');
                if($this->query('SELECT 1 FROM brebo_supplier WHERE name=? LIMIT 1',[$name])->fetchColumn()!==false)throw new DomainException('Er bestaat al een leverancier met deze naam. Controleer en koppel de bestaande code.');
                $code='CRM-'.$relation;
                if($this->query('SELECT 1 FROM brebo_supplier WHERE code=?',[$code])->fetchColumn()!==false)throw new DomainException('Leverancierscode bestaat al.');
                $now=time();
                $this->query('INSERT INTO brebo_supplier(code,name,active,created,changed) VALUES(?,?,1,?,?)',[$code,$name,$now,$now]);
                $supplier=(int)$this->db->lastInsertId();$supplierName=$name;
            }else{
                $s=$this->query('SELECT id,code,name FROM brebo_supplier WHERE code=? FOR UPDATE',[$code])->fetch(PDO::FETCH_ASSOC);
                if(!$s||!hash_equals((string)$s['code'],$code))throw new DomainException('Gebruik de exacte bestaande leverancierscode.');
                $supplier=(int)$s['id'];$supplierName=(string)$s['name'];
            }
            if($this->query('SELECT 1 FROM office_crm_external_identities WHERE provider_code=? AND external_id=?',[self::PROVIDER,(string)$supplier])->fetchColumn()!==false
                ||$this->query('SELECT 1 FROM office_material_supplier_events WHERE supplier_id=?',[$supplier])->fetchColumn()!==false)throw new DomainException('Deze catalogusleverancier is al gekoppeld.');
            $this->query('INSERT INTO office_crm_external_identities(provider_code,external_id,relation_id) VALUES(?,?,?)',[self::PROVIDER,(string)$supplier,$relation]);
            $this->query('INSERT INTO office_material_supplier_events(supplier_id,relation_id,actor_operator_id,action,supplier_code,supplier_name,relation_name,reason) VALUES(?,?,?,?,?,?,?,?)',
                [$supplier,$relation,$this->actor,$mode,$code,$supplierName,$name,$reason]);
            $this->db->commit();return $supplier;
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        finally{$this->db->query("SELECT RELEASE_LOCK('office_test_material_supplier_bind')");}
    }
}
