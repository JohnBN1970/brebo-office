<?php
declare(strict_types=1);
namespace Brebo\Office\Materials;

use PDO;
use DomainException;
use Throwable;

/**
 * Explicit catalogue approval only. Reuses the canonical publisher and
 * its supplier-locked transaction; offers/invoices are comparison evidence,
 * never an automatic replacement for a supplier catalogue.
 */
final class MaterialGenericMailPublication
{
    private const LOCK='office_test_generic_material_publication';
    public function __construct(private readonly PDO $db){}

    public static function enabled():bool
    {
        return getenv('OFFICE_TEST_MATERIAL_GENERIC_MAIL_PUBLICATION_ENABLED')==='enabled';
    }

    private function query(string $sql,array $args=[]):\PDOStatement
    {
        $q=$this->db->prepare($sql);$q->execute($args);return $q;
    }

    private static function json(array $data):string
    {
        return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }

    /** Explain conservative publication boundaries without changing preview. */
    public static function blocker(array $proposal,array $plan):?string
    {
        try{
            $scope=$plan['settings']['source_scope']??'';
            if(!in_array($scope,['complete_catalogue','partial_catalogue'],true))
                throw new DomainException('Offertes en facturen blijven prijsbewijs; deze publicatieroute is alleen voor prijslijsten.');
            if(($plan['blocked']??null)!==[]||($plan['changes']??[])===[]||count($plan['changes'])!==($plan['row_count']??null))
                throw new DomainException('De volledige herkende selectie moet zonder blokkades zijn vergeleken.');
            MaterialSupplierProfileService::validateReviewedTable($proposal,$scope);
            foreach($plan['changes']as$row){
                if($row['description_changed'])throw new DomainException('Gewijzigde artikelomschrijving vereist afzonderlijke identiteitscontrole.');
                // A new canonical supplier article cannot silently invent a
                // pack/stock ordering policy from a calculated use-unit price.
                if($row['status']==='new'&&($row['source_price_unit']!==''||bccomp($row['price_quantity'],'1',6)!==0))
                    throw new DomainException('Nieuw artikel met afwijkende prijs- of verpakkingseenheid vereist afzonderlijke artikelinrichting.');
            }
            return null;
        }catch(DomainException|\InvalidArgumentException $e){return $e->getMessage();}
    }

