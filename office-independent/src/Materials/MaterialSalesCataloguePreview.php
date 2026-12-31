<?php
declare(strict_types=1);
namespace Brebo\Office\Materials;

use DomainException;
use XMLReader;
use SimpleXMLElement;
use Brebo\Office\Documents\OfficeCompressedSource;

/** Structural preview only. Source price units, dates and identifiers are not
 * normalized, guessed or published. The original remains the evidence.
 */
final class MaterialSalesCataloguePreview
{
    public const SALES_NAMESPACE='http://www.ketenstandaard.nl/artikelbericht/SALES/005';
    public const PAGE_SIZE=50;
    public const MAX_LINES=10000;
    public const MAX_PRICES=20000;

    public function read(string $xml,int $page=0,?\Closure $consume=null):array
    {
        if($xml===''||strlen($xml)>OfficeCompressedSource::MAX_BYTES||$page<0||$page>=200)throw new DomainException('Ongeldige of te grote XML-bron.');
        $previous=libxml_use_internal_errors(true);libxml_clear_errors();
        $reader=new XMLReader();$opened=false;
        $summary=['articles'=>0,'price_records'=>0,'net_prices'=>0,'gtin_records'=>0,'missing_identity'=>0,'duplicate_article_codes'=>0,'multiple_prices'=>0,'missing_net_price'=>0];
        $metadata=['supplier_name'=>[],'supplier_gln'=>[],'catalogue_number'=>[],'catalogue_start'=>[],'root'=>'','namespace'=>''];
        $rows=[];$seen=[];$lineDepth=null;$groupDepth=null;
        $scope=['groups'=>0,'suppliers'=>0,'ungrouped_articles'=>0,'foreign_articles'=>0,'supplier_name'=>[],'supplier_gln'=>[],
            'catalogue_number'=>[],'message_date'=>[],'start_date'=>[],'currency'=>[],'mutation_code'=>[],'price_change_indicator'=>[]];
        try{
            if(!$reader->XML($xml,null,LIBXML_NONET|LIBXML_COMPACT))throw new DomainException('Ongeldige XML-bron.');
            $opened=true;
            foreach([XMLReader::LOADDTD,XMLReader::SUBST_ENTITIES,XMLReader::VALIDATE]as$property)$reader->setParserProperty($property,false);
            while($reader->read()){
                if(in_array($reader->nodeType,[XMLReader::DOC_TYPE,XMLReader::ENTITY,XMLReader::ENTITY_REF,XMLReader::NOTATION],true)||$reader->depth>64)throw new DomainException('DTD, entiteiten of te diepe XML zijn niet toegestaan.');
                if($reader->nodeType===XMLReader::END_ELEMENT&&$lineDepth===$reader->depth)$lineDepth=null;
                if($reader->nodeType===XMLReader::END_ELEMENT&&$groupDepth===$reader->depth)$groupDepth=null;
                if($reader->nodeType!==XMLReader::ELEMENT)continue;
                if($reader->depth===0){$metadata['root']=$reader->localName;$metadata['namespace']=$reader->namespaceURI;}
                // For publication, only the documented SALES005 namespace and
                // one explicit root Grouping/Supplier scope qualify. Generic
                // structural previews remain available for other XML variants.
                if($reader->namespaceURI===self::SALES_NAMESPACE&&$lineDepth===null){
                    if($reader->depth===1&&$reader->localName==='Grouping'){
                        $scope['groups']++;
                        if(!$reader->isEmptyElement)$groupDepth=$reader->depth;
                    }
                    $headerTags=['PriceCatalogueNumber'=>'catalogue_number','MessageDate'=>'message_date','Currency'=>'currency',
                        'MutationCode'=>'mutation_code','PriceChangeIndicator'=>'price_change_indicator','StartDate'=>'start_date'];
                    if($reader->depth===1&&isset($headerTags[$reader->localName])){
                        $scope[$headerTags[$reader->localName]][]=$this->scalar($reader);
                    }elseif($groupDepth!==null&&$reader->depth===$groupDepth+1){
                        if($reader->localName==='StartDate')$scope['start_date'][]=$this->scalar($reader);
                        elseif($reader->localName==='Supplier'){
                            $scope['suppliers']++;
                            $supplier=$this->element($reader);$issues=[];
                            foreach(['supplier_name'=>'Name','supplier_gln'=>'GLN']as$key=>$tag){
                                $value=$this->exact($supplier,$tag,$issues);
                                if($value!==null)$scope[$key][]=$value;
                            }
                            if($issues!==[])throw new DomainException('Leverancier in SALES-groep is niet eenduidig.');
                        }
                    }
                }
                if($reader->localName==='TradeItemLine'){
                    if($groupDepth===null)$scope['ungrouped_articles']++;
                    if($reader->namespaceURI!==self::SALES_NAMESPACE)$scope['foreign_articles']++;
                    if($lineDepth!==null)throw new DomainException('Geneste SALES-artikelregel is niet toegestaan.');
                    if(!$reader->isEmptyElement)$lineDepth=$reader->depth;
                    if(++$summary['articles']>self::MAX_LINES)throw new DomainException('Meer dan 10.000 artikelregels; deze bron vraagt een grotere streaming-import.');
                    $line=$this->element($reader);
                    $code=$this->value($line,'TradeItemIdentification/SuppliersTradeItemId');
                    $description=$this->value($line,'MultiLanguageTradeItemDescription/TradeItemDescription/Description');
                    $gtins=$this->nodes($line,'TradeItemIdentification/GTIN');
                    $summary['gtin_records']+=count($gtins);
                    if($code===''||$description==='')$summary['missing_identity']++;
                    if($code!==''){
                        $key='#'.$code;
                        if(isset($seen[$key]))$summary['duplicate_article_codes']++;
                        $seen[$key]=true;
                    }
                    $prices=$this->nodes($line,'PriceInformation');
                    $summary['price_records']+=count($prices);
                    if($summary['price_records']>self::MAX_PRICES)throw new DomainException('Meer dan 20.000 prijsregels; grotere streaming-import vereist.');
                    if(count($prices)>1)$summary['multiple_prices']++;
                    if($prices===[])$summary['missing_net_price']++;
                    foreach($prices as$price){
                        $net=$this->nodes($price,'NetPrice');$summary['net_prices']+=count($net);
                        if(count($net)!==1||trim((string)$net[0])==='')$summary['missing_net_price']++;
                    }
                    $index=$summary['articles'];
                    if($consume!==null)$consume($this->structured($line,$prices,$index));
                    if($index>$page*self::PAGE_SIZE&&$index<=($page+1)*self::PAGE_SIZE){
                        $raw=[];$truncated=false;$this->leaves(dom_import_simplexml($line),'',$raw,$truncated);
                        $rows[]=['line'=>$index,'code'=>$code,'description'=>$description,'gtin'=>$this->value($line,'TradeItemIdentification/GTIN'),
                            'order_unit'=>$this->value($line,'OrderConditions/OrderUoM'),'use_unit'=>$this->value($line,'UseUnitInformation/UseUnitUoM'),
                            'conversion'=>$this->value($line,'OrderConditions/PriceToOrderUnitFactor'),
                            'minimum_order'=>$this->value($line,'OrderConditions/MinimumOrderQuantity'),
                            'product_group'=>$this->value($line,'TradeItemGrouping/BuyingGroup'),
                            'price_count'=>count($prices),'net_price'=>count($prices)===1?$this->value($prices[0],'NetPrice'):'',
                            'price_date'=>count($prices)===1?$this->value($prices[0],'StartDatePriceInformation'):'',
                            'raw_fields'=>$raw,'raw_truncated'=>$truncated];
                    }
                }elseif($lineDepth===null){
                    if($reader->localName==='Supplier'){
                        $supplier=$this->element($reader);
                        foreach(['supplier_name'=>'Name','supplier_gln'=>'GLN']as$key=>$tag)$this->addMetadata($metadata[$key],$this->value($supplier,$tag));
                    }elseif(in_array($reader->localName,['PriceCatalogueNumber','StartDate'],true)){
                        $this->addMetadata($metadata[$reader->localName==='StartDate'?'catalogue_start':'catalogue_number'],trim($reader->readString()));
                    }
                }
            }
            foreach(libxml_get_errors()as$error)if($error->level>=LIBXML_ERR_ERROR)throw new DomainException('XML-bron is niet volledig of ongeldig.');
            if($summary['articles']===0)throw new DomainException('Geen SALES-artikelregels aangetroffen; andere XML vraagt een eigen veldkoppeling.');
            if($page*self::PAGE_SIZE >= $summary['articles'])throw new DomainException('Deze cataloguspagina bestaat niet.');
            $issues=[];
            if(count($metadata['supplier_name'])!==1)$issues[]='Leveranciersnaam ontbreekt of is niet eenduidig.';
            if(count($metadata['supplier_gln'])!==1)$issues[]='GLN ontbreekt of is niet eenduidig; bevestig leverancier via CRM.';
            if(count($metadata['catalogue_start'])!==1)$issues[]='Catalogusdatum ontbreekt of is niet eenduidig.';
            if($summary['missing_identity']>0||$summary['duplicate_article_codes']>0)$issues[]='Ontbrekende of dubbele artikelidentiteiten beoordelen.';
            if($summary['missing_net_price']>0||$summary['multiple_prices']>0)$issues[]='Ontbrekende nettoprijzen of meerdere prijsregels beoordelen.';
            return ['summary'=>$summary,'metadata'=>$metadata,'scope'=>$scope,'issues'=>$issues,'rows'=>$rows,'page'=>$page,'page_size'=>self::PAGE_SIZE,'xml_sha256'=>hash('sha256',$xml)];
        }finally{if($opened)$reader->close();libxml_clear_errors();libxml_use_internal_errors($previous);}
    }

