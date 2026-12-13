<?php
declare(strict_types=1);

use Brebo\Office\Documents\{OfficeCompressedSource,OfficePrivateFileStorage};
use Brebo\Office\Materials\MaterialSalesCataloguePreview;

require_once __DIR__.'/../src/Documents/OfficeCompressedSource.php';
require_once __DIR__.'/../src/Documents/OfficePrivateFileStorage.php';
require_once __DIR__.'/../src/Materials/MaterialSalesCataloguePreview.php';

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
    $xml='<?xml version="1.0" encoding="UTF-8"?><PriceCatalogue xmlns="urn:fixture:sales005"><Header><PriceCatalogueNumber>CI-2026</PriceCatalogueNumber><StartDate>2026-12-02</StartDate><Supplier><Name>Fictieve leverancier</Name><GLN>1234567890128</GLN></Supplier></Header>';
    for($i=1;$i<=$count;$i++){
        $code=sprintf('CI-%06d',$i);
        $xml.='<TradeItemLine><TradeItemIdentification><SuppliersTradeItemId>'.$code.'</SuppliersTradeItemId><GTIN>1234567890128</GTIN></TradeItemIdentification><MultiLanguageTradeItemDescription><TradeItemDescription><Description>Fictief materiaal &lt;script&gt;</Description></TradeItemDescription></MultiLanguageTradeItemDescription><OrderConditions><OrderUoM>PCE</OrderUoM><PriceToOrderUnitFactor>100</PriceToOrderUnitFactor><MinimumOrderQuantity>2</MinimumOrderQuantity></OrderConditions><UseUnitInformation><UseUnitUoM>PCE</UseUnitUoM></UseUnitInformation><PriceInformation><NetPrice>18.2500</NetPrice><GrossPrice>22.08</GrossPrice><StartDatePriceInformation>2026-12-02</StartDatePriceInformation><MinimumQuantity>100</MinimumQuantity></PriceInformation></TradeItemLine>';
    }
    return $xml.'</PriceCatalogue>';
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
