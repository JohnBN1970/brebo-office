<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation {
    final class OfficeCalcDraftMaterialSource {
        public array $calls=[];
        public function choose(string $actor,int $supplierArticle,int $priceId,string $date):array {
            $this->calls[]=[$actor,$supplierArticle,$priceId,$date];
            if($priceId===999)throw new \DomainException('Price is not approved or valid');
            return ['unit'=>$supplierArticle===21?'m':'st',
                'unit_price'=>$supplierArticle===21?'2.5000':'0.4000',
                'source_reference'=>'sales:price:'.(string)$priceId];
        }
    }
}
namespace {
    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcRecipeCatalogPriceBridge.php';
    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcWindowMaterialTakeoff.php';
    $source=new \Brebo\Office\Calculation\OfficeCalcDraftMaterialSource();
    $bridge=new \Brebo\Office\Calculation\OfficeCalcRecipeCatalogPriceBridge($source);
    $type=['code'=>'T','discipline'=>'kozijnen','width_m'=>'1.2','height_m'=>'1.5'];
    $recipe=[
        ['code'=>'BAND','basis'=>'perimeter_m','unit'=>'m','per_basis'=>'1','loss_pct'=>'10','package_size'=>'10'],
        ['code'=>'SCREW','basis'=>'item','unit'=>'st','per_basis'=>'8','loss_pct'=>'0','package_size'=>'100']
    ];
    $selections=['BAND'=>['supplier_article_id'=>21,'price_id'=>101],
        'SCREW'=>['supplier_article_id'=>22,'price_id'=>102]];
    $takeoff=static fn(int $count):array=>
        \Brebo\Office\Calculation\OfficeCalcWindowMaterialTakeoff::preview(
            $type,[['housing_type_id'=>1,'homes'=>$count,'items_per_home'=>1]],$recipe)['lines'];
    $base=$bridge->preview('7','2026-12-09',$takeoff(16),$selections);
    $changed=$bridge->preview('7','2026-12-09',$takeoff(17),$selections);
    if($base['purchase_cost_cents']!==33000 || $changed['purchase_cost_cents']!==35500)
        throw new \RuntimeException('Supplier catalog consumption-unit cost mismatch');
    if($base['lines'][0]['source_reference']!=='sales:price:101'
       ||$base['lines'][1]['source_reference']!=='sales:price:102')
        throw new \RuntimeException('Price provenance lost');
    if(count($source->calls)!==4 || $source->calls[0]!==['7',21,101,'2026-12-09'])
        throw new \RuntimeException('Catalog lookup not performed with actor and date');
    $reject=static function(callable $run,string $label):void{
        try{$run();}catch(\DomainException){return;}
        throw new \RuntimeException('Expected rejection: '.$label);
    };
    $missing=$selections;unset($missing['BAND']);
    $reject(static fn()=>$bridge->preview('7','2026-12-09',$takeoff(16),$missing),'missing supplier selection');
    $wrong=$selections;$wrong['BAND']['supplier_article_id']=22;
    $reject(static fn()=>$bridge->preview('7','2026-12-09',$takeoff(16),$wrong),'unit mismatch');
    $invalid=$selections;$invalid['BAND']['price_id']=999;
    $reject(static fn()=>$bridge->preview('7','2026-12-09',$takeoff(16),$invalid),'invalid supplier price');
    echo "OFFICE_CALC_CATALOG_PRICE_BRIDGE=PASS\n";
}