    /** Values for a price plan are read from exact XML paths, never the truncated screen. */
    private function structured(SimpleXMLElement $line,array $prices,int $index):array
    {
        $fields=[
            'code'=>'TradeItemIdentification/SuppliersTradeItemId',
            'description'=>'MultiLanguageTradeItemDescription/TradeItemDescription/Description',
            'gtin'=>'TradeItemIdentification/GTIN',
            'order_unit'=>'OrderConditions/OrderUoM',
            'factor_a'=>'OrderConditions/PriceToOrderUnitFactor',
            'minimum_order'=>'OrderConditions/MinimumOrderQuantity',
            'use_unit'=>'UseUnitInformation/UseUnitUoM',
            'factor_b'=>'UseUnitInformation/QuantityOfUseUnits',
            'product_group'=>'TradeItemGrouping/BuyingGroup',
            'vat_rate'=>'VATInformation/VATPercentage',
            'product_url'=>'Attachment/URLInformation/URL',
        ];
        $row=['line'=>$index,'issues'=>[],'prices'=>[]];
        foreach($fields as$key=>$path)$row[$key]=$this->exact($line,$path,$row['issues']);
        foreach($prices as$p){
            $price=[];
            foreach([
                'net'=>'NetPrice','gross'=>'GrossPrice','basis'=>'NumberOfUnitsInPriceBasis',
                'price_unit'=>'PriceBasisUoM','currency'=>'Currency',
                'from'=>'StartDatePriceInformation','until'=>'EndDatePriceInformation',
                'minimum_quantity'=>'MinimumQuantity','on_request'=>'PriceOnRequestIndicator',
            ]as$key=>$path)$price[$key]=$this->exact($p,$path,$row['issues']);
            if($p->xpath('./*[namespace-uri()!=namespace-uri(..)]')){
                $row['issues'][]='Prijsveld met afwijkende XML-naamruimte.';
            }
            $bases=$this->nodes($p,'PriceBase');
            if($bases!==[]){
                if(count($bases)!==1||$this->nodes($p,'NumberOfUnitsInPriceBasis')!==[]||$this->nodes($p,'PriceBasisUoM')!==[]){
                    $row['issues'][]='Dubbele of gemengde prijsbasis.';
                }else{
                    $base=$bases[0];
                    $price['basis']=$this->exact($base,'NumberOfUnitsInPriceBasis',$row['issues']);
                    $price['price_unit']=$this->exact($base,'PriceBasisUoM',$row['issues']);
                    if($price['basis']===null||$price['price_unit']===null||trim((string)$base)!==''
                        ||count($base->xpath('./*')?:[])!==2||($base->xpath('.//@*')?:[])!==[]){
                        $row['issues'][]='Onvolledige of afwijkende prijsbasis.';
                    }
                }
            }
            $row['prices'][]=$price;
        }
        // Unrecognized price-level fields are retained in the original and make
        // this conservative automatic plan ineligible, not silently discarded.
        foreach($prices as$p)foreach($p->xpath('./*')?:[]as$child){
            if(!in_array($child->getName(),['NetPrice','GrossPrice','PriceBase','NumberOfUnitsInPriceBasis','PriceBasisUoM','Currency',
                'StartDatePriceInformation','EndDatePriceInformation','MinimumQuantity','PriceOnRequestIndicator'],true)){
                $row['issues'][]='Aanvullend prijsveld: '.mb_strcut($child->getName(),0,80,'UTF-8');
            }
        }
        $row['issues']=array_values(array_unique($row['issues']));
        return $row;
    }

