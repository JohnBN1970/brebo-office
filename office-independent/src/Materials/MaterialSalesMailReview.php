<?php
declare(strict_types=1);
namespace Brebo\Office\Materials;

use PDO;
use DomainException;
use Throwable;

require_once __DIR__.'/MaterialSalesPricePlan.php';
require_once __DIR__.'/MaterialMailCatalogueSource.php';
require_once __DIR__.'/MaterialSupplierRegistry.php';

/** One source-bound review and one transaction against the existing native
 * catalogue. Never creates a supplier, modifies an existing article identity,
 * deactivates an absent item or touches calculations or stock.
 */
final class MaterialSalesMailReview
{
    private const MAX_JSON=8000000;

    public function __construct(private readonly PDO $db){}
    private function query(string $sql,array $args=[]):\PDOStatement
    {
        $q=$this->db->prepare($sql);$q->execute($args);return $q;
    }
    private static function json(mixed $value):string
    {
        return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }
    public static function publicationEnabled():bool
    {
        return getenv('OFFICE_TEST_MATERIAL_SALES_PUBLICATION_ENABLED')==='enabled';
    }

    private function supplier(string $actor,int $supplier,bool $lock):array
    {
        $registry=new MaterialSupplierRegistry($this->db,$actor);
        if(!$registry->sourceReady())throw new DomainException('Native materiaalbron is niet vrijgegeven.');
        (new OfficeMaterialAccess($this->db))->requireImport($actor);
        if($supplier<1)throw new DomainException('Kies een gekoppelde CRM-leverancier.');
        // Same lock order as supplier binding: CRM identity first, supplier next.
        $binding=$this->query("SELECT r.id,r.display_name FROM office_material_supplier_events a
            JOIN office_crm_external_identities e ON e.provider_code='material_catalog' AND e.external_id=CAST(a.supplier_id AS CHAR) AND e.relation_id=a.relation_id
            JOIN office_crm_relations r ON r.id=e.relation_id AND r.status='active'
            JOIN office_crm_relation_roles roles ON roles.relation_id=r.id AND roles.role_code='supplier'
            WHERE a.supplier_id=?".($lock?' FOR UPDATE':''),[$supplier])->fetch(PDO::FETCH_ASSOC);
        $s=$this->query('SELECT id,name,active FROM brebo_supplier WHERE id=?'.($lock?' FOR UPDATE':''),[$supplier])->fetch(PDO::FETCH_ASSOC);
        if(!$binding||!$s||(int)$s['active']!==1)throw new DomainException('Leverancier is niet actief of niet aan CRM gekoppeld.');
        return ['id'=>(int)$s['id'],'name'=>$s['name'],'relation_id'=>(string)$binding['id'],'relation_name'=>$binding['display_name']];
    }

    private function singleton(array $values,string $label,int $limit):string
    {
        if(count($values)!==1||!is_string($values[0])||$values[0]===''||mb_strlen($values[0])>$limit||preg_match('/[\x00-\x1f\x7f]/',$values[0]))
            throw new DomainException($label.' ontbreekt of is niet eenduidig.');
        return $values[0];
    }

    private function optionalSingleton(array $values,string $label,int $limit):?string
    {
        return $values===[]?null:$this->singleton($values,$label,$limit);
    }

    private function load(string $actor,int $attachment,?string $entry):array
    {
        $raw=[];$sourceBytes=0;
        $preview=(new MaterialMailCatalogueSource($this->db))->read($actor,$attachment,$entry,0,static function(array $row)use(&$raw,&$sourceBytes):void{
            $sourceBytes+=strlen(self::json($row));
            if($sourceBytes>self::MAX_JSON)throw new DomainException('Catalogusbron overschrijdt de veilige reviewgrens.');
            $raw[]=$row;
        });
        if(!isset($preview['catalogue'])||$preview['archive']['status']!=='read')throw new DomainException('Selecteer eerst één SALES XML-bestand.');
        $meta=$preview['catalogue']['metadata'];
        $scope=$preview['catalogue']['scope'];
        if($meta['root']!=='PriceCatalogue'||$meta['namespace']!==MaterialSalesCataloguePreview::SALES_NAMESPACE)
            throw new DomainException('Publicatie vereist de officiële SALES005-artikelberichtnamespace.');
        if($scope['groups']!==1||$scope['suppliers']!==1||$scope['ungrouped_articles']!==0||$scope['foreign_articles']!==0)
            throw new DomainException('Publicatie vereist één eenduidige SALES-leveranciersgroep met alle artikelregels in die groep.');
        $messageDate=$this->optionalSingleton($scope['message_date'],'Berichtdatum',10);
        $startDate=$this->optionalSingleton($scope['start_date'],'Catalogusstartdatum',10);
        if($messageDate!==null)$messageDate=MaterialSalesPricePlan::date($messageDate);
        if($startDate!==null)$startDate=MaterialSalesPricePlan::date($startDate);
        $mutation=$this->singleton($scope['mutation_code'],'Mutatiecode',4);
        if(!in_array($mutation,['4','9'],true))throw new DomainException('Onbekende SALES-mutatiecode; volledige of mutatiebron vereist.');
        $currency=$this->optionalSingleton($scope['currency'],'Catalogusvaluta',3);
        if($currency!==null&&$currency!=='EUR')throw new DomainException('Alleen EUR-catalogi zijn ondersteund.');
        $metadata=[
            'supplier_name'=>$this->optionalSingleton($scope['supplier_name'],'Leveranciersnaam',255),
            'supplier_gln'=>MaterialSalesPricePlan::gln($this->singleton($scope['supplier_gln'],'GLN',13)),
            'catalogue_number'=>$this->singleton($scope['catalogue_number'],'Catalogusnummer',128),
            'catalogue_date'=>MaterialSalesPricePlan::date($messageDate??$startDate),
            'message_date'=>$messageDate,'catalogue_start'=>$startDate,'currency'=>$currency,'mutation_code'=>$mutation,
            'price_change_indicator'=>$this->optionalSingleton($scope['price_change_indicator'],'Prijswijzigingsindicator',5),
            'namespace'=>$meta['namespace'],
        ];
        $source=[
            'kind'=>'office_mail_sales005','attachment_id'=>$attachment,'filename'=>$preview['filename'],'entry'=>$preview['archive']['entry'],
            'archive_sha256'=>$preview['archive']['archive_sha256'],'xml_sha256'=>$preview['archive']['entry_sha256'],
            'metadata'=>$metadata,
        ];
        if(!hash_equals($source['xml_sha256'],$preview['catalogue']['xml_sha256']))throw new DomainException('XML-bronidentiteit wijkt af.');
        $rows=[];$blocked=[];$seen=[];$normalizer=new MaterialSalesPricePlan();
        foreach($raw as$r){
            $code=$r['code'];
            try{
                if(!is_string($code)||!preg_match('~^[A-Za-z0-9][A-Za-z0-9 ._+/:-]{0,127}$~D',$code))throw new DomainException('Artikelcode vereist exacte gecontroleerde koppeling.');
                $key='#'.strtolower($code);
                if(isset($seen[$key]))throw new DomainException('Dubbele artikelcode binnen de bron.');
                $seen[$key]=true;
                $rows[$key]=$normalizer->normalize($r,$metadata['catalogue_start'],$metadata['currency']);
            }catch(DomainException $e){$blocked[]=['line'=>$r['line'],'code'=>$code??'','reason'=>$e->getMessage()];}
        }
        if(count($raw)!==(int)$preview['catalogue']['summary']['articles'])throw new DomainException('Catalogus is niet volledig ingelezen.');
        ksort($rows,SORT_STRING);
        return ['source'=>$source,'rows'=>$rows,'blocked'=>$blocked,'article_count'=>count($raw)];
    }

    private function compare(array $supplier,array $loaded):array
    {
        $source=$loaded['source'];$metadata=$source['metadata'];
        // A source-onboarded GLN must agree with the confirmed CRM identity.
        (new MaterialSupplierRegistry($this->db,''))->assertSalesGln($supplier['id'],$metadata['supplier_gln']);
        // Read approved SALES provenance across all suppliers; no automatic
        // GLN relationship creation. A later source cannot change a proven GLN.
        $previous=$this->query("SELECT ci.id,ci.supplier_id,ci.source_hash,r.source_json
            FROM brebo_catalog_import ci JOIN brebo_material_import_reviews r ON r.catalog_import_id=ci.id
            WHERE ci.standard=? AND ci.status='actief' ORDER BY ci.id DESC LIMIT 10001",[MaterialSalesPricePlan::STANDARD]);
        $latestDate=null;$sameImport=null;$priorId=0;$priorFactors=[];$historyCount=0;
        $importHash=hash('sha256','office-sales005-v1:'.$supplier['id'].':'.$source['xml_sha256']);
        while($p=$previous->fetch(PDO::FETCH_ASSOC)){
            if(++$historyCount>10000)throw new DomainException('Te veel eerdere SALES-versies voor deze review.');
            $old=json_decode($p['source_json'],true,32,JSON_THROW_ON_ERROR);
            $m=$old['metadata']??null;
            if(!is_array($m)||!is_string($m['supplier_gln']??null)||!is_string($m['catalogue_date']??null))throw new DomainException('Eerdere SALES-identiteit vereist controle.');
            if((int)$p['supplier_id']===$supplier['id']){
                if(!hash_equals($m['supplier_gln'],$metadata['supplier_gln']))throw new DomainException('GLN wijkt af van de eerder goedgekeurde leverancier.');
                $latestDate=$latestDate===null?$m['catalogue_date']:max($latestDate,$m['catalogue_date']);
                $priorId=max($priorId,(int)$p['id']);
                $factors=$old['article_factors']??[];
                if(!is_array($factors))throw new DomainException('Eerdere gebruikseenheden vereisen controle.');
                foreach($factors as$key=>$factor){
                    if(!is_string($key)||!str_starts_with($key,'#')||!is_string($factor))throw new DomainException('Eerdere gebruikseenheden vereisen controle.');
                    if(!isset($priorFactors[$key]))$priorFactors[$key]=$factor;
                }
                if(hash_equals((string)$p['source_hash'],$importHash))$sameImport=(int)$p['id'];
            }elseif(hash_equals($m['supplier_gln'],$metadata['supplier_gln']))throw new DomainException('GLN is al gebruikt bij een andere catalogusleverancier.');
        }
        $previous->closeCursor();
        if($sameImport!==null)return ['status'=>'already_imported','import_id'=>$sameImport,'supplier'=>$supplier,'source'=>$source];
        if($latestDate!==null&&$metadata['catalogue_date']<$latestDate)throw new DomainException('Oudere catalogusversie kan een nieuwere goedgekeurde versie niet vervangen.');
        $articles=$this->query("SELECT sa.id,sa.supplier_article_no,sa.gtin,sa.order_unit,sa.use_unit,sa.conversion_factor,sa.minimum_order,
            sa.product_group,sa.product_url,sa.active,a.id AS article_id,a.description,a.base_unit,a.active AS article_active
            FROM brebo_supplier_article sa JOIN brebo_article a ON a.id=sa.article_id WHERE sa.supplier_id=? ORDER BY sa.id LIMIT 50001",[$supplier['id']])->fetchAll(PDO::FETCH_ASSOC);
        if(count($articles)>50000)throw new DomainException('Bestaande leveranciercatalogus vereist grotere review.');
        $byCode=[];foreach($articles as$a){
            $key='#'.strtolower($a['supplier_article_no']);
            if(isset($byCode[$key]))throw new DomainException('Bestaande catalogus bevat dubbele artikelidentiteiten.');
            $byCode[$key]=$a;
        }
        $oldPrices=$this->query("SELECT p.id,p.supplier_article_id,p.valid_from,p.valid_until,p.net_price,p.gross_price,p.vat_rate,p.catalog_import_id,
                r.catalog_import_id AS reviewed
            FROM brebo_article_price p JOIN brebo_supplier_article sa ON sa.id=p.supplier_article_id
            JOIN brebo_catalog_import ci ON ci.id=p.catalog_import_id AND ci.status='actief'
            LEFT JOIN brebo_material_import_reviews r ON r.catalog_import_id=ci.id
            WHERE sa.supplier_id=? AND p.currency='EUR' AND p.quantity_from<=1
            ORDER BY p.supplier_article_id,p.valid_from DESC,p.id DESC LIMIT 100001",[$supplier['id']])->fetchAll(PDO::FETCH_ASSOC);
        if(count($oldPrices)>100000)throw new DomainException('Bestaande prijshistorie vereist grotere review.');
        $byPrice=[];foreach($oldPrices as$p)$byPrice[$p['supplier_article_id']][]=$p;
        $changes=[];$rows=[];$blocked=$loaded['blocked'];$counts=['new'=>0,'up'=>0,'down'=>0,'unchanged'=>0,'no_previous_price'=>0,'metadata_changed'=>0,'missing_from_source'=>0,'blocked'=>0];
        $present=[];
        foreach($loaded['rows']as$key=>$row){
            $present[$key]=true;$existing=$byCode[$key]??null;
            try{
                if($existing!==null){
                    if(!hash_equals($existing['supplier_article_no'],$row['code'])||(int)$existing['active']!==1||(int)$existing['article_active']!==1)throw new DomainException('Bestaand artikel vereist identiteits- of statuscontrole.');
                    $same=MaterialSalesPricePlan::unit($existing['base_unit'])===$row['use_unit']
                        &&MaterialSalesPricePlan::unit($existing['order_unit'])===$row['order_unit']
                        &&MaterialSalesPricePlan::unit($existing['use_unit'])===$row['use_unit']
                        &&bccomp((string)$existing['conversion_factor'],$row['factor_a'],6)===0
                        &&bccomp($priorFactors[$key]??'1.000000',$row['factor_b'],6)===0
                        &&bccomp((string)$existing['minimum_order'],$row['minimum_order'],4)===0
                        &&($existing['gtin']??null)===$row['gtin']&&($existing['product_group']??null)===$row['product_group']
                        &&($existing['product_url']??null)===$row['product_url']&&$existing['description']===$row['description'];
                    if(!$same){$counts['metadata_changed']++;throw new DomainException('Artikelgegevens of besteleenheden verschillen; afzonderlijk beoordelen.');}
                }
                $item=[];
                foreach($row['prices']as$price){
                    $previousPrice=null;
                    if($existing!==null)foreach($byPrice[$existing['id']]??[]as$p){
                        if($p['valid_from']<=$price['from']&&($p['valid_until']===null||$p['valid_until']===''||$p['valid_until']>=$price['from'])){$previousPrice=$p;break;}
                    }
                    if($previousPrice!==null&&$previousPrice['reviewed']===null)throw new DomainException('Vorige actuele prijs is niet goedgekeurd.');
                    $status=$existing===null?'new':($previousPrice===null?'no_previous_price':match(bccomp($price['net_price'],$previousPrice['net_price'],4)){1=>'up',-1=>'down',default=>'unchanged'});
                    $item[]=['line'=>$row['line'],'code'=>$row['code'],'description'=>$row['description'],'unit'=>$row['use_unit'],
                        'from'=>$price['from'],'old_price'=>$previousPrice['net_price']??null,'new_price'=>$price['net_price'],
                        'old_price_id'=>$previousPrice===null?null:(int)$previousPrice['id'],'status'=>$status];
                }
                foreach($item as$c){$counts[$c['status']]++;$changes[]=$c;}
                $row['existing']=$existing===null?null:['supplier_article_id'=>(int)$existing['id'],'article_id'=>(int)$existing['article_id']];
                $rows[]=$row;
            }catch(DomainException $e){$blocked[]=['line'=>$row['line'],'code'=>$row['code'],'reason'=>$e->getMessage()];}
        }
        // Blocked rows are not evidence of missing articles either.
        foreach($loaded['blocked']as$b)if($b['code']!=='')$present['#'.strtolower($b['code'])]=true;
        $missing=[];
        foreach($byCode as$key=>$a)if((int)$a['active']===1&&(int)$a['article_active']===1&&!isset($present[$key])){$counts['missing_from_source']++;if(count($missing)<50)$missing[]=$a['supplier_article_no'];}
        $counts['blocked']=count($blocked);
        $status=$blocked===[]&&count($rows)===$loaded['article_count']?'ready':'blocked';
        $plan=['status'=>$status,'supplier'=>$supplier,'source'=>$source,'import_hash'=>$importHash,'prior_import_id'=>$priorId,
            'article_count'=>$loaded['article_count'],'counts'=>$counts,'changes'=>$changes,'blocked'=>$blocked,'missing_sample'=>$missing,'rows'=>$rows];
        // Include all existing relevant state, not just the visible page.
        $plan['comparison_sha256']=hash('sha256',self::json([$supplier,$articles,$oldPrices,$priorId]));
        $serialized=self::json($plan);
        if(strlen($serialized)>self::MAX_JSON)throw new DomainException('Catalogusreview overschrijdt de veilige opslaggrens.');
        $plan['sha256']=hash('sha256',$serialized);
        return $plan;
    }

    public function preview(string $actor,int $supplier,int $attachment,?string $entry):array
    {
        return $this->compare($this->supplier($actor,$supplier,false),$this->load($actor,$attachment,$entry));
    }

    public function publish(string $actor,int $supplier,int $attachment,string $entry,string $expected,string $reason):array
    {
        if(!self::publicationEnabled())throw new DomainException('Collectieve SALES-publicatie is nog niet vrijgegeven.');
        if(!preg_match('/^[a-f0-9]{64}$/D',$expected)||trim($reason)===''||mb_strlen($reason)>500||preg_match('/[\x00-\x1f\x7f]/',$reason))throw new DomainException('Bevestigde review en reden vereist.');
        if($this->db->inTransaction())throw new DomainException('Cataloguspublicatie vereist een eigen transactie.');
        if((int)$this->query("SELECT GET_LOCK('office_test_sales_catalogue_publication',5)")->fetchColumn()!==1)throw new DomainException('Cataloguspublicatie is bezet.');
        try{
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $this->db->beginTransaction();
            $s=$this->supplier($actor,$supplier,true);
            // Lock current active actor and both grants, then the original
            // functional mailbox grant. These are not inferred from sender.
            if(count($this->query("SELECT p.permission FROM office_module_permissions p JOIN office_operator_accounts a ON a.id=p.operator_id
                WHERE p.operator_id=? AND a.active=1 AND p.module='materials' AND p.permission IN ('read','import') FOR UPDATE",[$actor])->fetchAll(PDO::FETCH_COLUMN))!==2)
                throw new DomainException('Actuele importrechten ontbreken.');
            if($this->query("SELECT x.mailbox_id FROM office_mail_attachments att JOIN office_mail_messages m ON m.id=att.message_id
                JOIN office_mail_mailboxes b ON b.id=m.mailbox_id AND b.active=1 AND b.mailbox_type='functional'
                JOIN office_mail_mailbox_access x ON x.mailbox_id=b.id AND x.operator_id=? AND x.can_read=1
                WHERE att.id=? FOR UPDATE",[$actor,$attachment])->fetchColumn()===false)throw new DomainException('Actueel mailboxrecht ontbreekt.');
            $plan=$this->compare($s,$this->load($actor,$attachment,$entry));
            if($plan['status']==='already_imported'){$this->db->commit();return $plan;}
            if($plan['status']!=='ready'||!hash_equals($plan['sha256'],$expected))throw new DomainException('Bron of prijsvergelijking is gewijzigd of bevat blokkades. Controleer opnieuw.');
            $source=$plan['source'];$now=time();$rows=$plan['rows'];$priceCount=array_sum(array_map(static fn(array $r):int=>count($r['prices']),$rows));
            $reference='office:mail-sales:'.$source['xml_sha256'];
            $this->query('INSERT INTO brebo_catalog_import(supplier_id,standard,source_name,source_hash,price_date,status,record_count,created) VALUES(?,?,?,?,?,?,?,?)',
                [$supplier,MaterialSalesPricePlan::STANDARD,$reference,$plan['import_hash'],$source['metadata']['catalogue_date'],'actief',$priceCount,$now]);
            $import=(int)$this->db->lastInsertId();$created=0;$reviewRows=[];$reviewBytes=0;$articleFactors=[];
            foreach($rows as$row){
                $articleFactors['#'.strtolower($row['code'])]=$row['factor_b'];
                $articleSource=$row['source'];unset($articleSource['prices']);
                if($row['existing']===null){
                    $code='MAT-'.substr(hash('sha256',$supplier."\0".$row['code']),0,40);
                    $this->query('INSERT INTO brebo_article(code,description,search_text,base_unit,cost_category,active,created,changed) VALUES(?,?,?,?,?,1,?,?)',
                        [$code,$row['description'],mb_strtolower($row['description'].' '.$row['code'].' '.($row['gtin']??'')),$row['use_unit'],'Materiaal',$now,$now]);
                    $article=(int)$this->db->lastInsertId();
                    $this->query('INSERT INTO brebo_supplier_article(article_id,supplier_id,supplier_article_no,gtin,order_unit,use_unit,conversion_factor,minimum_order,product_group,product_url,active) VALUES(?,?,?,?,?,?,?,?,?,?,1)',
                        [$article,$supplier,$row['code'],$row['gtin'],$row['order_unit'],$row['use_unit'],$row['factor_a'],$row['minimum_order'],$row['product_group'],$row['product_url']]);
                    $supplierArticle=(int)$this->db->lastInsertId();$created++;
                }else{$supplierArticle=$row['existing']['supplier_article_id'];}
                foreach($row['prices']as$p){
                    $this->query('INSERT INTO brebo_article_price(supplier_article_id,catalog_import_id,valid_from,valid_until,quantity_from,net_price,gross_price,currency,vat_rate) VALUES(?,?,?,?,?,?,?,?,?)',
                        [$supplierArticle,$import,$p['from'],$p['until'],$p['quantity_from'],$p['net_price'],$p['gross_price'],$p['currency'],$p['vat_rate']]);
                    $reviewRow=['supplier'=>$s['name'],'article_code'=>$row['code'],'description'=>$row['description'],'unit'=>$row['use_unit'],
                        'net_price'=>$p['net_price'],'price_date'=>$p['from'],'currency'=>$p['currency'],'source_price'=>$p['raw']['net'],
                        'price_quantity'=>$p['raw']['basis'],'discount_percentage'=>'0','source_row'=>(string)$row['line'],
                        'source_price_unit'=>$p['price_unit'],'sales_source'=>$articleSource,'sales_price'=>$p,'price_id'=>(int)$this->db->lastInsertId()];
                    $reviewBytes+=strlen(self::json($reviewRow))+1;
                    if($reviewBytes>self::MAX_JSON)throw new DomainException('Catalogusreview overschrijdt de veilige opslaggrens.');
                    $reviewRows[]=$reviewRow;
                }
            }
            $source['supplier']=$s;$source['plan_sha256']=$plan['sha256'];$source['comparison_sha256']=$plan['comparison_sha256'];
            $source['review_counts']=$plan['counts'];$source['reason']=$reason;$source['article_factors']=$articleFactors;
            if(strlen(self::json($source))>self::MAX_JSON)throw new DomainException('Catalogusprovenance overschrijdt de veilige opslaggrens.');
            $reviewJson=self::json($reviewRows);
            if(strlen($reviewJson)>self::MAX_JSON)throw new DomainException('Catalogusreview overschrijdt de veilige opslaggrens.');
            $this->query('INSERT INTO brebo_material_import_reviews(catalog_import_id,actor_id,source_sha256,source_reference,source_json,reviewed_rows_json,reviewed_at) VALUES(?,?,?,?,?,?,?)',
                [$import,$actor,$source['xml_sha256'],$reference,self::json($source),$reviewJson,$now]);
            $this->db->commit();
            return ['status'=>'completed','import_id'=>$import,'articles_created'=>$created,'price_records'=>$priceCount];
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        finally{$this->query("SELECT RELEASE_LOCK('office_test_sales_catalogue_publication')");}
    }
}
