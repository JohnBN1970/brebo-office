<?php
declare(strict_types=1);
foreach(['MaterialImportRows','MaterialSourceReader','MaterialCatalogStore','MaterialCatalogPublisher','PdoMaterialCatalogStore','OfficeMaterialAccess','MaterialInvoiceSource']as$class)require_once __DIR__.'/../src/Materials/'.$class.'.php';
require_once __DIR__.'/../src/Finance/OfficeFinanceAccess.php';
use Brebo\Office\Materials\{MaterialImportRows,MaterialCatalogPublisher,PdoMaterialCatalogStore,MaterialInvoiceSource,OfficeMaterialAccess};
function catalogueExpect(bool $yes,string $message):void{if(!$yes)throw new RuntimeException($message);}
function catalogueReject(callable $fn):void{try{$fn();}catch(DomainException|OutOfBoundsException|PDOException){return;}throw new RuntimeException('Expected rejection');}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE brebo_supplier(id INTEGER PRIMARY KEY,name TEXT,active INTEGER);
 CREATE TABLE brebo_article(id INTEGER PRIMARY KEY AUTOINCREMENT,code TEXT UNIQUE,description TEXT,search_text TEXT,base_unit TEXT,cost_category TEXT,active INTEGER,created INTEGER,changed INTEGER);
 CREATE TABLE brebo_supplier_article(id INTEGER PRIMARY KEY AUTOINCREMENT,article_id INTEGER,supplier_id INTEGER,supplier_article_no TEXT,order_unit TEXT,use_unit TEXT,conversion_factor TEXT,minimum_order TEXT,active INTEGER,UNIQUE(supplier_id,supplier_article_no));
 CREATE TABLE brebo_catalog_import(id INTEGER PRIMARY KEY AUTOINCREMENT,supplier_id INTEGER,standard TEXT,source_name TEXT,source_hash TEXT UNIQUE,price_date TEXT,status TEXT,record_count INTEGER,created INTEGER);
 CREATE TABLE brebo_article_price(id INTEGER PRIMARY KEY AUTOINCREMENT,supplier_article_id INTEGER,catalog_import_id INTEGER,valid_from TEXT,valid_until TEXT,quantity_from TEXT,net_price TEXT,currency TEXT);
 CREATE TABLE brebo_material_import_reviews(id INTEGER PRIMARY KEY AUTOINCREMENT,catalog_import_id INTEGER UNIQUE,actor_id TEXT,source_sha256 TEXT,source_reference TEXT,source_json TEXT,reviewed_rows_json TEXT,reviewed_at INTEGER);
 INSERT INTO brebo_supplier VALUES(1,"Leverancier A",1),(2,"Leverancier B",1);
 CREATE TABLE office_operator_accounts(id TEXT PRIMARY KEY,active INTEGER);
 CREATE TABLE office_module_permissions(operator_id TEXT,module TEXT,permission TEXT);
 CREATE TABLE office_projects(id INTEGER PRIMARY KEY,title TEXT);
 CREATE TABLE office_project_memberships(operator_id TEXT,project_id INTEGER,permission TEXT);
 INSERT INTO office_operator_accounts VALUES("alice",1),("bob",1),("inactive",0);
 INSERT INTO office_projects VALUES(1,"Project A"),(2,"Project B");
 INSERT INTO office_project_memberships VALUES("alice",1,"read"),("bob",2,"read");
 INSERT INTO office_module_permissions VALUES("alice","materials","read"),("alice","materials","import"),("alice","finance","read"),("bob","finance","read"),("inactive","materials","read"),("inactive","materials","import");
 CREATE TABLE office_finance_invoices(id INTEGER PRIMARY KEY,supplier_id TEXT,supplier_name TEXT,invoice_number TEXT,invoice_date TEXT,currency TEXT,status TEXT,updated_at TEXT);
 CREATE TABLE office_finance_invoice_lines(id INTEGER PRIMARY KEY,invoice_id INTEGER,line_number INTEGER,description TEXT,quantity TEXT,unit TEXT,unit_price TEXT,net_amount TEXT,office_project_id INTEGER);
 INSERT INTO office_finance_invoices VALUES(1,"source-supplier-99","Leverancier A","F-001","2026-11-13","EUR","approved","2026-11-13T10:00:00");
 INSERT INTO office_finance_invoice_lines VALUES(11,1,1,"Schroeven","100","st","0.50","45.00",1);');