    private function scalar(XMLReader $reader):string
    {
        $element=$this->element($reader);
        if(($element->xpath('./*')?:[])!==[])throw new DomainException('Ongeldig catalogusheaderveld.');
        $value=trim((string)$element);
        if(strlen($value)>2048)throw new DomainException('Catalogusheaderveld is te lang.');
        return $value;
    }

    private function exact(SimpleXMLElement $node,string $path,array &$issues):?string
    {
        $values=$this->nodes($node,$path);
        if(count($values)>1){$issues[]='Meervoudig veld: '.$path;return null;}
        if($values===[])return null;
        if(($values[0]->xpath('./*')?:[])!==[]){$issues[]='Geen enkelvoudig bronveld: '.$path;return null;}
        $value=trim((string)$values[0]);
        if(strlen($value)>2048){$issues[]='Veld te lang: '.$path;return null;}
        return $value===''?null:$value;
    }

    private function element(XMLReader $reader):SimpleXMLElement
    {
        $raw=$reader->readOuterXml();
        if($raw===''||strlen($raw)>262144)throw new DomainException('XML-deel is leeg of groter dan 256 KiB.');
        $node=simplexml_load_string($raw,SimpleXMLElement::class,LIBXML_NONET);
        if($node===false)throw new DomainException('Ongeldige XML-artikelregel.');
        return $node;
    }
    private function nodes(SimpleXMLElement $node,string $path):array
    {
        return $node->xpath('./'.implode('/',array_map(static fn(string $tag):string=>'*[local-name()="'.$tag.'" and namespace-uri()=namespace-uri(..)]',explode('/',$path))))?:[];
    }
    private function value(SimpleXMLElement $node,string $path):string
    {
        $values=$this->nodes($node,$path);
        return count($values)===1?mb_strcut(trim((string)$values[0]),0,1024,'UTF-8'):'';
    }
    private function addMetadata(array &$values,string $value):void
    {
        $value=mb_strcut($value,0,1024,'UTF-8');
        if($value!==''&&!in_array($value,$values,true)){
            if(count($values)>=20)throw new DomainException('Te veel verschillende catalogusidentiteiten.');
            $values[]=$value;
        }
    }
    private function leaves(\DOMElement $node,string $path,array &$fields,bool &$truncated):void
    {
        if(count($fields)>=200){$truncated=true;return;}
        $path=$path===''?$node->localName:$path.'/'.$node->localName;
        $hasChildren=false;
        foreach($node->childNodes as$child)if($child instanceof \DOMElement){$hasChildren=true;$this->leaves($child,$path,$fields,$truncated);}
        if(!$hasChildren&&count($fields)<200){
            $text=trim($node->textContent);if(strlen($text)>1024)$truncated=true;
            $fields[]=['path'=>$path,'value'=>mb_strcut($text,0,1024,'UTF-8')];
        }
    }
}
