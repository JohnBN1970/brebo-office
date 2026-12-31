<?php
declare(strict_types=1);
namespace Brebo\Office\Materials;
use PDO;

/** Reads the verified shared catalogue; callers must enforce Office materials/read. */
final class MaterialCatalogReadModel
{
    public function __construct(private readonly PDO $db,private readonly string $prefix='')
    {
        if(!preg_match('/^[A-Za-z0-9_]{0,32}$/D',$prefix))throw new \InvalidArgumentException('Invalid catalogue prefix');
    }
    private function table(string $name):string{return '`'.$this->prefix.$name.'`';}
    /** Legacy glass resolver uses the latest date and then the highest eligible quantity tier. */
    private static function threshold(?string $quantity):string
    {
        if($quantity===null)return '1';
        if(!preg_match('/^(?:0|[1-9][0-9]{0,14})(?:\.[0-9]{1,4})?$/D',$quantity)||bccomp($quantity,'0',4)<=0)
            throw new \InvalidArgumentException('Invalid price quantity');
        return bccomp($quantity,'1',4)<0?'1':$quantity;
    }
    private function pricePrecedence(?string $quantity):string
    {
        return $quantity===null?'newer.id>p.id':'(newer.quantity_from>p.quantity_from OR (newer.quantity_from=p.quantity_from AND newer.id>p.id))';
    }
    /** Current approved EUR price, including immutable price/import identifiers for Calc review. */
    public function currentArticle(int $supplierArticleId, string $date, ?string $quantity=null): ?array
    {
        $parsed=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if($supplierArticleId<1||!$parsed||$parsed->format('Y-m-d')!==$date)throw new \InvalidArgumentException('Invalid article or price date');
        $sql='SELECT sa.id AS supplier_article_id,s.name AS supplier,sa.supplier_article_no AS article_code,
                a.description,sa.use_unit AS unit,p.id AS price_id,p.catalog_import_id AS import_id,
                p.net_price,p.currency,p.valid_from,p.valid_until,r.reviewed_at
            FROM '.$this->table('brebo_supplier_article').' sa
            JOIN '.$this->table('brebo_supplier').' s ON s.id=sa.supplier_id
            JOIN '.$this->table('brebo_article').' a ON a.id=sa.article_id
            JOIN '.$this->table('brebo_article_price').' p ON p.supplier_article_id=sa.id
            JOIN '.$this->table('brebo_catalog_import').' ci ON ci.id=p.catalog_import_id
            JOIN '.$this->table('brebo_material_import_reviews').' r ON r.catalog_import_id=ci.id
            WHERE sa.id=? AND s.active=1 AND sa.active=1 AND a.active=1 AND ci.status=\'actief\'
              AND p.currency=\'EUR\' AND p.quantity_from<=? AND p.valid_from<=?
              AND (p.valid_until IS NULL OR p.valid_until=\'\' OR p.valid_until>=?)
              AND NOT EXISTS(SELECT 1 FROM '.$this->table('brebo_article_price').' newer
                JOIN '.$this->table('brebo_catalog_import').' ni ON ni.id=newer.catalog_import_id
                WHERE newer.supplier_article_id=sa.id AND newer.currency=p.currency AND newer.quantity_from<=?
                  AND ni.status=\'actief\' AND newer.valid_from<=?
                  AND (newer.valid_until IS NULL OR newer.valid_until=\'\' OR newer.valid_until>=?)
                  AND (newer.valid_from>p.valid_from OR (newer.valid_from=p.valid_from AND '.$this->pricePrecedence($quantity).')))
            ORDER BY p.id DESC LIMIT 1';
        $q=$this->db->prepare($sql);
        $threshold=self::threshold($quantity);
        $q->execute([$supplierArticleId,$threshold,$date,$date,$threshold,$date,$date]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        return is_array($row)?$row:null;
    }

    /** Exact import review receipt. Legacy installations without the hash column fail closed for evidence use. */
    public function reviewReceipt(int $importId):?array
    {
        if($importId<1)return null;
        try{
            $q=$this->db->prepare('SELECT source_sha256,reviewed_at FROM '.$this->table('brebo_material_import_reviews').' WHERE catalog_import_id=?');
            $q->execute([$importId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        }catch(\PDOException){
            return null;
        }
        if(!is_array($row)||!is_string($row['source_sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$row['source_sha256'])
            ||(!is_string($row['reviewed_at']??null)&&!is_int($row['reviewed_at']??null))||trim((string)$row['reviewed_at'])==='')return null;
        return ['source_sha256'=>$row['source_sha256'],'reviewed_at'=>(string)$row['reviewed_at']];
    }

    /** Exact historical article price that is represented by exactly one row in the reviewed import receipt. */
    public function reviewedPriceById(int $supplierArticleId,int $priceId,int $importId):?array
    {
        if($supplierArticleId<1||$priceId<1||$importId<1)return null;
        $sql='SELECT sa.id AS supplier_article_id,s.name AS supplier,sa.supplier_article_no AS article_code,
                a.description,sa.use_unit AS unit,p.id AS price_id,p.catalog_import_id AS import_id,
                p.net_price,p.currency,p.valid_from,p.valid_until,r.source_sha256,r.reviewed_at,r.reviewed_rows_json
            FROM '.$this->table('brebo_supplier_article').' sa
            JOIN '.$this->table('brebo_supplier').' s ON s.id=sa.supplier_id
            JOIN '.$this->table('brebo_article').' a ON a.id=sa.article_id
            JOIN '.$this->table('brebo_article_price').' p ON p.supplier_article_id=sa.id
            JOIN '.$this->table('brebo_catalog_import').' ci ON ci.id=p.catalog_import_id
            JOIN '.$this->table('brebo_material_import_reviews').' r ON r.catalog_import_id=ci.id
            WHERE sa.id=? AND p.id=? AND ci.id=? LIMIT 1';
        try{$q=$this->db->prepare($sql);$q->execute([$supplierArticleId,$priceId,$importId]);$row=$q->fetch(PDO::FETCH_ASSOC);}catch(\PDOException){return null;}
        if(!is_array($row)||($row['currency']??null)!=='EUR'||!is_string($row['unit']??null)||trim($row['unit'])===''
            ||!is_string($row['net_price']??null)||!preg_match('/^[0-9]{1,15}(?:\\.[0-9]{1,4})?$/D',$row['net_price'])
            ||bccomp($row['net_price'],'0',4)<=0||!is_string($row['valid_from']??null)
            ||!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/D',$row['valid_from'])
            ||!is_string($row['source_sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$row['source_sha256'])
            ||(!is_string($row['reviewed_at']??null)&&!is_int($row['reviewed_at']??null))||trim((string)$row['reviewed_at'])==='')return null;
        try{$reviewed=json_decode((string)$row['reviewed_rows_json'],true,512,JSON_THROW_ON_ERROR);}
        catch(\JsonException){return null;}
        if(!is_array($reviewed))return null;
        $matches=array_values(array_filter($reviewed,static fn(mixed $item):bool=>is_array($item)
            &&($item['article_code']??null)===$row['article_code']
            &&($item['description']??null)===$row['description']
            &&is_string($item['supplier']??null)&&mb_strtolower(trim($item['supplier']))===mb_strtolower(trim((string)$row['supplier']))
            &&($item['price_date']??null)===$row['valid_from']&&($item['currency']??null)==='EUR'
            &&($item['unit']??null)===$row['unit']&&is_string($item['net_price']??null)
            &&preg_match('/^[0-9]{1,15}(?:\\.[0-9]{1,4})?$/D',$item['net_price'])===1
            &&bccomp($item['net_price'],(string)$row['net_price'],4)===0));
        if(count($matches)!==1)return null;
        unset($row['reviewed_rows_json']);
        $row['reviewed_at']=(string)$row['reviewed_at'];
        $row['valid_until']=is_string($row['valid_until']??null)&&$row['valid_until']!==''?$row['valid_until']:null;
        // Evidence uses the expiry at approval. Only an exact closure receipt can restore it.
        if($row['valid_until']!==null){
            $q=$this->db->prepare('SELECT r.reviewed_rows_json FROM '.$this->table('brebo_material_import_reviews').' r JOIN '.$this->table('brebo_catalog_import').' ci ON ci.id=r.catalog_import_id JOIN '.$this->table('brebo_supplier_article').' sa ON sa.supplier_id=ci.supplier_id WHERE sa.id=? AND ci.id>? AND ci.price_date=?');
            $start=(new \DateTimeImmutable($row['valid_until']))->modify('+1 day')->format('Y-m-d');
            $q->execute([$supplierArticleId,$importId,$start]);
            while(($json=$q->fetchColumn())!==false){
                $entries=json_decode((string)$json,true);
                if(!is_array($entries))continue;
                foreach($entries as$entry){
                    $close=$entry['closed_offer']??null;
                    if(($close['supplier_article_id']??null)!==$supplierArticleId||($close['until']??null)!==$row['valid_until']||($entry['price_date']??null)!==$start)continue;
                    foreach($close['prior']??[] as$price){
                        if((int)$price['id']===$priceId&&(int)$price['catalog_import_id']===$importId&&array_key_exists('valid_until',$price)){
                            $row['valid_until']=$price['valid_until']===''?null:$price['valid_until'];
                            return $row;
                        }
                    }
                }
            }
        }
        return $row;
    }

    /** Current reviewed linear stock attributes from the exact selected price receipt. */
    public function currentLinearStock(int $supplierArticleId,int $priceId,string $date):?array
    {
        require_once __DIR__.'/MaterialLinearStock.php';
        $article=$this->currentArticle($supplierArticleId,$date);
        if($article===null||(int)$article['price_id']!==$priceId||!MaterialLinearStock::isMetre($article['unit']))return null;
        $q=$this->db->prepare('SELECT source_sha256,reviewed_rows_json FROM '.$this->table('brebo_material_import_reviews').' WHERE catalog_import_id=?');
        $q->execute([(int)$article['import_id']]);
        $receipt=$q->fetch(PDO::FETCH_ASSOC);
        if(!$receipt||!preg_match('/^[a-f0-9]{64}$/D',(string)$receipt['source_sha256']))return null;
        $rows=json_decode((string)$receipt['reviewed_rows_json'],true,512,JSON_THROW_ON_ERROR);
        if(!is_array($rows))throw new \DomainException('Ongeldige materiaalreview.');
        $matches=array_values(array_filter($rows,static fn(mixed $row):bool=>is_array($row)
            &&($row['article_code']??null)===$article['article_code']
            &&is_string($row['supplier']??null)&&mb_strtolower(trim($row['supplier']))===mb_strtolower(trim((string)$article['supplier']))
            &&($row['price_date']??null)===$article['valid_from']&&($row['currency']??null)==='EUR'
            &&MaterialLinearStock::isMetre($row['unit']??null)
            &&is_string($row['net_price']??null)&&preg_match('/^[0-9]{1,15}(?:\.[0-9]{1,4})?$/D',$row['net_price'])===1
            &&bccomp($row['net_price'],(string)$article['net_price'],4)===0));
        if(count($matches)!==1)return null;
        $stock=MaterialLinearStock::fromReviewedRow($matches[0]);
        if($stock===null)return null;
        return $stock+['supplier_article_id'=>$supplierArticleId,'price_id'=>$priceId,
            'supplier'=>(string)$article['supplier'],'article_code'=>(string)$article['article_code'],
            'description'=>(string)$article['description'],'source_price_date'=>(string)$article['valid_from'],
            'source_reference'=>'sales:price:'.$priceId,'length_source_ref'=>'office:material-import:'.$article['import_id'].':article:'.$supplierArticleId,
            'length_source_revision'=>(int)$article['import_id'],'source_sha256'=>$receipt['source_sha256'],
            'currency'=>'EUR','approved'=>true];
    }

    /** @return list<array<string,mixed>> One current EUR base price per supplier article. */
    public function search(string $search,?int $supplierId,string $date,int $page=0,bool $reviewedOnly=false,?string $quantity=null):array
    {
        $parsed=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if(!$parsed||$parsed->format('Y-m-d')!==$date)throw new \InvalidArgumentException('Invalid price date');
        $page=max(0,min(100000,$page));$search=mb_substr(trim($search),0,120);$threshold=self::threshold($quantity);$values=[$threshold,$date,$date,$threshold,$date,$date];
        $sql='SELECT sa.id AS supplier_article_id,s.name AS supplier,sa.supplier_article_no AS article_code,a.description,sa.use_unit AS unit,p.id AS price_id,p.net_price,p.currency,p.valid_from,p.valid_until,ci.id AS import_id,r.actor_id,r.reviewed_at
            FROM '.$this->table('brebo_supplier_article').' sa
            JOIN '.$this->table('brebo_supplier').' s ON s.id=sa.supplier_id
            JOIN '.$this->table('brebo_article').' a ON a.id=sa.article_id
            JOIN '.$this->table('brebo_article_price').' p ON p.supplier_article_id=sa.id
            JOIN '.$this->table('brebo_catalog_import').' ci ON ci.id=p.catalog_import_id
            LEFT JOIN '.$this->table('brebo_material_import_reviews').' r ON r.catalog_import_id=ci.id
            WHERE s.active=1 AND sa.active=1 AND a.active=1 AND ci.status=\'actief\'
              AND p.currency=\'EUR\' AND p.quantity_from<=? AND p.valid_from<=?
              AND (p.valid_until IS NULL OR p.valid_until=\'\' OR p.valid_until>=?)
              AND NOT EXISTS(SELECT 1 FROM '.$this->table('brebo_article_price').' newer
                JOIN '.$this->table('brebo_catalog_import').' ni ON ni.id=newer.catalog_import_id
                WHERE newer.supplier_article_id=sa.id AND newer.currency=p.currency AND newer.quantity_from<=?
                  AND ni.status=\'actief\' AND newer.valid_from<=?
                  AND (newer.valid_until IS NULL OR newer.valid_until=\'\' OR newer.valid_until>=?)
                  AND (newer.valid_from>p.valid_from OR(newer.valid_from=p.valid_from AND '.$this->pricePrecedence($quantity).')))';
        if($reviewedOnly)$sql.=' AND r.catalog_import_id IS NOT NULL AND p.net_price>0';
        if($supplierId!==null){$sql.=' AND sa.supplier_id=?';$values[]=$supplierId;}
        // LOCATE avoids wildcard interpretation of a literal article code or search term.
        if($search!==''){
            if($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$sql.=' AND (INSTR(a.description,?)>0 OR INSTR(sa.supplier_article_no,?)>0 OR INSTR(s.name,?)>0)';
            else $sql.=' AND (LOCATE(?,a.description)>0 OR LOCATE(?,sa.supplier_article_no)>0 OR LOCATE(?,s.name)>0)';
            array_push($values,$search,$search,$search);
        }
        $sql.=' ORDER BY s.name,sa.supplier_article_no,sa.id LIMIT 51 OFFSET '.($page*50);
        $q=$this->db->prepare($sql);$q->execute($values);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
}
