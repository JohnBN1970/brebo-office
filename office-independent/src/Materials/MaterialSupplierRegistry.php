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
            $supplier=$this->bindLocked($relation,$mode,$code,$reason);
            $this->db->commit();return $supplier;
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        finally{$this->db->query("SELECT RELEASE_LOCK('office_test_material_supplier_bind')");}
    }
    private function bindLocked(int $relation,string $mode,string $code,string $reason):int{
            if(!$this->db->inTransaction())throw new DomainException('Leverancierstransactie vereist.');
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
            return $supplier;
    }

    /** Source-bound onboarding is an explicitly authorized CRM write. */
    public function canOnboardSales():bool{
        return $this->canManage()&&getenv('OFFICE_TEST_CRM_ENABLED')==='enabled'
            &&getenv('OFFICE_CRM_AUTH_MODE')==='session_only'
            &&getenv('OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_CRM_RELATIONS_WRITE_ENABLED')==='enabled';
    }

    private function salesIdentity(array $preview):array{
        require_once __DIR__.'/MaterialSalesPricePlan.php';
        $archive=$preview['archive']??[];$catalogue=$preview['catalogue']??[];
        $meta=$catalogue['metadata']??[];$scope=$catalogue['scope']??[];
        if(($archive['status']??null)!=='read'||($meta['root']??null)!=='PriceCatalogue'
            ||($meta['namespace']??null)!==MaterialSalesCataloguePreview::SALES_NAMESPACE
            ||($scope['groups']??null)!==1||($scope['suppliers']??null)!==1
            ||($scope['ungrouped_articles']??null)!==0||($scope['foreign_articles']??null)!==0
            ||count($scope['supplier_name']??[])!==1||count($scope['supplier_gln']??[])!==1)
            throw new DomainException('Leveranciersaanmaak vereist één eenduidige SALES005-leveranciersidentiteit.');
        $name=self::clean($scope['supplier_name'][0],255);
        $gln=MaterialSalesPricePlan::gln($scope['supplier_gln'][0]);
        return ['name'=>$name,'gln'=>$gln];
    }

    private static function nameKey(string $name):string{
        $parts=preg_split('/[^\p{L}\p{N}]+/u',mb_strtolower($name),-1,PREG_SPLIT_NO_EMPTY);
        foreach($parts?:[] as $part)if(mb_strlen($part)>=3)return $part;
        return mb_strtolower($name);
    }

    /** Name matches are only suggestions, including inactive records. */
    private function crmMatches(string $name,string $search='',bool $lock=false):array{
        $key=self::nameKey($name);$search=mb_substr(trim($search),0,120);
        $tail=" ORDER BY display_name,id LIMIT 51".($lock?' FOR UPDATE':'');
        $select="SELECT id,display_name,relation_kind,status FROM office_crm_relations WHERE ";
        if($search!=='')return $this->query($select."LOCATE(?,LOWER(display_name))>0
            OR LOCATE(?,LOWER(COALESCE(legal_name,'')))>0 OR CAST(id AS CHAR)=?".$tail,
            [mb_strtolower($search),mb_strtolower($search),$search])->fetchAll(PDO::FETCH_ASSOC);
        // Keep the original-name duplicate guard independent of a manual search.
        // Also recognize an existing short company name contained in the source.
        return $this->query($select."LOCATE(?,LOWER(display_name))>0 OR LOCATE(?,LOWER(COALESCE(legal_name,'')))>0
            OR (CHAR_LENGTH(TRIM(display_name))>=3 AND LOCATE(LOWER(TRIM(display_name)),?)>0)
            OR (CHAR_LENGTH(TRIM(COALESCE(legal_name,'')))>=3 AND LOCATE(LOWER(TRIM(legal_name)),?)>0)".$tail,
            [$key,$key,mb_strtolower($name),mb_strtolower($name)])->fetchAll(PDO::FETCH_ASSOC);
    }

    private function registeredGlnRelation(string $gln):?int{
        $id=$this->query("SELECT relation_id FROM office_crm_external_identities WHERE provider_code='sales005_gln' AND external_id=?",[$gln])->fetchColumn();
        return $id===false?null:(int)$id;
    }

    /** Existing approved SALES evidence takes precedence over a name suggestion. */
    private function salesHistoryOwner(string $gln,?int $supplier=null):?int{
        require_once __DIR__.'/MaterialSalesPricePlan.php';
        $q=$this->query("SELECT ci.supplier_id,
            CASE WHEN JSON_VALID(r.source_json) AND JSON_TYPE(JSON_EXTRACT(r.source_json,'$.metadata.supplier_gln'))='STRING'
                 THEN JSON_UNQUOTE(JSON_EXTRACT(r.source_json,'$.metadata.supplier_gln')) ELSE NULL END AS supplier_gln
            FROM brebo_catalog_import ci JOIN brebo_material_import_reviews r ON r.catalog_import_id=ci.id
            WHERE ci.standard=? AND ci.status='actief' ORDER BY ci.id DESC LIMIT 10001",[MaterialSalesPricePlan::STANDARD]);
        $owner=null;$count=0;
        while($row=$q->fetch(PDO::FETCH_ASSOC)){
            if(++$count>10000)throw new DomainException('Eerdere SALES-identiteiten vereisen afzonderlijke controle.');
            $prior=$row['supplier_gln']??null;
            if(!is_string($prior))throw new DomainException('Eerdere SALES-identiteit vereist controle.');
            $id=(int)$row['supplier_id'];
            if($supplier!==null&&$id===$supplier&&!hash_equals($prior,$gln))throw new DomainException('GLN wijkt af van eerder goedgekeurde leverancier.');
            if(hash_equals($prior,$gln)){
                if($owner!==null&&$owner!==$id)throw new DomainException('GLN heeft meerdere eerdere leveranciers; controleer de identiteit.');
                $owner=$id;
            }
        }
        return $owner;
    }

    /** Read-only proposal. The caller must pass a preview from the protected source reader. */
    public function salesOnboardingProposal(array $preview,string $search=''):array{
        if(!$this->canOnboardSales())throw new DomainException('Bevoegd CRM- en leveranciersbeheer vereist.');
        $identity=$this->salesIdentity($preview);
        $glnRelation=$this->registeredGlnRelation($identity['gln']);
        $history=$this->salesHistoryOwner($identity['gln']);
        if($history!==null){
            $binding=$this->relationForSupplier($history);
            if(!$binding)throw new DomainException('Eerdere GLN-leverancier moet eerst worden gereconcilieerd.');
            if($glnRelation!==null&&$glnRelation!==(int)$binding['id'])throw new DomainException('GLN-identiteiten conflicteren.');
            $glnRelation=(int)$binding['id'];
        }
        $matches=$this->crmMatches($identity['name'],$search);
        require_once dirname(__DIR__).'/Crm/OfficeCrmMailRelationCandidates.php';
        $mailId=(int)($preview['message_id']??0);
        $mailRecognition=(new \Brebo\Office\Crm\OfficeCrmMailRelationCandidates($this->db))
            ->forMessages([$mailId],$this->actor,static fn(string $id):bool=>true)[$mailId]??null;
        if($mailRecognition===null)throw new DomainException('Oorspronkelijke zakelijke e-mail kan niet worden gecontroleerd.');
        $mailMatches=$mailRecognition['candidates'];
        $combined=[];
        foreach(array_merge($matches,$mailMatches)as$m)$combined[(string)$m['id']]=$m;
        $matches=array_values($combined);
        if($glnRelation!==null)$matches=$this->query('SELECT id,display_name,relation_kind,status FROM office_crm_relations WHERE id=?',[$glnRelation])->fetchAll(PDO::FETCH_ASSOC);
        $canCreate=$glnRelation===null&&$matches===[]&&$mailMatches===[]&&$this->crmMatches($identity['name'])===[];
        $legacy=$this->query("SELECT s.code,s.name FROM brebo_supplier s
            WHERE s.active=1 AND NOT EXISTS(SELECT 1 FROM office_material_supplier_events e WHERE e.supplier_id=s.id)
            ORDER BY s.name,s.id LIMIT 51")->fetchAll(PDO::FETCH_ASSOC);
        return $identity+['relations'=>$matches,'can_create'=>$canCreate,'legacy'=>$legacy,'known_relation'=>$glnRelation];
    }

    /** Enforce an earlier explicitly registered GLN in addition to the price ledger. */
    public function assertSalesGln(int $supplier,string $gln):void{
        $binding=$this->relationForSupplier($supplier);
        if(!$binding)throw new DomainException('Leverancier is niet aan CRM gekoppeld.');
        $relation=(int)$binding['id'];$registered=$this->registeredGlnRelation($gln);
        if($registered!==null&&$registered!==$relation)throw new DomainException('GLN is gekoppeld aan een andere CRM-leverancier.');
        if($this->query("SELECT 1 FROM office_crm_external_identities WHERE provider_code='sales005_gln' AND relation_id=? AND external_id<>? LIMIT 1",[$relation,$gln])->fetchColumn()!==false)
            throw new DomainException('GLN wijkt af van de eerder bevestigde CRM-leverancier.');
    }

    /** Store the first explicit GLN confirmation and its source reference atomically.
     * The immutable original attachment supplies the archive SHA; the evidence key
     * also retains the selected XML SHA, message attachment and approving operator.
     * Never overwrite the original supplier-binding event.
     */
    private function confirmSalesGln(int $relation,string $gln,int $attachment,string $entryHash):void{
        $registered=$this->registeredGlnRelation($gln);
        if($registered!==null){
            if($registered!==$relation)throw new DomainException('GLN is al gekoppeld.');
            return;
        }
        $this->query("INSERT INTO office_crm_external_identities(provider_code,external_id,relation_id) VALUES('sales005_gln',?,?)",[$gln,$relation]);
        $evidence=$attachment.':'.$this->actor.':'.$entryHash;
        if(strlen($evidence)>128)throw new DomainException('Bronidentiteit is te lang.');
        $this->query("INSERT INTO office_crm_external_identities(provider_code,external_id,relation_id) VALUES('sales005_gln_evidence',?,?)",[$evidence,$relation]);
    }

    /** Verify the original source again and make CRM role, canonical binding
     * and GLN identity atomic. No price, article, or mailbox writes. */
    public function onboardSales(int $attachment,string $entry,string $archiveHash,string $entryHash,string $choice,int $relation,string $code,string $search):int{
        if(!$this->canOnboardSales())throw new DomainException('Bevoegd CRM- en leveranciersbeheer vereist.');
        if($attachment<1||strlen($entry)>512||!preg_match('/^[a-f0-9]{64}$/D',$archiveHash)
            ||!preg_match('/^[a-f0-9]{64}$/D',$entryHash)||!in_array($choice,['new','existing'],true))
            throw new DomainException('Ongeldige leveranciersbevestiging.');
        $code=self::clean($code,64,false);
        if($this->db->inTransaction())throw new DomainException('Leveranciersbeheer vereist een eigen transactie.');
        if((int)$this->db->query("SELECT GET_LOCK('office_test_material_supplier_bind',5)")->fetchColumn()!==1)throw new DomainException('Leveranciersbeheer is bezet.');
        try{
            $this->db->beginTransaction();
            if(!$this->canOnboardSales())throw new DomainException('Bevoegdheid gewijzigd.');
            require_once __DIR__.'/MaterialMailCatalogueSource.php';
            require_once dirname(__DIR__).'/Crm/OfficeCrmRelationWriter.php';
            $preview=(new MaterialMailCatalogueSource($this->db))->read($this->actor,$attachment,$entry,0);
            if(!hash_equals($preview['archive']['archive_sha256']??'',$archiveHash)||!hash_equals($preview['archive']['entry_sha256']??'',$entryHash))
                throw new DomainException('Bron is gewijzigd. Controleer de oorspronkelijke bijlage opnieuw.');
            $plan=$this->salesOnboardingProposal($preview,$search);
            $writer=new \Brebo\Office\Crm\OfficeCrmRelationWriter($this->db);
            if($choice==='new'){
                if($relation!==0||!$plan['can_create']||$this->crmMatches($plan['name'],'',true)!==[])
                    throw new DomainException('Mogelijke bestaande relatie gevonden. Selecteer de bestaande relatie.');
                if($code===''&&$this->query("SELECT 1 FROM brebo_supplier WHERE LOCATE(?,LOWER(name))>0 LIMIT 1",[self::nameKey($plan['name'])])->fetchColumn()!==false)
                    throw new DomainException('Mogelijke bestaande catalogusleverancier gevonden. Controleer de bestaande code.');
                $relation=$writer->create(['relation_kind'=>'company','display_name'=>$plan['name']],['supplier']);
            }else{
                $ids=array_map('intval',array_column($plan['relations'],'id'));
                if($relation<1||!in_array($relation,$ids,true))throw new DomainException('Kies een getoonde CRM-relatie.');
                $r=$this->query('SELECT relation_kind,status FROM office_crm_relations WHERE id=? FOR UPDATE',[$relation])->fetch(PDO::FETCH_ASSOC);
                if(!$r||$r['status']!=='active'||!in_array($r['relation_kind'],['company','organization'],true))throw new DomainException('Kies een actieve bedrijfsrelatie.');
                $writer->addSupplierRole($relation);
            }
            $registered=$this->registeredGlnRelation($plan['gln']);
            if($registered!==null&&$registered!==$relation)throw new DomainException('GLN is al gekoppeld.');
            $binding=$this->query("SELECT supplier_id FROM office_material_supplier_events WHERE relation_id=?",[$relation])->fetchColumn();
            if($binding!==false){
                if($code!==''||!$this->importAllowed((int)$binding))throw new DomainException('Bestaande leverancierskoppeling vereist controle.');
                if($this->query('SELECT 1 FROM brebo_supplier WHERE id=? AND active=1',[$binding])->fetchColumn()===false)
                    throw new DomainException('Bestaande catalogusleverancier is niet actief.');
                $supplier=(int)$binding;
                $this->assertSalesGln($supplier,$plan['gln']);
                $owner=$this->salesHistoryOwner($plan['gln'],$supplier);
                if($owner!==null&&$owner!==$supplier)throw new DomainException('GLN hoort bij een andere eerdere leverancier.');
                // Also retain the first source-bound GLN confirmation for a pre-existing binding.
                $this->confirmSalesGln($relation,$plan['gln'],$attachment,$entryHash);
                $this->db->commit();return $supplier;
            }
            if($code!==''&&$this->query('SELECT 1 FROM brebo_supplier WHERE code=? AND active=1',[$code])->fetchColumn()===false)
                throw new DomainException('Kies een actieve bestaande cataloguscode.');
            $reason='SALES005 bronbevestiging; GLN '.$plan['gln'].'; mailbijlage '.$attachment.'; archief SHA256 '.$archiveHash.'; XML SHA256 '.$entryHash;
            $supplier=$this->bindLocked($relation,$code===''?'create':'link',$code,$reason);
            $this->assertSalesGln($supplier,$plan['gln']);
            $owner=$this->salesHistoryOwner($plan['gln'],$supplier);
            if($owner!==null&&$owner!==$supplier)throw new DomainException('GLN hoort bij een andere eerdere leverancier.');
            $this->confirmSalesGln($relation,$plan['gln'],$attachment,$entryHash);
            $this->db->commit();return $supplier;
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        finally{$this->db->query("SELECT RELEASE_LOCK('office_test_material_supplier_bind')");}
    }
}
