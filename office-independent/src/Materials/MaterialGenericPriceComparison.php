<?php
declare(strict_types=1);
namespace Brebo\Office\Materials;

use PDO;
use DomainException;
use InvalidArgumentException;

/** Read-only, source-bound comparison. A hypothetical normalized price is
 * never an approval, article mutation, invoice booking or publication. */
final class MaterialGenericPriceComparison
{
    private const MAX_ROWS=10000;
    private const MAX_ARTICLES=50000;
    private const MAX_PRICES=100000;

    public function __construct(private readonly PDO $db){}

    private function query(string $sql,array $args=[]):\PDOStatement
    {
        $q=$this->db->prepare($sql);$q->execute($args);return $q;
    }

    private static function unit(string $unit):string
    {
        return MaterialSalesPricePlan::unit(str_replace(['²','³','¹'],['2','3',''],trim($unit)));
    }

    private static function code(string $value):string
    {
        if(!preg_match('~^[A-Za-z0-9][A-Za-z0-9 ._+/:-]{0,127}$~D',$value))throw new DomainException('Artikelcode vereist exacte gecontroleerde koppeling.');
        return '#'.strtolower($value);
    }

    private static function text(array $row,string $field):string
    {
        $value=$row[$field]??'';
        if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||preg_match('/[\x00-\x1f\x7f]/',$value))throw new DomainException('Ongeldig bronveld: '.$field);
        return trim($value);
    }

    private function settings(array $options):array
    {
        $settings=[];
        foreach(['source_scope','price_date','currency','number_format','price_kind','default_price_quantity','default_discount','confirm_semantics','price_is_ex_vat']as$key){
            if(!is_string($options[$key]??null)||strlen($options[$key])>40)throw new DomainException('Bevestig alle vergelijkingsinstellingen.');
            $settings[$key]=trim($options[$key]);
        }
        if(!in_array($settings['source_scope'],['complete_catalogue','partial_catalogue','offer','invoice'],true)
            ||$settings['currency']!=='EUR'||!in_array($settings['number_format'],['auto','nl','international'],true)
            ||!in_array($settings['price_kind'],['gross_before_discount','net_after_discount'],true)
            ||$settings['confirm_semantics']!=='1'||$settings['price_is_ex_vat']!=='1')throw new DomainException('Bevestig brontype, EUR, prijsbasis en prijzen exclusief btw.');
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$settings['price_date']);
        if(!$date||$date->format('Y-m-d')!==$settings['price_date'])throw new DomainException('Geldige gecontroleerde prijsdatum vereist.');
        $normalizer=new MaterialImportRows();
        foreach(['default_price_quantity','default_discount']as$key){
            if($settings[$key]==='')continue;
            $value=$normalizer->decimal($settings[$key],$settings['number_format']);
            if(($key==='default_price_quantity'&&bccomp($value,'0',6)<=0)
                ||($key==='default_discount'&&(bccomp($value,'100',6)>=0||($settings['price_kind']==='net_after_discount'&&bccomp($value,'0',6)!==0))))throw new DomainException('Ongeldige bevestigde prijsbasis of korting.');
        }
        return $settings;
    }

    /** Shared input preparation; only an explicit guarded publisher may write. */
    public function approvedInput(array $row,array $supplier,array $settings):array
    {
        $code=self::text($row,'article_code');self::code($code);
        $sourceSupplier=self::text($row,'supplier');
        if($sourceSupplier!==''&&mb_strtolower($sourceSupplier)!==mb_strtolower($supplier['name']))
            throw new DomainException('Leverancier uit bron wijkt af van de bevestigde CRM-leverancier.');
        $currency=self::text($row,'currency');
        if($currency!==''&&$currency!=='EUR')throw new DomainException('Bronvaluta is niet EUR.');
        $date=self::text($row,'price_date');
        if($date!==''&&$date!==$settings['price_date'])throw new DomainException('Prijsdatum uit bron wijkt af van de vergelijkingsdatum.');
        $basis=array_key_exists('price_quantity',$row)?self::text($row,'price_quantity'):$settings['default_price_quantity'];
        // A declared net price already includes any listed discount. Never
        // deduct that discount twice. Gross-price sources need an explicit
        // discount value, including an explicit zero when not in the source.
        $discount=$settings['price_kind']==='net_after_discount'?'0':
            (array_key_exists('discount_percentage',$row)?self::text($row,'discount_percentage'):$settings['default_discount']);
        if($basis===''||$discount==='')throw new DomainException('Prijsbasis of korting ontbreekt. Bevestig de betekenis van ontbrekende bronvelden.');
        return [
            'supplier'=>$supplier['name'],'article_code'=>$code,'description'=>self::text($row,'description'),
            'unit'=>self::unit(self::text($row,'unit')),'price'=>self::text($row,'price'),
            'price_quantity'=>$basis,'discount_percentage'=>$discount,'source_price_unit'=>self::text($row,'source_price_unit'),
            'use_per_price_unit'=>self::text($row,'use_per_price_unit'),'currency'=>'EUR','price_date'=>$settings['price_date'],
            'number_format'=>$settings['number_format'],'price_is_ex_vat'=>true,'approved'=>true,
            'source_row'=>self::text($row,'source_row'),
        ];
    }

    private function normalize(array $row,array $supplier,array $settings):array
    {
        return (new MaterialImportRows())->approve($this->approvedInput($row,$supplier,$settings));
    }

    public function compare(string $actor,int $supplierId,array $proposal,array $options):array
    {
        $registry=new MaterialSupplierRegistry($this->db,$actor);
        $relation=$registry->relationForSupplier($supplierId);
        if($relation===null||$relation['status']!=='active'||(int)$relation['supplier_role']!==1)throw new DomainException('Kies een actieve gekoppelde CRM-leverancier.');
        (new OfficeMaterialAccess($this->db))->requireImport($actor);
        $supplier=$this->query('SELECT id,name FROM brebo_supplier WHERE id=? AND active=1',[$supplierId])->fetch(PDO::FETCH_ASSOC);
        if(!$supplier)throw new DomainException('Leverancier is niet actief.');
        $supplier['relation_id']=(int)$relation['id'];
        $source=$proposal['source']??null;
        if(!is_array($source)||($source['kind']??'')!=='mail_attachment_preview')throw new DomainException('Gebruik een gecontroleerd zakelijk mailvoorstel.');
        (new MaterialMailCatalogueSource($this->db))->verifyProposal($actor,$source);
        $settings=$this->settings($options);
        $input=$proposal['rows']??null;
        if(!is_array($input)||$input===[]||count($input)>self::MAX_ROWS)throw new DomainException('Geen volledige controleerbare selectie herkende regels.');
        $articles=$this->query('SELECT sa.id,sa.supplier_article_no,sa.use_unit,sa.active,a.description,a.base_unit,a.active AS article_active
            FROM brebo_supplier_article sa JOIN brebo_article a ON a.id=sa.article_id WHERE sa.supplier_id=? ORDER BY sa.id LIMIT '.(self::MAX_ARTICLES+1),[$supplierId])->fetchAll(PDO::FETCH_ASSOC);
        if(count($articles)>self::MAX_ARTICLES)throw new DomainException('Bestaande leveranciercatalogus vereist een grotere review.');
        $byCode=[];$ambiguous=[];
        foreach($articles as$a){
            $key='#'.strtolower((string)$a['supplier_article_no']);
            if(isset($byCode[$key]))$ambiguous[$key]=true;
            $byCode[$key]=$a;
        }
        // Same effective-date and base-price semantics as the existing
        // catalogue read model. Do not select an unreviewed older fallback.
        $prices=$this->query("SELECT p.id,p.supplier_article_id,p.valid_from,p.net_price,p.catalog_import_id,ci.standard,
                r.catalog_import_id AS reviewed
            FROM brebo_article_price p JOIN brebo_supplier_article sa ON sa.id=p.supplier_article_id
            JOIN brebo_catalog_import ci ON ci.id=p.catalog_import_id AND ci.status='actief'
            LEFT JOIN brebo_material_import_reviews r ON r.catalog_import_id=ci.id
            WHERE sa.supplier_id=? AND p.currency='EUR' AND p.quantity_from<=1 AND p.valid_from<=?
                AND (p.valid_until IS NULL OR p.valid_until='' OR p.valid_until>=?)
            ORDER BY p.supplier_article_id,p.valid_from DESC,p.id DESC LIMIT ".(self::MAX_PRICES+1),
            [$supplierId,$settings['price_date'],$settings['price_date']])->fetchAll(PDO::FETCH_ASSOC);
        if(count($prices)>self::MAX_PRICES)throw new DomainException('Bestaande prijshistorie vereist een grotere review.');
        $byPrice=[];foreach($prices as$p)$byPrice[$p['supplier_article_id']]??=$p;
        $occurrences=[];$present=[];
        foreach($input as$row){
            if(!is_array($row))continue;
            $code=is_string($row['article_code']??null)?trim($row['article_code']):'';
            if($code!==''){$key='#'.strtolower($code);$occurrences[$key]=($occurrences[$key]??0)+1;$present[$key]=true;}
        }
        $counts=['new'=>0,'up'=>0,'down'=>0,'unchanged'=>0,'no_previous_price'=>0,'metadata_changed'=>0,'blocked'=>0,'missing_from_source'=>0];
        $changes=[];$blocked=[];
        foreach($input as$row){
            $line=is_array($row)&&is_string($row['source_row']??null)?$row['source_row']:'';
            $code=is_array($row)&&is_string($row['article_code']??null)?trim($row['article_code']):'';
            try{
                if(!is_array($row))throw new DomainException('Ongeldige bronregel.');
                $key=self::code($code);
                if(($occurrences[$key]??0)!==1||isset($ambiguous[$key]))throw new DomainException('Dubbele of dubbelzinnige artikelidentiteit.');
                $normalized=$this->normalize($row,$supplier,$settings);$article=$byCode[$key]??null;$old=null;$changed=false;
                if($article!==null){
                    if(!hash_equals((string)$article['supplier_article_no'],$code)||(int)$article['active']!==1||(int)$article['article_active']!==1)
                        throw new DomainException('Bestaand artikel vereist identiteits- of statuscontrole.');
                    if(self::unit((string)$article['base_unit'])!==$normalized['unit']||self::unit((string)$article['use_unit'])!==$normalized['unit'])
                        throw new DomainException('Bestaande gebruikseenheid wijkt af.');
                    $old=$byPrice[$article['id']]??null;
                    if($old!==null&&($old['reviewed']===null||bccomp((string)$old['net_price'],'0',4)<=0))
                        throw new DomainException('Vorige actuele prijs vereist goedkeuring of controle.');
                    $changed=(string)$article['description']!==$normalized['description'];
                }
                $state=$article===null?'new':($old===null?'no_previous_price':match(bccomp($normalized['net_price'],(string)$old['net_price'],4)){1=>'up',-1=>'down',default=>'unchanged'});
                $counts[$state]++;if($changed)$counts['metadata_changed']++;
                $changes[]=['line'=>$line,'code'=>$code,'description'=>$normalized['description'],'unit'=>$normalized['unit'],
                    'old_price'=>$old['net_price']??null,'new_price'=>$normalized['net_price'],'old_price_id'=>$old===null?null:(int)$old['id'],
                    'old_date'=>$old['valid_from']??null,'old_source'=>$old['standard']??null,
                    'difference'=>$old===null?null:bcsub($normalized['net_price'],(string)$old['net_price'],4),
                    'source_price'=>$normalized['source_price'],'price_quantity'=>$normalized['price_quantity'],
                    'discount_applied'=>$normalized['discount_percentage'],'source_price_unit'=>$normalized['source_price_unit']??'',
                    'use_per_price_unit'=>$normalized['use_per_price_unit']??'','status'=>$state,'description_changed'=>$changed];
            }catch(DomainException|InvalidArgumentException $e){$blocked[]=['line'=>$line,'code'=>$code,'reason'=>$e->getMessage()];}
        }
        $counts['blocked']=count($blocked);$missing=[];
        // Only a positively confirmed complete source with no blocked rows or
        // unresolved worksheet selections may report absent article codes.
        $missingEvaluated=$settings['source_scope']==='complete_catalogue'&&$blocked===[]&&empty($proposal['unmapped_tables']);
        if($missingEvaluated)foreach($byCode as$key=>$a){
            if((int)$a['active']===1&&(int)$a['article_active']===1&&!isset($present[$key])){
                $counts['missing_from_source']++;if(count($missing)<50)$missing[]=$a['supplier_article_no'];
            }
        }
        $plan=['supplier'=>$supplier,'source'=>$source,'settings'=>$settings,'counts'=>$counts,'changes'=>$changes,'blocked'=>$blocked,
            'missing_evaluated'=>$missingEvaluated,'missing_sample'=>$missing,'row_count'=>count($input)];
        $plan['sha256']=hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        return $plan;
    }
}