$access=new OfficeMaterialAccess($db);$access->requireImport('alice');catalogueReject(fn()=>$access->requireImport('bob'));catalogueReject(fn()=>$access->requireImport('inactive'));
$invoiceSource=new MaterialInvoiceSource($db);$invoice=$invoiceSource->read('alice',1,[11]);catalogueExpect($invoice['rows'][0]['price']==='0.450000','actual net invoice price after discount');catalogueExpect($invoice['rows'][0]['article_code']==='','never guess absent invoice article code');catalogueReject(fn()=>$invoiceSource->read('bob',1));
$invoiceSource->verify('alice',$invoice['source']);$db->exec('UPDATE office_finance_invoice_lines SET net_amount="46.00" WHERE id=11');catalogueReject(fn()=>$invoiceSource->verify('alice',$invoice['source']));
$publisher=new MaterialCatalogPublisher(new PdoMaterialCatalogStore($db),new MaterialImportRows(),static fn(string $actor):bool=>$access->allows($actor,'read')&&$access->allows($actor,'import'));
$row=$invoice['rows'][0];$row['article_code']='000123';$row['approved']=true;
$source=['sha256'=>str_repeat('a',64),'reference'=>'office:document:123'];
$first=$publisher->publish('alice',1,$source,[$row],1000);catalogueExpect($first['status']==='completed','publish');catalogueExpect($first['articles_created']===1,'new material');
$again=$publisher->publish('alice',1,$source,[$row],1001);catalogueExpect($again['status']==='already_imported','safe retry');catalogueExpect((int)$db->query('SELECT COUNT(*) FROM brebo_article_price')->fetchColumn()===1,'no duplicate price');
$db->exec("INSERT INTO office_module_permissions VALUES('bob','materials','read'),('bob','materials','import')");
$new=array_replace($row,['price'=>'0.55']);$publisher->publish('bob',1,['sha256'=>str_repeat('b',64),'reference'=>'office:document:124'],[$new],1002);catalogueExpect((int)$db->query('SELECT COUNT(*) FROM brebo_article')->fetchColumn()===1,'existing supplier article reused');catalogueExpect((int)$db->query('SELECT COUNT(*) FROM brebo_article_price')->fetchColumn()===2,'price history retained');
$other=array_replace($row,['supplier'=>'Leverancier B']);$publisher->publish('alice',2,$source,[$other],1003);catalogueExpect((int)$db->query('SELECT COUNT(*) FROM brebo_article')->fetchColumn()===2,'same code other supplier stays distinct');
$lengths=$publisher->publish('alice',1,$source,[
    array_replace($row,['article_code'=>'L4000','unit'=>'m','price'=>'20','price_quantity'=>'1','source_price_unit'=>'handelslengte','use_per_price_unit'=>'4','stock_profile_key'=>'wood-44x69','stock_length_mm'=>'4000','stock_pack_size'=>'1','stock_price_basis'=>'handelslengte']),
    array_replace($row,['article_code'=>'L5000','unit'=>'m','price'=>'44','price_quantity'=>'2','source_price_unit'=>'handelslengte','use_per_price_unit'=>'5','stock_profile_key'=>'wood-44x69','stock_length_mm'=>'5000','stock_pack_size'=>'1','stock_price_basis'=>'handelslengte']),
],1004);
$prices=$db->query("SELECT sa.supplier_article_no,p.net_price FROM brebo_article_price p JOIN brebo_supplier_article sa ON sa.id=p.supplier_article_id WHERE sa.supplier_article_no LIKE 'L%' ORDER BY sa.supplier_article_no")->fetchAll(PDO::FETCH_KEY_PAIR);
catalogueExpect($prices===['L4000'=>'5.0000','L5000'=>'4.4000'],'normalize each supplier variant per metre');
$q=$db->prepare('SELECT reviewed_rows_json FROM brebo_material_import_reviews WHERE catalog_import_id=?');
$q->execute([$lengths['import_id']]);
$reviewed=json_decode($q->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
$q->closeCursor();
catalogueExpect($reviewed[1]['source_price']==='44.000000'&&$reviewed[1]['price_basis_use_quantity']==='10.000000000000'&&$reviewed[1]['source_price_unit']==='handelslengte','preserve price basis and conversion in existing review');
catalogueReject(fn()=>$publisher->publish('alice',1,$source,[array_replace($row,['source_price_unit'=>'doos'])],1004));
require_once __DIR__.'/../src/Materials/MaterialCatalogReadModel.php';
require_once __DIR__.'/../src/Calculation/OfficeCalcDraftMaterialSource.php';
$read=new \Brebo\Office\Materials\MaterialCatalogReadModel($db);
$ids=$db->query("SELECT sa.supplier_article_no,sa.id,p.id AS price_id FROM brebo_supplier_article sa JOIN brebo_article_price p ON p.supplier_article_id=sa.id WHERE sa.supplier_article_no LIKE 'L%' ORDER BY sa.supplier_article_no")->fetchAll(PDO::FETCH_ASSOC);
$sourceAdapter=new \Brebo\Office\Calculation\OfficeCalcDraftMaterialSource($read,$access);
$v1=$sourceAdapter->chooseLinearStock('alice',(int)$ids[0]['id'],(int)$ids[0]['price_id'],'2026-12-12');
$v2=$sourceAdapter->chooseLinearStock('alice',(int)$ids[1]['id'],(int)$ids[1]['price_id'],'2026-12-12');
catalogueExpect($v1['stock_length_mm']===4000&&$v1['unit_price']==='20.0000'&&$v2['stock_length_mm']===5000&&$v2['unit_price']==='22.0000'&&$v1['profile_key']===$v2['profile_key'],'exact reviewed stock prices, not rounded price per metre');
catalogueExpect($v1['length_source_revision']===$lengths['import_id']&&$v1['source_sha256']===str_repeat('a',64),'original receipt provenance');
catalogueExpect($read->currentLinearStock((int)$ids[0]['id'],(int)$ids[1]['price_id'],'2026-12-12')===null,'foreign price ID cannot select stock');
catalogueReject(fn()=>$sourceAdapter->chooseLinearStock('inactive',(int)$ids[0]['id'],(int)$ids[0]['price_id'],'2026-12-12'));
$variant=array_replace($row,['article_code'=>'L6000','unit'=>'m','price'=>'36','price_quantity'=>'1','source_price_unit'=>'verpakking','use_per_price_unit'=>'12','stock_profile_key'=>'wood-44x69','stock_length_mm'=>'6000','stock_pack_size'=>'2','stock_price_basis'=>'verpakking']);
$stockRow=(new MaterialImportRows())->approve($variant);
catalogueExpect($stockRow['linear_stock']['pack_size']===2&&$stockRow['linear_stock']['unit_price']==='36.0000'&&$stockRow['net_price']==='3.0000','package price and conversion');
catalogueReject(fn()=>(new MaterialImportRows())->approve(array_replace($variant,['stock_length_mm'=>'5000'])));
catalogueReject(fn()=>(new MaterialImportRows())->approve(array_replace($variant,['stock_pack_size'=>''])));
catalogueReject(fn()=>(new MaterialImportRows())->approve(array_replace($variant,['price'=>'10','price_quantity'=>'3'])));
$old=$read->currentLinearStock((int)$ids[0]['id'],(int)$ids[0]['price_id'],'2026-12-12');
$publisher->publish('alice',1,$source,[array_replace($row,['article_code'=>'L4000','unit'=>'m','price'=>'21','price_date'=>'2026-12-11','price_quantity'=>'1','source_price_unit'=>'handelslengte','use_per_price_unit'=>'4'])],1005);
catalogueExpect($read->currentLinearStock((int)$ids[0]['id'],(int)$ids[0]['price_id'],'2026-12-12')===null&&$old['unit_price']==='20.0000','superseded selection rejected; captured revision unchanged');
// The existing generic price/profile path must not acquire an unsupported
// mapping merely because a supplier file also contains technical columns.
$technicalCsv="Artikelcode;Omschrijving;Prijs;Eenheid;Profielcode;Handelslengte mm;Stuks per verpakking;Zaagprijsbasis\nL4000;Fictief profiel;18;m;wood-44x69;4000;1;handelslengte";
$generic=(new \Brebo\Office\Materials\MaterialSourceReader())->read('fixture.csv','text/csv',$technicalCsv);
$manual=(new \Brebo\Office\Materials\MaterialSourceReader(null,true))->read('fixture.csv','text/csv',$technicalCsv);
catalogueExpect(count($generic['rows'])===1&&count($manual['rows'])===1,'both source review modes retain the material row');
foreach(['stock_profile_key','stock_length_mm','stock_pack_size','stock_price_basis'] as $field){
    catalogueExpect(!array_key_exists($field,$generic['mapping'])&&!array_key_exists($field,$generic['rows'][0]),'generic recognition retains its original field contract');
    catalogueExpect(array_key_exists($field,$manual['mapping'])&&array_key_exists($field,$manual['rows'][0]),'explicit technical review recognizes stock columns');
}
catalogueExpect($manual['rows'][0]['stock_length_mm']==='4000'&&$manual['rows'][0]['approved']===false,'recognized geometry is not approval');
$rejected=false;
try{(new MaterialImportRows())->proposeTable([['4000']],['stock_length_mm'=>0]);}catch(InvalidArgumentException){$rejected=true;}
catalogueExpect($rejected,'generic mapping rejects unsupported technical fields');
$explicit=(new MaterialImportRows(true))->proposeTable([['4000']],['stock_length_mm'=>0]);
catalogueExpect($explicit['rows'][0]['stock_length_mm']==='4000'&&$explicit['rows'][0]['approved']===false,'technical mapping requires explicit opt-in and remains unapproved');
echo "MATERIAL_LINEAR_STOCK_REVIEW=PASS\n";
$replacement=array_replace($row,['article_code'=>'NEW-123','replaces_code'=>'000123','price_date'=>'2026-12-30','price'=>'0.67']);
$pricesBefore=$db->query('SELECT id,net_price FROM brebo_article_price ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
catalogueReject(fn()=>$publisher->publish('alice',1,$source,[$replacement,$row],1100));
catalogueReject(fn()=>$publisher->publish('alice',1,$source,[array_replace($replacement,['unit'=>'kg'])],1100));
require_once __DIR__.'/../src/Materials/MaterialCatalogReadModel.php';
$readerReplacement=new \Brebo\Office\Materials\MaterialCatalogReadModel($db);
$historical=$readerReplacement->reviewedPriceById(1,1,1);
catalogueExpect(is_array($historical),'initial reviewed price');
$published=$publisher->publish('alice',1,$source,[$replacement],1100);
catalogueExpect($published['articles_created']===1,'new successor');
catalogueExpect($publisher->publish('alice',1,$source,[$replacement],1101)['status']==='already_imported','replacement retry');
catalogueExpect($db->query("SELECT MAX(p.valid_until) FROM brebo_article_price p JOIN brebo_supplier_article sa ON sa.id=p.supplier_article_id WHERE sa.supplier_article_no='000123' AND sa.supplier_id=1")->fetchColumn()==='2026-12-29','end previous offer');
catalogueExpect((int)$db->query("SELECT COUNT(*) FROM brebo_article_price p JOIN brebo_supplier_article sa ON sa.id=p.supplier_article_id WHERE sa.supplier_id=2 AND p.valid_until IS NOT NULL")->fetchColumn()===0,'other supplier unchanged');
catalogueExpect(array_diff_assoc($pricesBefore,$db->query('SELECT id,net_price FROM brebo_article_price ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR))===[],'historical amounts unchanged');
catalogueExpect($historical===$readerReplacement->reviewedPriceById(1,1,1),'exact evidence retained on replacement');
echo "MATERIAL_REPLACEMENT=PASS\n";
$before=(int)$db->query('SELECT COUNT(*) FROM brebo_catalog_import')->fetchColumn();
$mismatch=array_replace($row,['unit'=>'doos']);catalogueReject(fn()=>$publisher->publish('alice',1,['sha256'=>str_repeat('c',64),'reference'=>'office:document:125'],[$mismatch],1004));catalogueExpect((int)$db->query('SELECT COUNT(*) FROM brebo_catalog_import')->fetchColumn()===$before,'unit mismatch rolls back');
$db->exec('DROP TABLE brebo_material_import_reviews');catalogueReject(fn()=>$publisher->publish('alice',1,['sha256'=>str_repeat('d',64),'reference'=>'office:document:126'],[$row],1005));catalogueExpect((int)$db->query('SELECT COUNT(*) FROM brebo_catalog_import')->fetchColumn()===$before,'audit failure rolls back');
echo "MATERIAL_CATALOG_AND_INVOICE=PASS\n";
