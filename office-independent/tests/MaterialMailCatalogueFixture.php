<?php
declare(strict_types=1);

use Brebo\Office\Documents\{OfficeCompressedSource,OfficePrivateFileStorage};
use Brebo\Office\Materials\MaterialSalesCataloguePreview;

require_once __DIR__.'/../src/Documents/OfficeCompressedSource.php';
require_once __DIR__.'/../src/Documents/OfficePrivateFileStorage.php';
require_once __DIR__.'/../src/Materials/MaterialSalesCataloguePreview.php';
require_once __DIR__.'/../src/Materials/MaterialSalesPricePlan.php';

function mailCatalogueZip(array $entries):string
{
    $file=tempnam(sys_get_temp_dir(),'office-archive-ci-');
    if($file===false)throw new RuntimeException('fixture temporary');
    try{
        $zip=new ZipArchive();
        if($zip->open($file,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)throw new RuntimeException('fixture zip');
        foreach($entries as$name=>$value){
            if(!$zip->addFromString($name,$value))throw new RuntimeException('fixture entry');
        }
        if(!$zip->close())throw new RuntimeException('fixture close');
        $bytes=file_get_contents($file);
        if(!is_string($bytes))throw new RuntimeException('fixture read');
        return $bytes;
    }finally{@unlink($file);}
}

function mailCatalogueXml(int $count=3125):string
{
    $xml='<?xml version="1.0" encoding="UTF-8"?><PriceCatalogue xmlns="http://www.ketenstandaard.nl/artikelbericht/SALES/005"><PriceCatalogueNumber>CI-2026</PriceCatalogueNumber><MessageDate>2026-12-02</MessageDate><StartDate>2026-12-02</StartDate><Currency>EUR</Currency><MutationCode>9</MutationCode><Grouping><Supplier><Name>Fictieve leverancier</Name><GLN>1234567890128</GLN></Supplier>';
    for($i=1;$i<=$count;$i++){
        $code=sprintf('CI-%06d',$i);
        $xml.='<TradeItemLine><TradeItemIdentification><SuppliersTradeItemId>'.$code.'</SuppliersTradeItemId><GTIN>1234567890128</GTIN></TradeItemIdentification><MultiLanguageTradeItemDescription><TradeItemDescription><Description>Fictief materiaal &lt;script&gt;</Description></TradeItemDescription></MultiLanguageTradeItemDescription><OrderConditions><OrderUoM>PCE</OrderUoM><PriceToOrderUnitFactor>100</PriceToOrderUnitFactor><MinimumOrderQuantity>2</MinimumOrderQuantity></OrderConditions><UseUnitInformation><UseUnitUoM>PCE</UseUnitUoM></UseUnitInformation><PriceInformation><NetPrice>18.2500</NetPrice><GrossPrice>22.08</GrossPrice><StartDatePriceInformation>2026-12-02</StartDatePriceInformation><MinimumQuantity>100</MinimumQuantity></PriceInformation></TradeItemLine>';
    }
    return $xml.'</Grouping></PriceCatalogue>';
}

function salesPublishXml(string $date,array $prices,string $gln='1234567890128',string $factorB='100',string $minimumQuantity='1'):string
{
    $xml='<?xml version="1.0" encoding="UTF-8"?><PriceCatalogue xmlns="http://www.ketenstandaard.nl/artikelbericht/SALES/005"><PriceCatalogueNumber>CI-'.$date.'</PriceCatalogueNumber><MessageDate>'.$date.'</MessageDate><Currency>EUR</Currency><MutationCode>4</MutationCode><Grouping><Supplier><Name>Leverancier B</Name><GLN>'.$gln.'</GLN></Supplier>';
    foreach($prices as$i=>$net){
        $code=sprintf('SALE-%06d',$i);
        $xml.='<TradeItemLine><TradeItemIdentification><SuppliersTradeItemId>'.$code.'</SuppliersTradeItemId><GTIN>1234567890128</GTIN></TradeItemIdentification><MultiLanguageTradeItemDescription><TradeItemDescription><Description>Fictieve verkoopbron '.$i.'</Description></TradeItemDescription></MultiLanguageTradeItemDescription><OrderConditions><OrderUoM>PCE</OrderUoM><PriceToOrderUnitFactor>100</PriceToOrderUnitFactor><MinimumOrderQuantity>2</MinimumOrderQuantity></OrderConditions><UseUnitInformation><UseUnitUoM>PCE</UseUnitUoM><QuantityOfUseUnits>'.$factorB.'</QuantityOfUseUnits></UseUnitInformation><PriceInformation><NetPrice>'.$net.'</NetPrice><GrossPrice>25.00</GrossPrice><NumberOfUnitsInPriceBasis>100</NumberOfUnitsInPriceBasis><PriceBasisUoM>PCE</PriceBasisUoM><StartDatePriceInformation>'.$date.'</StartDatePriceInformation><MinimumQuantity>'.$minimumQuantity.'</MinimumQuantity></PriceInformation></TradeItemLine>';
    }
    return $xml.'</Grouping></PriceCatalogue>';
}

function mailCatalogueFixture(PDO $db,string $root):array
{
    if($db->query('SELECT DATABASE()')->fetchColumn()!=='office_material_import_test')throw new RuntimeException('mail fixture database');
    $check=static function(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);};
    $deny=static function(Closure $operation,string $label):void{
        try{$operation();}catch(DomainException $e){return;}
        throw new RuntimeException($label);
    };
    $reader=new OfficeCompressedSource();$preview=new MaterialSalesCataloguePreview();
    $flat='<NumberOfUnitsInPriceBasis>100</NumberOfUnitsInPriceBasis><PriceBasisUoM>PCE</PriceBasisUoM>';
    $nested='<PriceBase>'.$flat.'</PriceBase>';
    $sample=salesPublishXml('2026-01-01',[1=>'12.00']);
    $parseBase=static function(string $fragment)use($sample,$flat,$preview):array{
        $rows=[];
        $preview->read(str_replace($flat,$fragment,$sample),0,static function(array $row)use(&$rows):void{$rows[]=$row;});
        return $rows[0];
    };
    $plain=$parseBase($flat);
    $check($plain['issues']===[]&&$plain['prices'][0]['basis']==='100'&&$plain===$parseBase($nested),'nested price basis matches flat source');
    foreach([$flat.$nested,$nested.$nested,'<PriceBase/>','<PriceBase>'.$flat.'<Discount>2</Discount></PriceBase>',
        '<PriceBase currency="USD">'.$flat.'</PriceBase>','<PriceBase><PriceBasisUoM>PCE</PriceBasisUoM></PriceBase>']as$invalid){
        $check($parseBase($invalid)['issues']!==[],'ambiguous or incomplete price basis blocked');
    }
    $xml=mailCatalogueXml();$archive=mailCatalogueZip(['catalog.xml'=>$xml]);
    $one=$reader->read('catalog.zip',$archive);
    $check($one['status']==='read'&&$one['bytes']===$xml&&$one['entry_sha256']===hash('sha256',$xml)&&$one['archive_sha256']===hash('sha256',$archive),'ZIP exact content and identity');
    $gzip=gzencode($xml);
    $check(is_string($gzip)&&$reader->read('catalog.xml.gz',$gzip)['bytes']===$xml,'gzip exact content');
    $deny(static fn()=>$reader->read('catalog.xml.gz',$gzip.$gzip),'gzip concatenation rejected');
    $deny(static fn()=>$reader->read('catalog.xml.gz',substr($gzip,0,-4)),'truncated gzip rejected');
    $deny(static fn()=>$reader->read('bomb.xml.gz',gzencode(str_repeat('x',OfficeCompressedSource::MAX_BYTES+1))),'gzip expansion cap');
    $multi=mailCatalogueZip(['nested/catalog.xml'=>$xml,'info.txt'=>'information']);
    $check($reader->read('multi.zip',$multi)['status']==='selection_required','multiple entries require explicit selection');
    $check($reader->read('multi.zip',$multi,'nested/catalog.xml')['bytes']===$xml,'exact entry selection');
    $deny(static fn()=>$reader->read('multi.zip',$multi,'other.xml'),'unknown archive entry denied');
    $deny(static fn()=>$reader->read('bad.zip',mailCatalogueZip(['../evil.xml'=>'x'])),'traversal rejected');
    $deny(static fn()=>$reader->read('bad.zip',mailCatalogueZip(['A.xml'=>'x','a.xml'=>'y'])),'ambiguous entry names rejected');
    $deny(static fn()=>$reader->read('bad.zip',mailCatalogueZip(['big.xml'=>str_repeat('x',OfficeCompressedSource::MAX_BYTES+1)])),'ZIP expansion cap');
    $deny(static fn()=>$reader->read('bad.zip','not a zip'),'corrupt ZIP denied');
    $result=$preview->read($xml,62);
    $check($result['summary']['articles']===3125&&$result['summary']['net_prices']===3125&&$result['summary']['gtin_records']===3125,'full catalogue counts');
    $check(count($result['rows'])===25&&$result['rows'][24]['code']==='CI-003125','last page bounded');
    $check($result['metadata']['supplier_name']===['Fictieve leverancier']&&$result['metadata']['catalogue_start']===['2026-12-02'],'catalogue metadata');
    $check($result['rows'][0]['conversion']==='100'&&$result['rows'][0]['net_price']==='18.2500','raw price basis unchanged');
    $deny(static fn()=>$preview->read('<!DOCTYPE x [<!ENTITY x "test">]><x>&x;</x>'),'DTD blocked');
    $deny(static fn()=>$preview->read(substr($xml,0,-30)),'truncated XML blocked');
    $deny(static fn()=>$preview->read('<root><item>not SALES</item></root>'),'unknown XML rejected');

    $schema=preg_replace('/^\s*--[^\r\n]*$/m','',(string)file_get_contents(__DIR__.'/../database/office_native_mail.sql'));
    if(!is_string($schema))throw new RuntimeException('fixture schema');
    foreach(explode(';',$schema)as$sql){
        if(trim($sql)!=='')$db->exec($sql);
    }
    $db->exec("INSERT INTO office_operator_accounts VALUES('21','mail-review-ci',0,1),('22','no-mail-ci',0,1),('23','mail-read-only-ci',0,1),('24','inactive-mail-ci',0,0)");
    $db->exec("INSERT INTO office_module_permissions VALUES('21','materials','read'),('21','materials','import'),('22','materials','read'),('22','materials','import'),('23','materials','read'),('24','materials','read'),('24','materials','import')");
    $q=$db->prepare('INSERT INTO office_operator_sessions VALUES(?,?,?,NULL)');$tokens=[];
    foreach(['21','22','23','24']as$id){$token=hash('sha256','material-mail-ci-'.$id);$tokens[$id]=$token;$q->execute([hash('sha256',$token),$id,gmdate('Y-m-d H:i:s',time()+3600)]);}
    $db->exec("INSERT INTO office_mail_mailboxes(id,address,label,mailbox_type,owner_operator_id,credential_ref,active)VALUES
       (21,'catalogues@fixture.test','CI catalogues','functional',NULL,'ci',1),
       (22,'restricted@fixture.test','CI restricted','functional',NULL,'ci',1),
       (23,'personal@fixture.test','CI personal','personal',21,'ci',1),
       (24,'disabled@fixture.test','CI disabled','functional',NULL,'ci',0)");
    $db->exec("INSERT INTO office_mail_mailbox_access(mailbox_id,operator_id,can_read)VALUES(21,21,1),(21,23,1),(21,24,1),(24,21,1)");
    mkdir($root.'/mail-storage',0700);
    $storage=new OfficePrivateFileStorage($root.'/mail-storage');
    $message=$db->prepare("INSERT INTO office_mail_messages(id,mailbox_id,source_id,source_hash,subject,received_at)VALUES(?,?,?,?,?,'2026-12-13 09:00:00')");
    $attachment=$db->prepare('INSERT INTO office_mail_attachments(id,message_id,filename,content_type,byte_size,private_storage_key,sha256)VALUES(?,?,?,?,?,?,?)');
    $add=static function(int $id,int $mailbox,string $filename,string $bytes)use($storage,$root,$message,$attachment):void{
        $temp=$root.'/fixture-source';
        file_put_contents($temp,$bytes);
        try{$stored=$storage->put($temp);}finally{unlink($temp);}
        $message->execute([$id,$mailbox,'ci-'.$id,hash('sha256','ci-'.$id),'CI subject '.$id]);
        $attachment->execute([$id,$id,$filename,'application/octet-stream',$stored['size'],$stored['storage_key'],$stored['sha256']]);
    };
    $add(101,21,'catalogue-ci.zip',$archive);
    $add(102,21,'multi-ci.zip',$multi);
    $add(103,21,'catalogue-ci.xml.gz',$gzip);
    $add(104,22,'restricted-ci.zip',$archive);
    $add(105,23,'personal-ci.zip',$archive);
    $add(106,24,'disabled-ci.zip',$archive);
    $add(107,21,'tampered-ci.zip',$archive);
    $db->exec("UPDATE office_mail_attachments SET sha256=REPEAT('0',64) WHERE id=107");
    $basis=\Brebo\Office\Materials\MaterialSalesPricePlan::class;
    $check($basis::perUse('20','3.6','6','1')==='12.0000','official insulation example');
    $check($basis::perUse('2','200','200','100')==='0.0200','official screw example');
    $check($basis::perUse('1','1','1','32')==='0.0313','exact half-up at four decimals');
    $deny(static fn()=>$basis::perUse('1','1','0','1'),'zero conversion blocked');
    $deny(static fn()=>$basis::gln('1234567890123'),'GLN checksum');
    $first=salesPublishXml('2026-12-02',array_fill(1,3125,'18.25'));
    $update=salesPublishXml('2026-12-03',[1=>'20.25',2=>'16.25',3=>'18.25',3126=>'25.00']);
    $add(108,21,'sales-first.zip',mailCatalogueZip(['sales.xml'=>$first]));
    $add(109,21,'sales-update.zip',mailCatalogueZip(['sales.xml'=>$update]));
    $add(110,21,'sales-old.xml',salesPublishXml('2026-12-01',[1=>'10.00']));
    $add(111,21,'sales-quantity.xml',salesPublishXml('2026-12-04',[1=>'20.00'],'1234567890128','100','5'));
    $add(112,21,'sales-gln.xml',salesPublishXml('2026-12-04',[1=>'20.00'],'1234567890135'));
    $add(113,21,'sales-first-repacked.xml',$first);
    $add(114,21,'sales-factor-change.xml',salesPublishXml('2026-12-04',[1=>'20.00'],'1234567890128','50'));
    $small=salesPublishXml('2026-12-04',[1=>'20.00']);
    $add(115,21,'sales-other-namespace.xml',str_replace('http://www.ketenstandaard.nl/artikelbericht/SALES/005','urn:unsupported',$small));
    $add(116,21,'sales-multiple-groups.xml',str_replace('</Grouping></PriceCatalogue>','</Grouping><Grouping><Supplier><Name>Other</Name><GLN>1234567890135</GLN></Supplier></Grouping></PriceCatalogue>',$small));
    $add(117,21,'sales-no-price-date.xml',str_replace('<StartDatePriceInformation>2026-12-04</StartDatePriceInformation>','',$small));
    $add(118,21,'sales-currency-conflict.xml',str_replace('<NetPrice>','<Currency>USD</Currency><NetPrice>',$small));
    $add(119,21,'sales-unknown-mutation.xml',str_replace('<MutationCode>4</MutationCode>','<MutationCode>1</MutationCode>',$small));
    // DICO example 6: one price unit per box, three use units per box,
    // all expressed as PCE. This must not be rejected by equal UoM codes.
    $set=salesPublishXml('2026-12-04',[4000=>'6.00'],'1234567890128','3');
    $set=str_replace(['<PriceToOrderUnitFactor>100</PriceToOrderUnitFactor>','<NumberOfUnitsInPriceBasis>100</NumberOfUnitsInPriceBasis>'],
        ['<PriceToOrderUnitFactor>1</PriceToOrderUnitFactor>','<NumberOfUnitsInPriceBasis>1</NumberOfUnitsInPriceBasis>'],$set);
    $add(120,21,'sales-three-piece-set.xml',$set);
    $generic="Prijs;Artikelnummer;Omschrijving;Eenheid\n12,50;PDF-CI-0001;Fictieve plaat;m2";
    $add(121,21,'afwijkende-prijslijst.csv',$generic);
    $add(122,21,'afwijkende-prijslijst.zip',mailCatalogueZip(['prijzen.csv'=>$generic,'info.txt'=>'Info']));
    $pdf="%PDF-1.4\n% synthetic extraction adapter fixture\n%%EOF";
    $add(123,21,'fictieve-prijslijst.pdf',$pdf);
    $add(124,22,'restricted-materials.csv',$generic);
    $add(125,23,'personal-materials.pdf',$pdf);
    $sheet='<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Artikelnummer</t></is></c><c r="B1" t="inlineStr"><is><t>Omschrijving</t></is></c><c r="C1" t="inlineStr"><is><t>Prijs</t></is></c><c r="D1" t="inlineStr"><is><t>Eenheid</t></is></c></row><row r="2"><c r="A2" t="inlineStr"><is><t>EXCEL-CI-0001</t></is></c><c r="B2" t="inlineStr"><is><t>Fictieve ligger</t></is></c><c r="C2"><v>24.50</v></c><c r="D2" t="inlineStr"><is><t>m</t></is></c></row></sheetData></worksheet>';
    $xlsx=mailCatalogueZip(['xl/worksheets/sheet1.xml'=>$sheet]);
    $add(126,21,'afwijkende-prijslijst.xlsx',$xlsx);
    $add(132,21,'volgende-prijslijst.xlsx',mailCatalogueZip(['xl/worksheets/sheet1.xml'=>str_replace('24.50','25.75',$sheet)]));
    $add(133,21,'twee-werkbladen.xlsx',mailCatalogueZip(['xl/worksheets/sheet1.xml'=>$sheet,'xl/worksheets/sheet2.xml'=>str_replace('EXCEL-CI-0001','EXCEL-CI-0002',$sheet)]));
    $add(127,21,'prijsvergelijking-ci.csv',"Artikelcode;Omschrijving;Prijs;Eenheid;Prijs per;Korting\n000123;Schroeven;45,00;st;100;10\nH4000;Fictief profiel;4,00;m;1;0\nNIEUW;Plaat;12,00;m2;1;0");
    $add(128,21,'prijsvergelijking-update-ci.csv',"Artikelcode;Omschrijving;Prijs;Eenheid;Prijs per;Korting\n000123;Schroeven;50,00;st;100;0");
    $add(129,21,'prijsvergelijking-blokkade-ci.csv',"Artikelcode;Omschrijving;Prijs;Eenheid;Prijs per;Korting\n000123;Schroeven;45,00;kg;100;10\nNIEUW;Plaat;12,00;m2;1;0\nnieuw;Plaat;12,00;m2;1;0");
    $add(130,21,'onbekende-indeling-ci.csv',"Ref;Naamregel;Bedrag;Maatstaf\nNIEUW;Plaat;12,00;m2");
    $add(131,21,'onbekende-indeling-volgend-ci.csv',"Ref;Naamregel;Bedrag;Maatstaf\nNIEUW;Plaat;13,00;m2");
    $pub="Artikelcode;Omschrijving;Prijs;Eenheid;Prijs per;Korting\n000123;Schroeven;55,00;st;100;0\nH4000;Fictief profiel;4,25;m;1;0\nPUB-CI-0001;Fictieve plaat;m2;1;0";
    // Explicit correct numeric price; use identical bytes for repacked source.
    $pub=str_replace('Fictieve plaat;m2;1;0','Fictieve plaat;18,25;m2;1;0',$pub);
    $add(134,21,'gecontroleerde-prijslijst-ci.csv',$pub);
    $add(135,21,'gecontroleerde-prijslijst-herpakt.zip',mailCatalogueZip(['prijzen.csv'=>$pub]));
    $add(136,21,'gecontroleerde-volgende-ci.csv',"Artikelcode;Omschrijving;Prijs;Eenheid;Prijs per;Korting\n000123;Schroeven;60,00;st;100;0");
    $add(137,21,'gecontroleerde-rollback-ci.csv',"Artikelcode;Omschrijving;Prijs;Eenheid;Prijs per;Korting\n000123;Schroeven;65,00;st;100;0\nZZ-ROLLBACK-CI;Fictief;99,99;st;1;0");
    $add(138,21,'gecontroleerde-afwijkende-identiteit-ci.csv',"Artikelcode;Omschrijving;Prijs;Eenheid;Prijs per;Korting\n000123;Andere schroeven;70,00;st;100;0");
    $add(139,21,'gecontroleerde-verpakking-ci.csv',"Artikelcode;Omschrijving;Prijs;Eenheid;Prijs per;Korting\nPACK-CI;Fictieve schroeven;30,00;st;100;0");
    $add(140,21,'sales-new-supplier.xml',str_replace('Leverancier B','Unieke nieuwe groothandel',salesPublishXml('2026-12-05',[1=>'20.00'],'1234567890142')));
    $add(141,21,'sales-existing-relation.xml',str_replace('Leverancier B','Geen leverancier',salesPublishXml('2026-12-05',[1=>'20.00'],'1234567890159')));
    $add(142,21,'sales-onboarding-rollback.xml',str_replace('Leverancier B','Rollback Groothandel',salesPublishXml('2026-12-05',[1=>'20.00'],'1234567890166')));
    $add(143,21,'sales-invalid-gln-onboarding.xml',str_replace('Leverancier B','Ongeldige bron',salesPublishXml('2026-12-05',[1=>'20.00'],'1234567890123')));
    $add(144,21,'sales-changed-gln-onboarding.xml',str_replace('Leverancier B','Unieke nieuwe groothandel',salesPublishXml('2026-12-06',[1=>'20.00'],'1234567890173')));
    $add(145,21,'sales-existing-bound-supplier.xml',str_replace('Leverancier B','Andere bronbenaming',salesPublishXml('2026-12-06',[1=>'20.00'],'1234567890180')));
    $add(146,21,'sales-existing-bound-conflict.xml',str_replace('Leverancier B','Leverancier A',salesPublishXml('2026-12-06',[1=>'20.00'],'1234567890197')));
    // Recognition must not depend on an attachment or the subject containing a price-list term.
    $db->exec("UPDATE office_crm_relations SET email='orders@ci-supplier.example' WHERE id=11");
    $db->exec("UPDATE office_crm_relations SET invoice_email='billing@ci-supplier-b.example' WHERE id=12");
    $db->exec("INSERT INTO office_crm_contact_people(given_name,family_name,email) VALUES('CI','Contact','contact@ci-customer.example')");
    $contact=(int)$db->lastInsertId();
    $db->exec("INSERT INTO office_crm_relation_contacts(relation_id,contact_id,is_primary) VALUES(13,$contact,1)");
    $db->exec("UPDATE office_mail_messages SET sender='Leverancier A <orders@ci-supplier.example>' WHERE id IN (121,145)");
    $mailOnly=$db->prepare("INSERT INTO office_mail_messages(id,mailbox_id,source_id,source_hash,subject,sender,body_text,received_at) VALUES(?,?,?,?,?,?,?,'2026-12-13 09:00:00')");
    foreach([
        [201,21,'Normale e-mail','Leverancier A <orders@ci-supplier.example>','Hallo'],
        [202,21,'Vraag','CI Contact <contact@ci-customer.example>','Zonder bijlage'],
        [203,21,'Doorsturen: bericht','Medewerker <catalogues@fixture.test>',"---------- Doorgestuurd bericht ----------\nVan: Leverancier A <orders@ci-supplier.example>\nOnderwerp: Bericht"],
        [204,21,'FW: bericht','Medewerker <catalogues@fixture.test>','Geen oorspronkelijke afzender'],
        [205,21,'Kennismaking','Nieuwe relatie <nieuw@ci-new.example>','Zonder bijlage'],
        [206,23,'Prive','Leverancier A <orders@ci-supplier.example>','Prive'],
        [207,22,'Verborgen','Leverancier A <orders@ci-supplier.example>','Niet toegankelijk'],
        [208,21,'Factuur','billing@ci-supplier-b.example','Zonder bijlage'],
        [209,21,'Vraag','support@ci-supplier.example','Zelfde domein, ander adres'],
        [210,21,'Intern','catalogues@fixture.test','Intern bericht']
    ]as[$mid,$box,$subject,$sender,$body]){
        $mailOnly->execute([$mid,$box,'ci-'.$mid,hash('sha256','ci-'.$mid),$subject,$sender,$body]);
    }
    echo "OFFICE_COMPRESSED_CATALOGUE_CONTRACT=PASS\n";
    return $tokens;
}

function mailCatalogueHttpFixture(PDO $db,array $tokens,Closure $request,Closure $expect):void
{
    $snapshot=static fn():array=>$db->query("SELECT (SELECT COUNT(*) FROM brebo_article) articles,(SELECT COUNT(*) FROM brebo_article_price) prices,(SELECT COUNT(*) FROM brebo_catalog_import) imports,(SELECT COUNT(*) FROM office_document_originals) originals,(SELECT COUNT(*) FROM office_mail_attachments) attachments")->fetch(PDO::FETCH_ASSOC);
    $before=$snapshot();$query='?view=mail_catalogues';
    $list=$request($tokens['21'],[],$query);
    $expect($list['status']===200&&str_contains($list['body'],'catalogue-ci.zip')&&str_contains($list['body'],'catalogue-ci.xml.gz'),'authorized functional-mail list');
    foreach(['restricted-ci.zip','personal-ci.zip','disabled-ci.zip']as$hidden)$expect(!str_contains($list['body'],$hidden),'no restricted or personal metadata');
    $first=$request($tokens['21'],[],$query.'&attachment_id=101');
    $expect($first['status']===200&&str_contains($first['body'],'Pagina 1 van 63')&&str_contains($first['body'],'CI-000001')&&str_contains($first['body'],'&lt;script&gt;')&&!str_contains($first['body'],'Fictief materiaal <script>'),'actual paginated escaped XML preview');
    $expect(!str_contains($first['body'],'Goedgekeurde materialen en prijsversies opslaan'),'source preview has no publish action');
    $last=$request($tokens['21'],[],$query.'&attachment_id=101&entry=catalog.xml&mail_page=62');
    $expect($last['status']===200&&str_contains($last['body'],'CI-003125'),'last catalogue page');
    $multi=$request($tokens['21'],[],$query.'&attachment_id=102');
    $expect($multi['status']===200&&str_contains($multi['body'],'Kies het bronbestand')&&!str_contains($multi['body'],'CI-000001'),'ambiguous ZIP not automatically parsed');
    $expect($request($tokens['21'],[],$query.'&attachment_id=102&entry=nested%2Fcatalog.xml')['status']===200,'explicit selected XML');
    $expect($request($tokens['21'],[],$query.'&attachment_id=103')['status']===200,'gzip through real HTTP');
    foreach([104,105,106]as$id)$expect($request($tokens['21'],[],$query.'&attachment_id='.$id)['status']===422,'direct unavailable source denied');
    $expect($request($tokens['22'],[],$query.'&attachment_id=101')['status']===422,'materials permissions alone cannot read mailbox original');
    $expect($request($tokens['23'],[],$query)['status']===403,'mail read alone cannot access material review');
    $expect($request($tokens['24'],[],$query)['status']!==200,'inactive operator denied');
    $expect($request($tokens['21'],[],$query.'&attachment_id=107')['status']===422,'attachment metadata hash mismatch blocked');
    $expect($request($tokens['21'],['action'=>'publish'],$query)['status']===405,'read-only route rejects writes before actions');
    $expect($request($tokens['21'],[],$query,'https://office-materials.test',true)['status']===403,'source release gate');
    $expect($snapshot()===$before,'no catalogue, documents or attachment writes from preview');
    echo "MATERIAL_MAIL_CATALOGUE_HTTP=PASS\n";
}


function genericMailCatalogueHttpFixture(PDO $db,array $tokens,Closure $request,Closure $expect,Closure $hidden):void
{
    $actor=$tokens['21'];$query='?view=mail_catalogues';
    $snapshot=static fn():array=>$db->query("SELECT (SELECT COUNT(*) FROM brebo_article_price) prices,(SELECT COUNT(*) FROM brebo_catalog_import) imports,(SELECT COUNT(*) FROM office_document_originals) originals,(SELECT COUNT(*) FROM office_mail_attachments) attachments")->fetch(PDO::FETCH_ASSOC);
    $before=$snapshot();
    $list=$request($actor,[],$query);
    $expect(str_contains($list['body'],'afwijkende-prijslijst.csv')&&str_contains($list['body'],'fictieve-prijslijst.pdf')&&str_contains($list['body'],'afwijkende-prijslijst.xlsx')&&!str_contains($list['body'],'restricted-materials.csv')&&!str_contains($list['body'],'personal-materials.pdf'),'generic mail candidates retain functional mailbox ACL');
    $make=static function(int $id,string $entry='')use($request,$actor,$query,$expect,$hidden):array{
        $source=$request($actor,[],$query.'&attachment_id='.$id.($entry!==''?'&entry='.rawurlencode($entry):''));
        $expect($source['status']===200&&str_contains($source['body'],'Herkennen en controleren'),'explicit generic source selection');
        return ['action'=>'preview','source_mode'=>'mail_attachment','csrf'=>$hidden($source['body'],'csrf'),'attachment_id'=>(string)$id,
            'entry'=>$hidden($source['body'],'entry'),'archive_sha256'=>$hidden($source['body'],'archive_sha256'),'entry_sha256'=>$hidden($source['body'],'entry_sha256'),'confirm_business_source'=>'1'];
    };
    $post=$make(121);
    $expect($request($actor,array_replace($post,['confirm_business_source'=>'0']))['status']===403,'no provider or recognition without explicit confirmation');
    $expect($request($actor,$post,'','https://other.test')['status']===403,'generic preview origin guard');
    $expect($request($actor,array_replace($post,['entry_sha256'=>str_repeat('0',64)]))['status']===422,'stale generic source blocked');
    $expect($request($tokens['22'],$post)['status']===422,'generic preview needs mailbox rights');
    $expect($request($actor,array_replace($post,['attachment_id'=>'124']))['status']===422,'restricted original denied');
    $expect($request($actor,array_replace($post,['attachment_id'=>'125']))['status']===422,'private original denied');
    $expect($request($actor,array_replace($post,['attachment_id'=>'101','entry'=>'catalog.xml']))['status']===422,'SALES cannot use generic reader');
    $csv=$request($actor,$post);
    $expect($csv['status']===200&&str_contains($csv['body'],'PDF-CI-0001')&&str_contains($csv['body'],'12,50')&&!str_contains($csv['body'],'Goedgekeurde materialen en prijsversies opslaan'),'direct CSV read-only material proposal');
    $token=$hidden($csv['body'],'review_token');
    $expect($request($actor,['action'=>'publish','csrf'=>$post['csrf'],'review_token'=>$token])['status']===422,'forged generic publication denied');
    $expect($request($actor,[],'?review_token='.$token)['status']===200,'mail proposal can be revisited with current rights');
    $db->exec('UPDATE office_mail_mailbox_access SET can_read=0 WHERE mailbox_id=21 AND operator_id=21');
    try{$expect($request($actor,[],'?review_token='.$token)['status']===403,'cached source cannot outlive mailbox access');}
    finally{$db->exec('UPDATE office_mail_mailbox_access SET can_read=1 WHERE mailbox_id=21 AND operator_id=21');}
    $archive=$request($actor,[],$query.'&attachment_id=122');
    $expect($archive['status']===200&&str_contains($archive['body'],'Kies het bronbestand')&&!str_contains($archive['body'],'Herkennen en controleren'),'archive selection required');
    $zip=$request($actor,$make(122,'prijzen.csv'));
    $expect($zip['status']===200&&str_contains($zip['body'],'PDF-CI-0001'),'ZIP CSV read through same adapter');
    $excel=$request($actor,$make(126));
    $expect($excel['status']===200&&str_contains($excel['body'],'EXCEL-CI-0001'),'Excel read through same adapter');
    $comparison=$request($actor,$make(127));
    $compare=['action'=>'compare_mail_prices','csrf'=>$post['csrf'],'review_token'=>$hidden($comparison['body'],'review_token'),'supplier_id'=>'1',
        'source_scope'=>'complete_catalogue','price_date'=>'2026-12-13','currency'=>'EUR','number_format'=>'nl','price_kind'=>'gross_before_discount',
        'default_price_quantity'=>'','default_discount'=>'','price_is_ex_vat'=>'1','confirm_semantics'=>'1'];
    $expect($request($actor,$compare,'','https://other.test')['status']===403,'comparison origin guard');
    $expect($request($actor,array_replace($compare,['csrf'=>'wrong']))['status']===403,'comparison CSRF guard');
    $expect($request($actor,array_replace($compare,['confirm_semantics'=>'0']))['status']===422,'no comparison without confirmed semantics');
    $expect($request($actor,array_replace($compare,['price_date'=>'2026-02-30']))['status']===422,'comparison requires real source date');
    $expect($request($actor,array_replace($compare,['currency'=>'USD']))['status']===422,'currency not silently converted');
    $result=$request($actor,$compare);
    $expect($result['status']===200&&str_contains($result['body'],'Prijsvergelijking · Leverancier A')&&str_contains($result['body'],'0.4050')&&str_contains($result['body'],'4.5000')&&str_contains($result['body'],'4.0000')&&str_contains($result['body'],'Nieuw artikel')&&str_contains($result['body'],'Lager')&&str_contains($result['body'],'Gelijk'),'all source rows compared against reviewed price versions');
    $expect(str_contains($result['body'],'Vingerafdruk vergelijking')&&!str_contains($result['body'],'Goedgekeurde materialen en prijsversies opslaan'),'comparison remains read-only');
    $net=$request($actor,array_replace($compare,['price_kind'=>'net_after_discount']));
    $expect($net['status']===200&&str_contains($net['body'],'0.4500')&&!str_contains($net['body'],'toegepaste korting 10.000000%'),'net price never receives an additional historical discount');
    $expect($request($actor,array_replace($compare,['price_kind'=>'net_after_discount','default_discount'=>'10']))['status']===422,'nonzero extra discount on net price refused');
    $expect($request($actor,array_replace($compare,['price_kind'=>'']))['status']===422,'explicit gross/net selection required');
    $expect($request($actor,$compare)['status']===200,'review gross price again');
    $again=$request($actor,[],'?review_token='.$compare['review_token']);
    $expect($again['status']===200&&str_contains($again['body'],'Vingerafdruk vergelijking'),'comparison revisited with current rights and prices');
    $update=$request($actor,$make(128));
    $compare['review_token']=$hidden($update['body'],'review_token');
    $higher=$request($actor,$compare);
    $expect($higher['status']===200&&str_contains($higher['body'],'0.5000')&&str_contains($higher['body'],'Niet in volledige bron (maximaal 50 voorbeelden)')&&str_contains($higher['body'],'H4000'),'higher price and absent full-source article');
    $offer=$request($actor,array_replace($compare,['source_scope'=>'offer']));
    $expect($offer['status']===200&&str_contains($offer['body'],'Niet beoordeeld')&&!str_contains($offer['body'],'Niet in volledige bron (maximaal 50 voorbeelden)'),'offer does not mark missing catalogue articles');
    $invalid=$request($actor,$make(129));
    $compare['review_token']=$hidden($invalid['body'],'review_token');
    $denied=$request($actor,$compare);
    $expect($denied['status']===200&&str_contains($denied['body'],'Bestaande gebruikseenheid wijkt af.')&&str_contains($denied['body'],'Dubbele of dubbelzinnige artikelidentiteit.')&&str_contains($denied['body'],'Niet beoordeeld'),'unit and duplicate source conflicts visibly blocked');
    $missing=$request($actor,$make(121));$compare['review_token']=$hidden($missing['body'],'review_token');
    $unconfirmed=$request($actor,$compare);
    $expect($unconfirmed['status']===200&&str_contains($unconfirmed['body'],'Prijsbasis of korting ontbreekt.'),'no implicit basis or discount');
    $confirmed=$request($actor,array_replace($compare,['default_price_quantity'=>'1','default_discount'=>'0','source_scope'=>'partial_catalogue']));
    $expect($confirmed['status']===200&&str_contains($confirmed['body'],'12.5000'),'explicitly confirmed missing basis and discount');
    $db->exec('UPDATE office_mail_mailbox_access SET can_read=0 WHERE mailbox_id=21 AND operator_id=21');
    try{$expect($request($actor,[],'?review_token='.$compare['review_token'])['status']===403,'comparison cannot outlive mailbox access');}
    finally{$db->exec('UPDATE office_mail_mailbox_access SET can_read=1 WHERE mailbox_id=21 AND operator_id=21');}
    echo "MATERIAL_GENERIC_PRICE_COMPARISON_HTTP=PASS\n";
    $pdf=$request($actor,$make(123));
    $expect($pdf['status']===200&&str_contains($pdf['body'],'Office-documentherkenning is nog niet beschikbaar'),'PDF without configured provider reports unavailable without fabricated rows');
    $expect($snapshot()===$before,'generic recognition creates no document copies, imports or prices');
    echo "MATERIAL_GENERIC_MAIL_PREVIEW_HTTP=PASS\n";
}

function supplierProfilesHttpFixture(PDO $db,array $tokens,Closure $request,Closure $expect,Closure $hidden):void
{
    $actor=$tokens['21'];$query='?view=mail_catalogues';
    $snapshot=static fn():array=>$db->query("SELECT (SELECT COUNT(*) FROM brebo_article) articles,(SELECT COUNT(*) FROM brebo_article_price) prices,(SELECT COUNT(*) FROM brebo_catalog_import) imports,(SELECT COUNT(*) FROM office_document_originals) originals")->fetch(PDO::FETCH_ASSOC);
    $before=$snapshot();
    $read=static function(int $id)use($actor,$request,$query,$expect,$hidden):array{
        $source=$request($actor,[],$query.'&attachment_id='.$id);
        $expect($source['status']===200,'profile source selection');
        $post=['action'=>'preview','source_mode'=>'mail_attachment','csrf'=>$hidden($source['body'],'csrf'),'attachment_id'=>(string)$id,
            'entry'=>$hidden($source['body'],'entry'),'archive_sha256'=>$hidden($source['body'],'archive_sha256'),'entry_sha256'=>$hidden($source['body'],'entry_sha256'),'confirm_business_source'=>'1'];
        $preview=$request($actor,$post);
        $expect($preview['status']===200,'profile source recognized');
        return ['csrf'=>$post['csrf'],'review_token'=>$hidden($preview['body'],'review_token')];
    };
    $compare=static fn(array $review,array $extra=[]):array=>array_replace($review,[
        'action'=>'compare_mail_prices','supplier_id'=>'1','source_scope'=>'partial_catalogue','price_date'=>'2026-12-13','currency'=>'EUR','number_format'=>'nl','price_kind'=>'gross_before_discount',
        'default_price_quantity'=>'','default_discount'=>'','price_is_ex_vat'=>'1','confirm_semantics'=>'1'], $extra);
    $apply=static fn(array $review,array $extra=[]):array=>array_replace($review,['action'=>'apply_supplier_profile','supplier_id'=>'1','source_scope'=>'partial_catalogue'],$extra);
    $save=static fn(array $review,array $response):array=>$review+['action'=>'save_supplier_profile','plan_sha256'=>$hidden($response['body'],'plan_sha256'),'profile_reason'=>'CI checked layout and semantics','confirm_profile'=>'1'];
    $review=$read(127);
    $expect($request($actor,$apply($review))['status']===422,'no learning from an unapproved proposal');
    $db->exec("INSERT INTO office_test_site_administrators(operator_id) VALUES('21')");
    try{
        $plan=$request($actor,$compare($review));
        $expect($plan['status']===200&&str_contains($plan['body'],'Leveranciersprofiel goedkeuren'),'approved-profile action after complete unblocked comparison');
        $post=$save($review,$plan);
        $expect($request($actor,array_replace($post,['confirm_profile'=>'0']))['status']===422,'explicit profile confirmation required');
        $expect($request($actor,array_replace($post,['plan_sha256'=>str_repeat('0',64)]))['status']===422,'stale comparison blocked');
        $expect($request($actor,$post,'','https://other.test')['status']===403,'profile origin guard');
        $expect($request($actor,array_replace($post,['csrf'=>'wrong']))['status']===403,'profile CSRF guard');
        $db->exec("DELETE FROM office_test_site_administrators WHERE operator_id='21'");
        try{$expect($request($actor,$post)['status']===422,'profile approval needs administrator authority');}
        finally{$db->exec("INSERT INTO office_test_site_administrators(operator_id) VALUES('21')");}
        $expect($request($actor,$post)['status']===200,'profile revision one approved');
        $expect($request($actor,$post)['status']===200,'identical profile approval idempotent');
        $count=static fn():int=>(int)$db->query('SELECT COUNT(*) FROM office_material_supplier_profile_revisions')->fetchColumn();
        $expect($count()===1,'one durable profile revision');
        $profile=$db->query('SELECT * FROM office_material_supplier_profile_revisions ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $data=json_decode($profile['profile_json'],true,16,JSON_THROW_ON_ERROR);
        $expect((int)$profile['supplier_id']===1&&(int)$profile['relation_id']===11&&(int)$profile['revision']===1&&$profile['actor_operator_id']==='21'&&strlen($profile['source_sha256'])===64
            &&array_intersect(['price_date','confirm_semantics','price_is_ex_vat','source_scope'],array_keys($data['settings']))===[]
            &&$data['settings']['price_kind']==='gross_before_discount','profile retains provenance but never prior date or approval');
        $next=$read(128);
        $expect($request($actor,$apply($next,['supplier_id'=>'2']))['status']===422,'different supplier cannot reuse profile');
        $expect($request($actor,$apply($next,['source_scope'=>'offer']))['status']===422,'different document kind cannot reuse profile');
        $matched=$request($actor,$apply($next));
        $expect($matched['status']===200&&str_contains($matched['body'],'Goedgekeurd profiel revisie 1 als voorstel toegepast')&&str_contains($matched['body'],'name="price_date" value=""')
            &&str_contains($matched['body'],'name="confirm_semantics" value="1" required>')&&!str_contains($matched['body'],'Vingerafdruk vergelijking'),'new source receives mapping/settings proposal only');
        $expect($request($actor,$compare($next,['supplier_id'=>'2']))['status']===422,'applied profile cannot silently switch supplier');
        $expect($request($actor,$compare($next,['confirm_semantics'=>'0']))['status']===422,'new source still requires explicit confirmation');
        $changed=$request($actor,$compare($next,['price_kind'=>'net_after_discount']));
        $expect($changed['status']===200&&str_contains($changed['body'],'0.5000'),'new reviewed source comparison');
        $revision=$request($actor,$save($next,$changed));
        $expect($revision['status']===200&&str_contains($revision['body'],'Revisie 2')&&str_contains($revision['body'],'Leveranciersprofiel revisie 2.')&&$count()===2,'changed price meaning creates new revision and shows the current revision');
        $latest=$request($actor,$apply($next));
        $expect($latest['status']===200&&str_contains($latest['body'],'Goedgekeurd profiel revisie 2 als voorstel toegepast')&&str_contains($latest['body'],'value="net_after_discount" selected'),'latest approved revision reused');
        $different=$read(121);
        $expect($request($actor,$apply($different))['status']===422,'changed header layout requires manual review');
        $manual=$read(130);
        $mapping=$manual+['action'=>'map','first_row'=>'2','mapping'=>['article_code'=>'0','description'=>'1','price'=>'2','unit'=>'3']];
        $mapped=$request($actor,$mapping);
        $expect($mapped['status']===200&&str_contains($mapped['body'],'NIEUW'),'manually map unfamiliar headings');
        $manualPlan=$request($actor,$compare($manual,['default_price_quantity'=>'1','default_discount'=>'0']));
        $expect($manualPlan['status']===200&&str_contains($manualPlan['body'],'12.0000'),'manually mapped source compared');
        $expect($request($actor,$save($manual,$manualPlan))['status']===200&&$count()===3,'new layout learned only after explicit approval');
        $manualNext=$read(131);
        $manualMatch=$request($actor,$apply($manualNext));
        $expect($manualMatch['status']===200&&str_contains($manualMatch['body'],'Goedgekeurd profiel revisie 1 als voorstel toegepast')&&str_contains($manualMatch['body'],'13,00'),'reuse approved unfamiliar column mapping on a later source');
        $manualNextPlan=$request($actor,$compare($manualNext,['default_price_quantity'=>'1','default_discount'=>'0']));
        $expect($manualNextPlan['status']===200&&str_contains($manualNextPlan['body'],'13.0000'),'later mapped value recalculated, not copied from profile');
        $excel=$read(126);
        $excelSettings=['number_format'=>'international','default_price_quantity'=>'1','default_discount'=>'0'];
        $excelPlan=$request($actor,$compare($excel,$excelSettings));
        $expect($excelPlan['status']===200&&str_contains($excelPlan['body'],'24.5000'),'single-sheet Excel compared');
        $expect($request($actor,$save($excel,$excelPlan))['status']===200&&$count()===4,'single-sheet Excel layout approved independently of CSV');
        $excelNext=$read(132);
        $excelMatch=$request($actor,$apply($excelNext));
        $expect($excelMatch['status']===200&&str_contains($excelMatch['body'],'Goedgekeurd profiel revisie 1 als voorstel toegepast')&&str_contains($excelMatch['body'],'25.75'),'Excel profile reused on a later source');
        $excelNewPlan=$request($actor,$compare($excelNext,$excelSettings));
        $expect($excelNewPlan['status']===200&&str_contains($excelNewPlan['body'],'25.7500'),'Excel price recalculated from new original');
        $multi=$read(133);
        $multiView=$request($actor,[],'?review_token='.$multi['review_token']);
        $expect($multiView['status']===200&&str_contains($multiView['body'],'EXCEL-CI-0001')&&str_contains($multiView['body'],'EXCEL-CI-0002'),'all worksheets retained in review');
        $expect($request($actor,$apply($multi))['status']===422,'multisheet source cannot lose rows through a single-sheet profile');
        $checksum=$db->query("SELECT checksum FROM office_development_migrations WHERE migration_id='material-supplier-profiles-20261213-v1'")->fetchColumn();
        $db->exec("UPDATE office_development_migrations SET checksum=REPEAT('0',64) WHERE migration_id='material-supplier-profiles-20261213-v1'");
        try{$expect($request($actor,$apply($multi))['status']===403,'profile schema verification fails closed');}
        finally{$db->prepare("UPDATE office_development_migrations SET checksum=? WHERE migration_id='material-supplier-profiles-20261213-v1'")->execute([$checksum]);}
        $db->exec('UPDATE office_mail_mailbox_access SET can_read=0 WHERE mailbox_id=21 AND operator_id=21');
        try{$expect($request($actor,$apply($excelNext))['status']===403,'profile application cannot outlive original source access');}
        finally{$db->exec('UPDATE office_mail_mailbox_access SET can_read=1 WHERE mailbox_id=21 AND operator_id=21');}
        $expect($snapshot()===$before,'profile approval and reuse create no article, price, import or document writes');
    }finally{$db->exec("DELETE FROM office_test_site_administrators WHERE operator_id='21'");}
    echo "MATERIAL_SUPPLIER_PROFILE_HTTP=PASS\n";
}

function genericMailPublicationHttpFixture(PDO $db,array $tokens,Closure $request,Closure $expect,Closure $hidden):void
{
    $actor=$tokens['21'];$query='?view=mail_catalogues';
    $snapshot=static fn():array=>$db->query("SELECT (SELECT COUNT(*) FROM brebo_article) articles,(SELECT COUNT(*) FROM brebo_supplier_article) supplier_articles,(SELECT COUNT(*) FROM brebo_article_price) prices,(SELECT COUNT(*) FROM brebo_catalog_import) imports,(SELECT COUNT(*) FROM brebo_material_import_reviews) reviews,(SELECT COUNT(*) FROM office_document_originals) originals")->fetch(PDO::FETCH_ASSOC);
    $before=$snapshot();
    $read=static function(int $id,string $entry='')use($actor,$request,$query,$expect,$hidden):array{
        $source=$request($actor,[],$query.'&attachment_id='.$id.($entry!==''?'&entry='.rawurlencode($entry):''));
        $expect($source['status']===200,'publication source selection');
        $post=['action'=>'preview','source_mode'=>'mail_attachment','csrf'=>$hidden($source['body'],'csrf'),'attachment_id'=>(string)$id,
            'entry'=>$hidden($source['body'],'entry'),'archive_sha256'=>$hidden($source['body'],'archive_sha256'),'entry_sha256'=>$hidden($source['body'],'entry_sha256'),'confirm_business_source'=>'1'];
        $preview=$request($actor,$post);
        $expect($preview['status']===200,'publication source recognized');
        return ['csrf'=>$post['csrf'],'review_token'=>$hidden($preview['body'],'review_token')];
    };
    $compare=static fn(array $review,array $extra=[]):array=>array_replace($review,[
        'action'=>'compare_mail_prices','supplier_id'=>'1','source_scope'=>'complete_catalogue','price_date'=>'2026-12-13','currency'=>'EUR','number_format'=>'nl','price_kind'=>'gross_before_discount',
        'default_price_quantity'=>'','default_discount'=>'','price_is_ex_vat'=>'1','confirm_semantics'=>'1'], $extra);
    $post=static fn(array $review,array $response):array=>$review+['action'=>'publish_mail_catalogue','publication_sha256'=>$hidden($response['body'],'publication_sha256'),'publication_reason'=>'CI reviewed entire source and price meaning','confirm_catalogue_publication'=>'1'];
    $review=$read(134);
    $db->exec("INSERT INTO office_test_site_administrators(operator_id) VALUES('21')");
    try{
        $plan=$request($actor,$compare($review));
        $expect($plan['status']===200&&str_contains($plan['body'],'Gecontroleerde prijsversie publiceren')&&str_contains($plan['body'],'0.5500')&&str_contains($plan['body'],'18.2500'),'full eligible publication proposal');
        $write=$post($review,$plan);
        $expect($request($actor,$write,'','https://other.test')['status']===403,'publication origin guard');
        $expect($request($actor,array_replace($write,['csrf'=>'wrong']))['status']===403,'publication CSRF guard');
        $expect($request($actor,$write,'','https://office-materials.test',false,false,true)['status']===403,'publication feature flag default boundary');
        $expect($request($actor,array_replace($write,['confirm_catalogue_publication'=>'0']))['status']===422,'explicit publication approval required');
        $expect($request($actor,array_replace($write,['publication_sha256'=>str_repeat('0',64)]))['status']===422,'stale comparison blocked');
        $db->exec("DELETE FROM office_test_site_administrators WHERE operator_id='21'");
        try{$expect($request($actor,$write)['status']===403,'publication requires privileged supplier management');}
        finally{$db->exec("INSERT INTO office_test_site_administrators(operator_id) VALUES('21')");}
        $offer=$request($actor,$compare($review,['source_scope'=>'offer']));
        $expect($offer['status']===200&&!str_contains($offer['body'],'name="publication_sha256"')&&str_contains($offer['body'],'Offertes en facturen blijven prijsbewijs'),'offer cannot replace catalogue');
        $expect($request($actor,$write)['status']===422,'forged publication of offer blocked');
        $invoice=$request($actor,$compare($review,['source_scope'=>'invoice']));
        $expect($invoice['status']===200&&!str_contains($invoice['body'],'name="publication_sha256"'),'invoice remains evidence');
        $expect($request($actor,$write)['status']===422,'forged publication of invoice blocked');
        $bad=$read(138);$blocked=$request($actor,$compare($bad));
        $expect($blocked['status']===200&&str_contains($blocked['body'],'Gewijzigde artikelomschrijving vereist afzonderlijke identiteitscontrole.')&&!str_contains($blocked['body'],'name="publication_sha256"'),'changed description blocks publication');
        $pack=$read(139);$blocked=$request($actor,$compare($pack));
        $expect($blocked['status']===200&&str_contains($blocked['body'],'Nieuw artikel met afwijkende prijs- of verpakkingseenheid')&&!str_contains($blocked['body'],'name="publication_sha256"'),'new pack identity not invented');
        $plan=$request($actor,$compare($review));$write=$post($review,$plan);
        $expect($snapshot()===$before,'all rejected publications are read-only');
        $old=$db->query("SELECT p.id,p.net_price FROM brebo_article_price p JOIN brebo_supplier_article sa ON sa.id=p.supplier_article_id WHERE sa.supplier_id=1 AND sa.supplier_article_no='000123' ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC);
        $done=$request($actor,$write);
        $expect($done['status']===200&&str_contains($done['body'],'Nieuwe prijsversie gepubliceerd. 3 regel(s)'),'whole selected catalogue published');
        $after=$snapshot();
        $expect((int)$after['articles']===(int)$before['articles']+1&&(int)$after['supplier_articles']===(int)$before['supplier_articles']+1
            &&(int)$after['prices']===(int)$before['prices']+3&&(int)$after['imports']===(int)$before['imports']+1
            &&(int)$after['reviews']===(int)$before['reviews']+1&&$after['originals']===$before['originals'],'one version with exact counts; no source copies');
        foreach($old as$row){
            $q=$db->prepare('SELECT net_price FROM brebo_article_price WHERE id=?');$q->execute([$row['id']]);
            $expect($q->fetchColumn()===$row['net_price'],'previous price version unchanged');
        }
        $record=$db->query("SELECT r.source_json,r.reviewed_rows_json,ci.record_count FROM brebo_material_import_reviews r JOIN brebo_catalog_import ci ON ci.id=r.catalog_import_id ORDER BY r.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $source=json_decode($record['source_json'],true,32,JSON_THROW_ON_ERROR);
        $rows=json_decode($record['reviewed_rows_json'],true,32,JSON_THROW_ON_ERROR);
        $expect($source['kind']==='mail_catalogue_approved'&&$source['publication']['comparison_sha256']===$write['publication_sha256']
            &&$source['publication']['relation_id']===11&&$source['publication']['reason']===$write['publication_reason']
            &&count($rows)===3&&$rows[0]['net_price']==='0.5500','exact approved source/identity/rows recorded');
        $again=$request($actor,$write);
        $expect($again['status']===200&&str_contains($again['body'],'Deze bron was al gepubliceerd.')&&$snapshot()===$after,'exact publication replay idempotent');
        $expect($request($actor,array_replace($write,['publication_sha256'=>str_repeat('0',64)]))['status']===422&&$snapshot()===$after,'arbitrary replay fingerprint rejected');
        $repack=$read(135,'prijzen.csv');$repacked=$request($actor,$compare($repack));
        $expect($request($actor,$post($repack,$repacked))['status']===200&&$snapshot()===$after,'same source bytes repacked do not duplicate price version');
        $different=$request($actor,$compare($repack,['price_date'=>'2026-12-14']));
        $expect($request($actor,$post($repack,$different))['status']===422&&$snapshot()===$after,'same source with changed intent requires separate correction');
        $new=$read(136);$next=$request($actor,$compare($new,['price_date'=>'2026-12-14']));$nextPost=$post($new,$next);
        $db->exec("UPDATE office_mail_mailbox_access SET can_read=0 WHERE mailbox_id=21 AND operator_id=21");
        try{$expect($request($actor,$nextPost)['status']===403,'publication cannot outlive mailbox access');}
        finally{$db->exec("UPDATE office_mail_mailbox_access SET can_read=1 WHERE mailbox_id=21 AND operator_id=21");}
        $expect($request($actor,$compare($new))['status']===422,'revoked source token stays invalid after permission returns');
        $new=$read(136);
        $back=$request($actor,$compare($new,['price_date'=>'2026-11-14']));
        $expect($request($actor,$post($new,$back))['status']===422&&$snapshot()===$after,'backdating over newer price blocked');
        $next=$request($actor,$compare($new,['price_date'=>'2026-12-14']));
        $expect($request($actor,$post($new,$next))['status']===200,'distinct later source creates new version');
        $afterNext=$snapshot();
        $fail=$read(137);$failPlan=$request($actor,$compare($fail,['price_date'=>'2026-12-15']));$failPost=$post($fail,$failPlan);
        // Force a real DB error after an earlier row has been written.
        $db->exec("CREATE TRIGGER ci_material_generic_rollback BEFORE INSERT ON brebo_article_price FOR EACH ROW BEGIN IF NEW.net_price=99.9900 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='CI publication rollback'; END IF; END");
        try{$expect($request($actor,$failPost)['status']!==200&&$snapshot()===$afterNext,'whole version rolls back on a later row failure');}
        finally{$db->exec('DROP TRIGGER ci_material_generic_rollback');}
        $expect($request($actor,$failPost)['status']===200,'failed transaction can be safely retried');
    }finally{$db->exec("DELETE FROM office_test_site_administrators WHERE operator_id='21'");}
    echo "MATERIAL_GENERIC_MAIL_PUBLICATION_HTTP=PASS\n";
}

function salesPublishHttpFixture(PDO $db,array $tokens,Closure $request,Closure $expect,Closure $hidden):void
{
    $actor=$tokens['21'];$query='?view=mail_catalogues';$supplier=2;
    $snapshot=static fn():array=>$db->query("SELECT (SELECT COUNT(*) FROM brebo_article) articles,(SELECT COUNT(*) FROM brebo_supplier_article) supplier_articles,(SELECT COUNT(*) FROM brebo_article_price) prices,(SELECT COUNT(*) FROM brebo_catalog_import) imports,(SELECT COUNT(*) FROM brebo_material_import_reviews) reviews")->fetch(PDO::FETCH_ASSOC);
    $plan=static function(int $id,int $supplier=2)use($request,$actor,$query):array{return $request($actor,[],$query.'&attachment_id='.$id.'&sales_supplier_id='.$supplier);};
    $makePost=static function(array $response,int $attachment,string $entry='sales.xml')use($hidden,$supplier):array{
        return ['action'=>'sales_publish','csrf'=>$hidden($response['body'],'csrf'),'supplier_id'=>(string)$supplier,
            'attachment_id'=>(string)$attachment,'entry'=>$entry,'plan_sha256'=>$hidden($response['body'],'plan_sha256'),'reason'=>'CI reviewed full source','confirm'=>'1'];
    };
    $before=$snapshot();
    $blocked=$plan(101);
    $expect($blocked['status']===200&&str_contains($blocked['body'],'Geblokkeerde regels')&&!str_contains($blocked['body'],'Volledige prijsversie goedkeuren'),'incomplete source cannot be published');
    $first=$plan(108);
    $expect($first['status']===200&&str_contains($first['body'],'Publiceer 3125 artikelregels')&&str_contains($first['body'],'0.1825'),'full 3125-row normalized comparison');
    $expect($snapshot()===$before,'price comparison is read only');
    $post=$makePost($first,108);
    $expect($request($actor,$post,$query,'https://other.test')['status']===403,'sales origin guard');
    $expect($request($actor,array_replace($post,['csrf'=>'wrong']),$query)['status']===403,'sales CSRF guard');
    $expect($request($actor,$post,$query,'https://office-materials.test',false,true)['status']===403,'publication opt-in gate');
    $expect($request($tokens['22'],$post,$query)['status']===422,'sales source mailbox right required');
    $expect($request($actor,array_replace($post,['plan_sha256'=>str_repeat('0',64)]),$query)['status']===422,'stale review hash blocked');
    $expect($snapshot()===$before,'rejected publication leaves all canonical tables unchanged');
    $saved=$request($actor,$post,$query);
    $expect($saved['status']===303,'whole catalogue published atomically');
    $after=$snapshot();
    $expect((int)$after['articles']-(int)$before['articles']===3125&&(int)$after['prices']-(int)$before['prices']===3125
        &&(int)$after['imports']-(int)$before['imports']===1&&(int)$after['reviews']-(int)$before['reviews']===1,'one version with all 3125 prices');
    $expect((string)$db->query("SELECT p.net_price FROM brebo_article_price p JOIN brebo_supplier_article sa ON sa.id=p.supplier_article_id WHERE sa.supplier_id=2 AND sa.supplier_article_no='SALE-000001'")->fetchColumn()==='0.1825','per-use price stored exactly');
    $expect((string)$db->query("SELECT gtin FROM brebo_supplier_article WHERE supplier_id=2 AND supplier_article_no='SALE-000001'")->fetchColumn()==='1234567890128','supplier GTIN stored');
    $expect($request($actor,$post,$query)['status']===303&&$snapshot()===$after,'idempotent retry');
    $repacked=$plan(113);
    $expect($repacked['status']===200&&str_contains($repacked['body'],'al gepubliceerd')&&$snapshot()===$after,'same XML in another transport deduplicated');
    $second=$plan(109);
    $expect($second['status']===200&&str_contains($second['body'],'Publiceer 4 artikelregels')&&str_contains($second['body'],'0.2025')
        &&str_contains($second['body'],'0.1625')&&str_contains($second['body'],'3122'),'update comparison including absent articles');
    $post2=$makePost($second,109);
    $db->exec("CREATE TRIGGER fixture_fail_sales_price BEFORE INSERT ON brebo_article_price FOR EACH ROW BEGIN IF NEW.net_price=0.1625 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='CI forced publication failure'; END IF; END");
    try{
        $expect($request($actor,$post2,$query)['status']===503,'failure after first insertion surfaced');
        $expect($snapshot()===$after,'failed multi-price publication rolled back in full');
    }finally{$db->exec('DROP TRIGGER fixture_fail_sales_price');}
    $expect($request($actor,$post2,$query)['status']===303,'second reviewed version published');
    $updated=$snapshot();
    $expect((int)$updated['articles']-(int)$after['articles']===1&&(int)$updated['prices']-(int)$after['prices']===4,'new article and four appended prices only');
    $expect((int)$db->query('SELECT COUNT(*) FROM brebo_supplier_article WHERE supplier_id=2 AND active=1')->fetchColumn()===3126,'missing articles not deactivated');
    $expect((int)$db->query("SELECT COUNT(*) FROM brebo_article_price p JOIN brebo_supplier_article sa ON sa.id=p.supplier_article_id WHERE sa.supplier_id=2 AND sa.supplier_article_no='SALE-000001' AND p.net_price=0.1825")->fetchColumn()===1,'old price retained');
    // Assert the persisted message dates independently of the HTTP result.
    $storedDates=$db->query("SELECT JSON_UNQUOTE(JSON_EXTRACT(r.source_json,'$.metadata.catalogue_date')) FROM brebo_material_import_reviews r JOIN brebo_catalog_import ci ON ci.id=r.catalog_import_id WHERE ci.supplier_id=2 AND ci.standard='SALES005_OFFICE_V1' ORDER BY ci.id")->fetchAll(PDO::FETCH_COLUMN);
    $expect($storedDates===['2026-12-02','2026-12-03'],'approved SALES message dates: '.json_encode($storedDates));
    $old=$plan(110);
    $expect($old['status']===422&&str_contains($old['body'],'Oudere catalogusversie')&&!str_contains($old['body'],'Volledige prijsversie goedkeuren'),
        'old catalogue cannot supersede newer version: HTTP '.$old['status'].'; rejection visible='.(str_contains($old['body'],'Oudere catalogusversie')?'yes':'no'));
    $expect($snapshot()===$updated,'stale source comparison leaves the catalogue unchanged');
    $tier=$plan(111);$expect($tier['status']===200&&str_contains($tier['body'],'Staffelprijs')&&!str_contains($tier['body'],'Volledige prijsversie goedkeuren'),'unverified tier quantity basis blocks publication');
    $expect($plan(112)['status']===422,'supplier GLN change blocked');
    $factor=$plan(114);$expect($factor['status']===200&&str_contains($factor['body'],'Geblokkeerde regels')&&!str_contains($factor['body'],'Volledige prijsversie goedkeuren'),'changed unit factors blocked');
    $expect($plan(115)['status']===422,'nonstandard publication namespace blocked');
    $expect($plan(116)['status']===422,'multiple supplier groups blocked');
    $missingDate=$plan(117);$expect($missingDate['status']===200&&str_contains($missingDate['body'],'Geldige prijsdatum ontbreekt')&&!str_contains($missingDate['body'],'Volledige prijsversie goedkeuren'),'message date never becomes price effective date');
    $conflict=$plan(118);$expect($conflict['status']===200&&str_contains($conflict['body'],'bronvaluta')&&!str_contains($conflict['body'],'Volledige prijsversie goedkeuren'),'header and line currency conflict blocked');
    $expect($plan(119)['status']===422,'unknown mutation code blocked');
    $setPlan=$plan(120);$expect($setPlan['status']===200&&str_contains($setPlan['body'],'2.0000')&&str_contains($setPlan['body'],'Volledige prijsversie goedkeuren'),'valid set with identical UoM codes and different conversion factors');
    $expect($snapshot()===$updated,'all blocked sources and new preview leave canonical history unchanged');
    // The main catalogue must still render after both large-source approvals,
    // not merely the lighter mail view. The approved price is the newest one.
    $catalogue=$request($actor,[],'?catalog_supplier=2');
    $expect($catalogue['status']===200&&str_contains($catalogue['body'],'SALE-000001'),'current catalogue responds after two price versions');
    $current=$request($actor,[],'?catalog_supplier=2&q=SALE-000001');
    $expect($current['status']===200&&str_contains($current['body'],'SALE-000001')&&str_contains($current['body'],'0,2025')
        &&!str_contains($current['body'],'0,1825'),'current catalogue displays the latest approved price');
    $expect($snapshot()===$updated,'catalogue reads leave history unchanged');
    echo "MATERIAL_SALES_VERSION_PUBLICATION_HTTP=PASS\n";
}


function salesSupplierOnboardingHttpFixture(PDO $db,array $tokens,Closure $request,Closure $expect,Closure $hidden):void
{
    $actor=$tokens['21'];$query='?view=mail_catalogues';
    $snapshot=static fn():array=>$db->query("SELECT
        (SELECT COUNT(*) FROM office_crm_relations) relations,
        (SELECT COUNT(*) FROM office_crm_relation_roles) roles,
        (SELECT COUNT(*) FROM office_crm_external_identities) identities,
        (SELECT COUNT(*) FROM brebo_supplier) suppliers,
        (SELECT COUNT(*) FROM office_material_supplier_events) events,
        (SELECT COUNT(*) FROM brebo_article) articles,
        (SELECT COUNT(*) FROM brebo_article_price) prices,
        (SELECT COUNT(*) FROM brebo_catalog_import) imports")->fetch(PDO::FETCH_ASSOC);
    $prices=static fn():array=>array_intersect_key($snapshot(),array_flip(['articles','prices','imports']));
    $read=static fn(int $id):array=>$request($actor,[],$query.'&attachment_id='.$id);
    $before=$snapshot();$priceBefore=$prices();
    $expect(!str_contains($read(140)['body'],'Leverancier aanmaken en vergelijken'),'no onboarding for material importer without site administration');
    $db->exec("INSERT INTO office_test_site_administrators(operator_id) VALUES('21'),('22')");
    try{
        $first=$read(140);$expect($first['status']===200&&str_contains($first['body'],'Leverancier aanmaken en vergelijken')&&str_contains($first['body'],'Unieke nieuwe groothandel'),'new source-bound supplier proposal');
        $post=static function(array $view,int $id,string $choice='new',int $relation=0)use($hidden):array{
            return ['action'=>'sales_supplier_onboard','csrf'=>$hidden($view['body'],'csrf'),'attachment_id'=>(string)$id,
                'entry'=>$hidden($view['body'],'entry'),'archive_sha256'=>$hidden($view['body'],'archive_sha256'),
                'entry_sha256'=>$hidden($view['body'],'entry_sha256'),'relation_choice'=>$choice,'relation_id'=>(string)$relation,
                'supplier_code'=>'','onboard_q'=>'','confirm'=>'1'];
        };
        $make=$post($first,140);
        $expect($snapshot()===$before,'GET onboarding proposal is read only');
        $expect($request($actor,array_replace($make,['confirm'=>'0']),$query.'&attachment_id=140')['status']===422,'explicit confirmation required');
        $expect($request($actor,array_replace($make,['csrf'=>'bad']),$query)['status']===403,'onboarding CSRF');
        $expect($request($actor,$make,$query,'https://other.test')['status']===403,'onboarding origin');
        $expect($request($tokens['22'],$make,$query)['status']===422,'site administrator without mailbox ACL cannot onboard source');
        $expect($request($actor,array_replace($make,['entry_sha256'=>str_repeat('0',64)]),$query)['status']===422,'changed original hash blocked');
        $expect($request($actor,$make,$query,'https://office-materials.test',true)['status']===403,'unreconciled source blocks onboarding');
        $expect($snapshot()===$before,'rejected actions leave all tables unchanged');
        $expect($request($actor,$make,$query)['status']===303,'new relation, role, GLN and supplier binding created in one action');
        $relation=(int)$db->query("SELECT id FROM office_crm_relations WHERE display_name='Unieke nieuwe groothandel'")->fetchColumn();
        $supplier=(int)$db->query("SELECT supplier_id FROM office_material_supplier_events WHERE relation_id=".$relation)->fetchColumn();
        $expect($relation>0&&$supplier>0,'native CRM and canonical supplier');
        $expect((int)$db->query("SELECT relation_id FROM office_crm_external_identities WHERE provider_code='sales005_gln' AND external_id='1234567890142'")->fetchColumn()===$relation,'exact GLN stored in existing CRM identities');
        $expect((int)$db->query("SELECT COUNT(*) FROM office_crm_relation_roles WHERE relation_id=".$relation." AND role_code='supplier'")->fetchColumn()===1,'supplier role created');
        $expect((int)$db->query("SELECT COUNT(*) FROM office_crm_relations WHERE id=".$relation." AND legal_name IS NULL AND chamber_of_commerce IS NULL AND country_code IS NULL AND email IS NULL")->fetchColumn()===1,'no invented company details');
        $expect((int)$db->query("SELECT COUNT(*) FROM office_material_supplier_events WHERE supplier_id=".$supplier." AND reason LIKE '%1234567890142%' AND reason LIKE '%".$make['entry_sha256']."%'")->fetchColumn()===1,'source hash and GLN audited with binding');
        $after=$snapshot();$expect($request($actor,$make,$query)['status']===422&&$snapshot()===$after,'stale new confirmation cannot create duplicate relation');
        $known=$read(140);$expect(str_contains($known['body'],'Leverancier koppelen en vergelijken')&&!str_contains($known['body'],'Leverancier aanmaken en vergelijken'),'registered GLN reuses existing relation proposal');
        $reuse=$post($known,140,'existing',$relation);
        $expect($request($actor,$reuse,$query)['status']===303&&$snapshot()===$after,'existing bound supplier reused without duplicate writes');
        $compare=$request($actor,[],$query.'&attachment_id=140&sales_supplier_id='.$supplier);
        $expect($compare['status']===200&&str_contains($compare['body'],'Nieuwe prijsregels bij nieuwe artikelen'),'same source can continue to full comparison');
        $changed=$request($actor,[],$query.'&attachment_id=144&sales_supplier_id='.$supplier);
        $expect($changed['status']===422&&str_contains($changed['body'],'GLN wijkt af'),'registered GLN enforced before first price publication');
        $existing=$read(141);$expect($existing['status']===200&&str_contains($existing['body'],'Geen leverancier (#13')&&!str_contains($existing['body'],'Leverancier aanmaken en vergelijken'),'existing CRM company proposed even without supplier role');
        $existingPost=$post($existing,141,'existing',13);
        $beforeExisting=$snapshot();
        $expect($request($actor,array_replace($existingPost,['relation_choice'=>'new','relation_id'=>'0']),$query)['status']===422&&$snapshot()===$beforeExisting,'possible duplicate blocks new CRM relation');
        $searched=$request($actor,[],$query.'&attachment_id=141&onboard_q=onvindbare-ci-relatie');
        $expect($searched['status']===200&&!str_contains($searched['body'],'Leverancier aanmaken en vergelijken'),'manual search cannot hide original duplicate guard');
        $expect($request($actor,array_replace($existingPost,['relation_choice'=>'new','relation_id'=>'0','onboard_q'=>'onvindbare-ci-relatie']),$query)['status']===422&&$snapshot()===$beforeExisting,'manual search cannot bypass duplicate guard');
        $expect($request($actor,$existingPost,$query)['status']===303,'existing CRM company extended and bound');
        $expect((int)$db->query("SELECT COUNT(*) FROM office_crm_relation_roles WHERE relation_id=13 AND role_code='supplier'")->fetchColumn()===1,'existing company gets supplier role');
        $expect((int)$db->query("SELECT COUNT(*) FROM office_crm_relations WHERE display_name='Geen leverancier'")->fetchColumn()===1,'existing CRM identity retained');
        $bad=$read(143);$expect(!str_contains($bad['body'],'Leverancier aanmaken en vergelijken'),'invalid GLN cannot be used for onboarding');
        // A pre-existing canonical supplier must also retain the first explicitly confirmed GLN.
        // The XML uses a different name: the original e-mail provides the CRM candidate.
        $bound=$read(145);
        $expect($bound['status']===200&&str_contains($bound['body'],'Leverancier A (#11')&&!str_contains($bound['body'],'Leverancier aanmaken en vergelijken'),'email recognition prevents duplicate supplier even when XML name differs');
        $boundBefore=$snapshot();
        $expect($request($actor,$post($bound,145,'existing',11),$query)['status']===303,'existing supplier accepts first explicit GLN confirmation');
        $boundAfter=$snapshot();
        $expect($boundAfter['relations']===$boundBefore['relations']&&$boundAfter['suppliers']===$boundBefore['suppliers']&&$boundAfter['events']===$boundBefore['events'],'existing supplier reused without duplicate binding or audit overwrite');
        $expect((int)$db->query("SELECT relation_id FROM office_crm_external_identities WHERE provider_code='sales005_gln' AND external_id='1234567890180'")->fetchColumn()===11,'first GLN for existing supplier persisted');
        $expect((int)$db->query("SELECT COUNT(*) FROM office_crm_external_identities WHERE provider_code='sales005_gln_evidence' AND relation_id=11 AND external_id LIKE '145:21:%'")->fetchColumn()===1,'source and actor evidence retained');
        $existingSupplier=(int)$db->query("SELECT supplier_id FROM office_material_supplier_events WHERE relation_id=11")->fetchColumn();
        $conflict=$request($actor,[],$query.'&attachment_id=146&sales_supplier_id='.$existingSupplier);
        $expect($conflict['status']===422&&str_contains($conflict['body'],'GLN wijkt af'),'existing supplier cannot publish with a different GLN after explicit confirmation');
        $rollback=$post($read(142),142);$beforeRollback=$snapshot();
        $db->exec("CREATE TRIGGER fixture_fail_supplier_onboard BEFORE INSERT ON office_material_supplier_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='CI forced supplier binding failure'");
        try{$expect($request($actor,$rollback,$query)['status']===503,'binding failure surfaced');}
        finally{$db->exec('DROP TRIGGER fixture_fail_supplier_onboard');}
        $expect($snapshot()===$beforeRollback,'CRM creation, role, supplier and GLN all roll back on binding failure');
        $expect($prices()===$priceBefore,'onboarding never publishes articles or prices');
    }finally{$db->exec("DELETE FROM office_test_site_administrators WHERE operator_id IN ('21','22')");}
    echo "MATERIAL_SALES_SUPPLIER_ONBOARDING_HTTP=PASS\n";
}


function allBusinessMailCrmRecognitionFixture(PDO $db,array $tokens,Closure $request,Closure $expect):void
{
    require_once __DIR__.'/../src/Crm/OfficeCrmMailRelationCandidates.php';
    $env=['OFFICE_BASE_PATH'=>'/office-test','OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED'=>'enabled','OFFICE_TEST_CRM_ENABLED'=>'enabled','OFFICE_CRM_AUTH_MODE'=>'session_only','OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED'=>'enabled'];
    $prior=[];foreach($env as$key=>$value){$prior[$key]=getenv($key);putenv($key.'='.$value);}
    try{
        $svc=new \Brebo\Office\Crm\OfficeCrmMailRelationCandidates($db);
        $before=$db->query('SELECT COUNT(*) FROM office_crm_relations')->fetchColumn();
        $r=$svc->forMessages(range(201,210),'21',static fn(string $id):bool=>true);
        $expect($r[201]['status']==='known_supplier'&&(string)$r[201]['candidates'][0]['id']==='11','regular mail without attachment finds existing supplier');
        $expect($r[202]['status']==='known_relation'&&(string)$r[202]['candidates'][0]['id']==='13','contact email finds CRM company');
        $expect($r[203]['status']==='review'&&$r[203]['forwarded']&&$r[203]['address']==='orders@ci-supplier.example','forwarded origin is a proposal and not the forwarder');
        $expect($r[204]['status']==='unverified'&&!$r[204]['may_create'],'ambiguous forwarded message cannot create a relation');
        $expect($r[205]['status']==='unknown'&&$r[205]['may_create'],'unknown external sender can propose new relation');
        $expect(!isset($r[206],$r[207])&&!isset($r[206])&&!isset($r[207]),'personal and unauthorized mail excluded');
        $expect($r[208]['status']==='known_supplier'&&(string)$r[208]['candidates'][0]['id']==='12','invoice address recognized');
        $expect($r[209]['status']==='review'&&!$r[209]['may_create'],'same business domain is a possible existing relation');
        $expect($r[210]['status']==='internal'&&!$r[210]['may_create'],'internal mail never proposes new supplier');
        $expect($svc->forMessages([201],'22',static fn(string $id):bool=>true)===[],'mailbox rights checked within recognition');
        $expect($db->query('SELECT COUNT(*) FROM office_crm_relations')->fetchColumn()===$before,'recognition is read only');
        $list=$request($tokens['21'],[],'?view=mail_catalogues');
        $expect($list['status']===200&&str_contains($list['body'],'CRM-herkenning e-mail')&&str_contains($list['body'],'Bekende leverancier')&&str_contains($list['body'],'Leverancier A'),'materials list shares general mail recognition');
        echo "OFFICE_ALL_BUSINESS_MAIL_CRM_RECOGNITION=PASS\n";
    }finally{foreach($prior as$key=>$value){if($value===false)putenv($key);else putenv($key.'='.$value);}}
}