    public function publish(string $actor,int $supplierId,array $proposal,array $options,string $expected,string $reason):array
    {
        $registry=new MaterialSupplierRegistry($this->db,$actor);
        if(!self::enabled()||!$registry->canManage())throw new DomainException('Generieke prijspublicatie is niet vrijgegeven of niet toegestaan.');
        $reason=trim($reason);
        if(!preg_match('/^[a-f0-9]{64}$/D',$expected)||$reason===''||!mb_check_encoding($reason,'UTF-8')
            ||mb_strlen($reason)>500||preg_match('/[\x00-\x1f\x7f]/',$reason))throw new DomainException('Bevestigde vergelijking en reden voor publicatie vereist.');
        if($this->db->inTransaction())throw new DomainException('Prijspublicatie vereist een eigen transactie.');
        $comparison=new MaterialGenericPriceComparison($this->db);
        $preview=$comparison->compare($actor,$supplierId,$proposal,$options);
        if(($problem=self::blocker($proposal,$preview))!==null)throw new DomainException($problem);
        $relationId=$preview['supplier']['relation_id'];
        $original=$proposal['source'];$settings=$preview['settings'];
        $input=[];$normalized=[];$normalizer=new MaterialImportRows();
        foreach($proposal['rows']as$row){
            $approved=$comparison->approvedInput($row,$preview['supplier'],$settings);
            $input[]=$approved;$normalized[]=$normalizer->approve($approved);
        }
        usort($normalized,static fn(array $a,array $b):int=>[$a['article_code'],$a['price_date'],$a['currency']]<=>[$b['article_code'],$b['price_date'],$b['currency']]);
        $intent=hash('sha256',self::json([$supplierId,$relationId,$original['sha256'],$settings,$normalized]));
        $source=array_replace($original,[
            'kind'=>'mail_catalogue_approved','original_source'=>$original,
            'publication'=>['version'=>1,'relation_id'=>$relationId,'intent_sha256'=>$intent,'comparison_sha256'=>$expected,'settings'=>$settings,'reason'=>$reason],
        ]);
        if(strlen(self::json($normalized))>8000000)throw new DomainException('De volledige goedgekeurde selectie is te groot voor veilige opslag.');
        // Serializes the new mail publication route across suppliers; the
        // existing publisher additionally serializes all writers per supplier.
        if((int)$this->query("SELECT GET_LOCK('".self::LOCK."',5)")->fetchColumn()!==1)
            throw new DomainException('Prijspublicatie is bezet. Probeer opnieuw.');
        try{
            $publisher=new MaterialCatalogPublisher(new PdoMaterialCatalogStore($this->db),$normalizer,
                fn(string $id):bool=>(new MaterialSupplierRegistry($this->db,$id))->canManage());
            // The guard runs inside the existing canonical writer transaction,
            // after its supplier row lock and before any article/price write.
            return $publisher->publish($actor,$supplierId,$source,$input,time(),
                function(array $supplier,array $rows)use($actor,$supplierId,$registry,$relationId,$proposal,$settings,$original,$expected,$intent,$comparison,$normalized):?array{
                    if(!self::enabled()||$rows!==$normalized||(int)$supplier['id']!==$supplierId)
                        throw new DomainException('Goedgekeurde bronselectie is gewijzigd.');
                    if($this->query("SELECT a.id FROM office_operator_accounts a JOIN office_test_site_administrators s ON s.operator_id=a.id WHERE a.id=? AND a.active=1 FOR UPDATE",[$actor])->fetchColumn()===false
                        ||count($this->query("SELECT permission FROM office_module_permissions WHERE operator_id=? AND module='materials' AND permission IN ('read','import') FOR UPDATE",[$actor])->fetchAll(PDO::FETCH_COLUMN))!==2)
                        throw new DomainException('Actueel publicatierecht ontbreekt.');
                    if($this->query('SELECT relation_id FROM office_material_supplier_events WHERE supplier_id=? AND relation_id=? FOR UPDATE',[$supplierId,$relationId])->fetchColumn()===false
                        ||$this->query("SELECT relation_id FROM office_crm_external_identities WHERE provider_code='material_catalog' AND external_id=? AND relation_id=? FOR UPDATE",[(string)$supplierId,$relationId])->fetchColumn()===false
                        ||$this->query("SELECT id FROM office_crm_relations WHERE id=? AND status='active' FOR UPDATE",[$relationId])->fetchColumn()===false
                        ||$this->query("SELECT relation_id FROM office_crm_relation_roles WHERE relation_id=? AND role_code='supplier' FOR UPDATE",[$relationId])->fetchColumn()===false)
                        throw new DomainException('Actuele leveranciersbinding ontbreekt.');
                    if($this->query("SELECT x.mailbox_id FROM office_mail_attachments att JOIN office_mail_messages m ON m.id=att.message_id
                        JOIN office_mail_mailboxes b ON b.id=m.mailbox_id AND b.active=1 AND b.mailbox_type='functional'
                        JOIN office_mail_mailbox_access x ON x.mailbox_id=b.id AND x.operator_id=? AND x.can_read=1
                        WHERE att.id=? FOR UPDATE",[$actor,$original['attachment_id']])->fetchColumn()===false)
                        throw new DomainException('Actueel mailboxrecht ontbreekt.');
                    if(!$registry->canManage())throw new DomainException('Publicatiebevoegdheid is gewijzigd.');
                    (new MaterialMailCatalogueSource($this->db))->verifyProposal($actor,$original);
                    $previous=$this->query("SELECT ci.id,ci.supplier_id,ci.status,ci.record_count,r.source_json
                        FROM brebo_material_import_reviews r JOIN brebo_catalog_import ci ON ci.id=r.catalog_import_id
                        WHERE r.source_sha256=? ORDER BY ci.id LIMIT 2",[$original['sha256']])->fetchAll(PDO::FETCH_ASSOC);
                    if($previous!==[]){
                        $old=$previous[0];$data=json_decode($old['source_json'],true,32,JSON_THROW_ON_ERROR);
                        if(count($previous)!==1||(int)$old['supplier_id']!==$supplierId||$old['status']!=='actief'
                            ||($data['kind']??'')!=='mail_catalogue_approved'
                            ||!is_string($data['publication']['intent_sha256']??null)||!hash_equals($data['publication']['intent_sha256'],$intent))
                            throw new DomainException('Deze bron is eerder gebruikt met een andere selectie of identiteit. Afzonderlijke correctiereview vereist.');
                        $priorPlan=$data['publication']['comparison_sha256']??null;
                        if(!is_string($priorPlan)||(!hash_equals($priorPlan,$expected)
                            &&!hash_equals($comparison->compare($actor,$supplierId,$proposal,$settings)['sha256'],$expected)))
                            throw new DomainException('Bevestig de eerdere goedgekeurde of actuele vergelijking opnieuw.');
                        return ['status'=>'already_imported','import_id'=>(int)$old['id'],'records'=>(int)$old['record_count']];
                    }
                    $plan=$comparison->compare($actor,$supplierId,$proposal,$settings);
                    if(($plan['supplier']['relation_id']??null)!==$relationId||!hash_equals($plan['sha256'],$expected))
                        throw new DomainException('Bron of prijsvergelijking is gewijzigd. Controleer opnieuw.');
                    if(($problem=self::blocker($proposal,$plan))!==null)throw new DomainException($problem);
                    // Do not insert a backdated catalogue price over an
                    // already scheduled newer source. Bound lookup by supplier.
                    $newer=$this->query("SELECT DISTINCT sa.supplier_article_no FROM brebo_supplier_article sa
                        JOIN brebo_article_price p ON p.supplier_article_id=sa.id
                        JOIN brebo_catalog_import ci ON ci.id=p.catalog_import_id AND ci.status='actief'
                        WHERE sa.supplier_id=? AND p.currency='EUR' AND p.quantity_from<=1 AND p.valid_from>? LIMIT 50001",
                        [$supplierId,$settings['price_date']])->fetchAll(PDO::FETCH_COLUMN);
                    if(count($newer)>50000)throw new DomainException('Prijshistorie vereist een grotere review.');
                    $codes=array_fill_keys(array_map(static fn(array $row):string=>'#'.strtolower($row['article_code']),$rows),true);
                    foreach($newer as$code)if(isset($codes['#'.strtolower($code)]))
                        throw new DomainException('Een nieuwere prijsversie bestaat al voor een geselecteerd artikel.');
                    return null;
                });
        }finally{$this->query("SELECT RELEASE_LOCK('".self::LOCK."')");}
    }
}
