<?php
declare(strict_types=1);
namespace Brebo\Office\Materials;

/** Publishes only explicitly reviewed rows, preserving supplier identities and old prices. */
final class MaterialCatalogPublisher
{
    public function __construct(private readonly MaterialCatalogStore $store,private readonly MaterialImportRows $normalizer,private readonly \Closure $canImport){}

    /** Optional source-specific guard runs inside the existing supplier-locked
     * transaction, before writes. It may return only an already-imported
     * result for a proven idempotent replay. */
    public function publish(string $actorId,int $supplierId,array $source,array $input,int $now,?\Closure $guard=null):array
    {
        if(($this->canImport)($actorId)!==true)throw new \DomainException('Geen materiaalimportrecht.');
        if($actorId===''||strlen($actorId)>128||$supplierId<1||$now<1)throw new \InvalidArgumentException('Ongeldige materiaalreviewcontext.');
        if(!preg_match('/^[a-f0-9]{64}$/D',(string)($source['sha256']??''))||!is_string($source['reference']??null)||$source['reference']===''||strlen($source['reference'])>255)throw new \InvalidArgumentException('Gecontroleerde bronreferentie ontbreekt.');
        if($input===[]||count($input)>10000)throw new \InvalidArgumentException('Geen geldige materiaalselectie.');
        $rows=[];$keys=[];$retired=[];$incoming=[];
        foreach($input as$row){
            if(!is_array($row))throw new \InvalidArgumentException('Ongeldige materiaalregel.');
            if(($row['approved']??false)!==true)continue;
            $normalized=$this->normalizer->approve($row);
            $code=mb_strtolower($normalized['article_code']);
            $incoming[$code]=true;
            $old=trim((string)($row['replaces_code']??''));
            if($old!==''){
                $oldKey=mb_strtolower($old);
                if(isset($retired[$oldKey])||mb_strlen($old)>128||$normalized['currency']!=='EUR')throw new \DomainException('Controleer oude artikelcode, dubbele opvolger en valuta.');
                $retired[$oldKey]=true;
                $normalized['replaces_code']=$old;
            }
            $key=$normalized['article_code'].'|'.$normalized['price_date'].'|'.$normalized['currency'];
            if(isset($keys[$key]))throw new \DomainException('Dubbele artikelcode met dezelfde prijsdatum in de selectie.');
            $keys[$key]=true;$rows[]=$normalized;
        }
        if($retired&&count(array_unique(array_column($rows,'price_date')))!==1)throw new \DomainException('Gebruik één ingangsdatum per vervangingslijst.');
        if(array_intersect_key($retired,$incoming))throw new \DomainException('Een vervallen artikel mag niet ook in de selectie staan.');
        if($rows===[])throw new \DomainException('Selecteer en controleer minimaal één materiaalregel.');
        usort($rows,static fn(array $a,array $b):int=>[$a['article_code'],$a['price_date'],$a['currency']]<=>[$b['article_code'],$b['price_date'],$b['currency']]);
        $hash=hash('sha256',json_encode([$supplierId,$source['sha256'],$source['reference'],$rows],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        return $this->store->transaction(function()use($actorId,$supplierId,$source,$rows,$hash,$now,$guard):array{
            $supplier=$this->store->lockSupplier($supplierId);
            if(($supplier['active']??0)!=1)throw new \DomainException('Leverancier is niet actief.');
            foreach($rows as$row)if(mb_strtolower(trim((string)$supplier['name']))!==mb_strtolower($row['supplier']))throw new \DomainException('Herkende leverancier wijkt af van de gekozen leverancier. Controleer de koppeling.');
            if($guard!==null){
                $replay=$guard($supplier,$rows);
                if($replay!==null){
                    if(!is_array($replay)||($replay['status']??null)!=='already_imported'||!is_int($replay['import_id']??null)||$replay['import_id']<1||!is_int($replay['records']??null)||$replay['records']<1)
                        throw new \LogicException('Ongeldige brongebonden publicatiecontrole.');
                    return $replay;
                }
            }
            $existing=$this->store->importByHash($hash);
            if($existing!==null)return ['status'=>'already_imported','import_id'=>(int)$existing['id'],'records'=>(int)$existing['record_count']];
            $importId=$this->store->createImport($supplierId,$hash,$source,$rows,$now);$created=0;
            foreach($rows as$index=>$row){
                $article=$this->store->supplierArticle($supplierId,$row['article_code']);
                if(isset($row['replaces_code'])){
                    $previous=$this->store->supplierArticle($supplierId,$row['replaces_code']);
                    if(!$this->store instanceof PdoMaterialCatalogStore||!$previous||$article!==null||$this->unit($previous['base_unit'])!==$this->unit($row['unit']))throw new \DomainException('Kies een bestaande oude code en een nieuwe opvolger met dezelfde gebruikseenheid bij deze leverancier.');
                    $rows[$index]['closed_offer']=$this->store->endOffer((int)$previous['supplier_article_id'],$row['price_date']);
                }
                if($article!==null){
                    if($this->unit((string)$article['base_unit'])!==$this->unit($row['unit']))throw new \DomainException('Artikel '.$row['article_code'].' heeft een andere bestaande gebruikseenheid. Controleer de omrekening.');
                    $supplierArticleId=(int)$article['supplier_article_id'];
                }else{
                    $code='MAT-'.substr(hash('sha256',$supplierId."\0".$row['article_code']),0,40);
                    $articleId=$this->store->createArticle($code,$row,$now);
                    $supplierArticleId=$this->store->createSupplierArticle($articleId,$supplierId,$row);$created++;
                }
                $this->store->createPrice($supplierArticleId,$importId,$row);
            }
            $this->store->recordReview($importId,$actorId,$source,$rows,$now);
            return ['status'=>'completed','import_id'=>$importId,'records'=>count($rows),'articles_created'=>$created];
        });
    }

    private function unit(string $unit):string
    {
        return match(mb_strtolower(trim($unit))){'pce','pcs','stuk','stuks','st'=>'st','mtr','m1','m¹','m'=>'m','m2','m²'=>'m2','m3','m³'=>'m3',default=>mb_strtolower(trim($unit))};
    }
}
