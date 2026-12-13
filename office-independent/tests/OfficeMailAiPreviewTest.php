<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Mail/OfficeMailAiPreview.php';
use Brebo\Office\Mail\OfficeMailAiPreview;
use Brebo\Office\Documents\OfficePrivateFileStorage;

$checks=0;
$must=static function(bool $ok,string $why)use(&$checks):void {if(!$ok)throw new RuntimeException($why);++$checks;};
$deny=static function(callable $fn,string $why)use($must):void {
    $rejected=false;try{$fn();}catch(DomainException|InvalidArgumentException|RuntimeException $expected){$rejected=true;}
    $must($rejected,$why);
};
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER);
CREATE TABLE office_mail_mailboxes(id INTEGER PRIMARY KEY,mailbox_type TEXT,active INTEGER,owner_operator_id TEXT);
CREATE TABLE office_mail_mailbox_access(mailbox_id INTEGER,operator_id INTEGER,can_read INTEGER);
CREATE TABLE office_mail_messages(id INTEGER PRIMARY KEY,mailbox_id INTEGER,subject TEXT,body_text TEXT);
CREATE TABLE office_mail_board_routes(message_id INTEGER PRIMARY KEY,module_key TEXT);
CREATE TABLE office_mail_attachments(id INTEGER PRIMARY KEY,message_id INTEGER,content_type TEXT,byte_size INTEGER,sha256 TEXT,private_storage_key TEXT);
INSERT INTO office_operator_accounts VALUES(7,1),(8,1),(9,0);
INSERT INTO office_mail_mailboxes VALUES(1,'functional',1,NULL),(2,'personal',1,'7'),(3,'functional',0,NULL),(4,'functional',1,NULL);
INSERT INTO office_mail_mailbox_access VALUES(1,7,1),(1,9,1),(2,7,1),(3,7,1),(4,8,1);
INSERT INTO office_mail_messages VALUES(71,1,'Factuur proef','Factuurnummer 123456
Totaal incl. BTW: 121,00
BTW-bedrag: 21,00'),(72,2,'Eigen privemail','private fixture'),(73,3,'Inactief','inactive fixture'),
(74,4,'Ander account','foreign fixture'),(75,1,'Privé gelabeld','private route fixture'),(76,1,'Tweede bericht','foreign attachment fixture');
INSERT INTO office_mail_board_routes VALUES(71,'nieuw'),(75,'prive')");
$flags=['OFFICE_BASE_PATH'=>'/office-test','OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED'=>'enabled','OFFICE_MAIL_BOARD_SCHEMA_VERIFIED'=>'enabled',
  'OFFICE_TEST_AI_PROPOSALS_ENABLED'=>'enabled','OFFICE_TEST_AI_MAIL_ENABLED'=>'enabled','OFFICE_TEST_AI_MAIL_PRIVACY_VERIFIED'=>'enabled','OFFICE_TEST_AI_MAIL_PDF_ENABLED'=>'enabled'];
$old=[];foreach($flags as $key=>$value){$old[$key]=getenv($key);putenv($key.'='.$value);}
$old['OFFICE_MAIL_ATTACHMENT_STORAGE_ROOT']=getenv('OFFICE_MAIL_ATTACHMENT_STORAGE_ROOT');
$root=sys_get_temp_dir().'/office-mail-ai-'.bin2hex(random_bytes(10));
mkdir($root,0700);putenv('OFFICE_MAIL_ATTACHMENT_STORAGE_ROOT='.$root);
$clean=static function(string $dir)use(&$clean):void{foreach(new DirectoryIterator($dir) as $entry){if($entry->isDot())continue;if($entry->isDir()&&!$entry->isLink())$clean($entry->getPathname());else unlink($entry->getPathname());}rmdir($dir);};
try {
    $bytes="%PDF-1.4\n% synthetic fixture, no real document\n%%EOF";
    $temp=$root.'/fixture.pdf';file_put_contents($temp,$bytes);
    $stored=(new OfficePrivateFileStorage($root))->put($temp);
    $insert=$db->prepare('INSERT INTO office_mail_attachments VALUES(?,?,?,?,?,?)');
    $insert->execute([11,71,'application/pdf',strlen($bytes),$stored['sha256'],$stored['storage_key']]);
    $insert->execute([12,76,'application/pdf',strlen($bytes),$stored['sha256'],$stored['storage_key']]);
    $insert->execute([13,71,'image/png',strlen($bytes),$stored['sha256'],$stored['storage_key']]);
    $insert->execute([14,71,'application/pdf',strlen($bytes),'a'.str_repeat('0',63),$stored['storage_key']]);
    $providerCalls=$extractCalls=0;
    $provider=static function(array $p)use(&$providerCalls,$must):array{
        ++$providerCalls;
        $must($p['business_review_confirmed']===true&&hash_equals(hash('sha256',$p['sourceText']),$p['sourceSha256']),'Unbound request');
        $must(array_intersect(['sender','recipient','private_storage_key'],array_keys($p))===[]&&!str_contains($p['sourceText'],'private fixture'),'Private metadata in payload');
        $source=array_intersect_key($p,array_flip(['actorId','messageId','sourceSha256','attachmentSha256','sourceTruncated']));
        return ['humanReviewRequired'=>true,'suggestedTools'=>[],'source'=>$source,'text'=>'Fictieve factuur <ter controle>',
            'mailObservation'=>['intent'=>'invoice','summary'=>'Fictieve factuur <ter controle>','evidence'=>'Factuurnummer 123456','confidence'=>0.9,'human_review_required'=>true]];
    };
    $extract=static function(string $input,string $mime,string $name)use(&$extractCalls,$must,$bytes):array{
        ++$extractCalls;$must($input===$bytes&&$mime==='application/pdf'&&$name==='mail-document.pdf','Wrong PDF or leaked filename');
        return ['status'=>'extracted','text'=>"Factuurnummer 123456\nTotaal incl. BTW: 242,00\nBTW-bedrag: 42,00"];
    };
    $preview=new OfficeMailAiPreview($db,$provider,$extract);
    foreach([[7,72],[7,73],[7,74],[7,75],[8,71],[9,71]] as [$actor,$id]){
        $deny(fn()=>$preview->preview((string)$actor,$id,null,true),'Private/inactive/foreign source accepted');
    }
    $deny(fn()=>$preview->preview('7',71,null,false),'Missing explicit business consent accepted');
    foreach (['OFFICE_TEST_AI_PROPOSALS_ENABLED','OFFICE_TEST_AI_MAIL_ENABLED','OFFICE_TEST_AI_MAIL_PRIVACY_VERIFIED','OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED','OFFICE_MAIL_BOARD_SCHEMA_VERIFIED'] as $flag){
        putenv($flag.'=disabled');$deny(fn()=>$preview->preview('7',71,null,true),'Disabled flag bypass');putenv($flag.'=enabled');
    }
    putenv('OFFICE_BASE_PATH=/office');$deny(fn()=>$preview->preview('7',71,null,true),'Production scope bypass');putenv('OFFICE_BASE_PATH=/office-test');
    putenv('OFFICE_TEST_AI_MAIL_PDF_ENABLED=disabled');$deny(fn()=>$preview->preview('7',71,11,true),'PDF disabled bypass');putenv('OFFICE_TEST_AI_MAIL_PDF_ENABLED=enabled');
    foreach([12,13,14] as $id)$deny(fn()=>$preview->preview('7',71,$id,true),'Foreign, wrong-type or corrupt attachment accepted');
    $must($providerCalls===0&&$extractCalls===0,'Denied source called a provider');
    $body=$preview->preview('7',71,null,true);
    $must($providerCalls===1&&$extractCalls===0,'Body-only read extracted another attachment');
    $must($body['commercial']['suggested_action']==='finance_review'&&$body['commercial']['status']==='PENDING_HUMAN_REVIEW'&&$body['commercial']['automated_invoice_approval_allowed']===false,'Automatic finance approval');
    $must($body['invoice']['invoice_number']['value']==='123456'&&$body['invoice']['amount_inc_vat']['value']==='121.00','Existing invoice parser not used');
    $pdf=$preview->preview('7',71,11,true);
    $must($providerCalls===2&&$extractCalls===1&&$pdf['source']['attachmentSha256']===$stored['sha256'],'Selected PDF not source bound');
    $must($pdf['invoice']['amount_inc_vat']['value']==='242.00'&&$pdf['invoice']['vat_amount']['value']==='42.00','Invoice body amount replaced selected PDF source');
    $fields=array_fill_keys(['supplier','invoice_number','invoice_date','amount_ex_vat','vat_amount','amount_inc_vat','iban'],null);
    $fields['supplier']=['value'=>'Fictieve Leverancier BV','evidence'=>'Leverancier: Fictieve Leverancier BV'];
    $fields['invoice_number']=['value'=>'F-2026-01','evidence'=>'Invoice no: F-2026-01'];
    $fields['invoice_date']=['value'=>'13-12-2026','evidence'=>'Datum: 13-12-2026'];
    $fields['amount_ex_vat']=['value'=>'200,00','evidence'=>'Netto 200,00'];
    $fields['vat_amount']=['value'=>'42,00','evidence'=>'BTW 42,00'];
    $fields['amount_inc_vat']=['value'=>'242,00','evidence'=>'Bruto 242,00'];
    $fields['iban']=['value'=>'NL00TEST0000000000','evidence'=>'IBAN NL00TEST0000000000'];
    $invoiceSource="Leverancier: Fictieve Leverancier BV\nInvoice no: F-2026-01\nDatum: 13-12-2026\nNetto 200,00\nBTW 42,00\nBruto 242,00\nIBAN NL00TEST0000000000";
    $generic=new OfficeMailAiPreview($db,static function($p)use($provider,$fields){$r=$provider($p);$r['invoiceFields']=$fields;return $r;},
        static fn()=>['status'=>'extracted','text'=>$invoiceSource]);
    $result=$generic->preview('7',71,11,true);
    $must($result['invoice']['supplier']['value']==='Fictieve Leverancier BV'&&$result['invoice']['invoice_number']['value']==='F-2026-01'
        &&$result['invoice']['invoice_date']['value']==='2026-12-13'&&$result['invoice']['amount_ex_vat']['value']==='200.00'
        &&$result['invoice']['amount_inc_vat']['value']==='242.00'&&!isset($result['invoice']['iban'])&&$result['invoice_warnings']===[],'Generic source-bound fields failed');
    $fields['amount_inc_vat']=['value'=>'241,00','evidence'=>'Bruto 241,00'];
    $review=\Brebo\Office\Finance\OfficeInvoiceSourceFields::review($fields,str_replace('242,00','241,00',$invoiceSource));
    $must(!isset($review['fields']['amount_ex_vat'])&&!isset($review['fields']['vat_amount'])&&!isset($review['fields']['amount_inc_vat'])&&$review['warnings']!==[],'Inconsistent totals accepted');
    $fields['amount_inc_vat']=['value'=>'121,00','evidence'=>'Totaal incl. BTW: 121,00'];
    $review=\Brebo\Office\Finance\OfficeInvoiceSourceFields::review($fields,$invoiceSource);
    $must(!isset($review['fields']['amount_inc_vat']),'Mail-only amount used in PDF');
    require_once __DIR__.'/../src/Mail/OfficeMailReadingView.php';
    $raw="Hallo\n\n\n\n\nMet vriendelijke groet\nNaam\n\n---------- Doorgestuurd bericht ----------\nFictieve bron";
    $reading=\Brebo\Office\Mail\OfficeMailReadingView::parts($raw);
    $must($reading['head']==='Hallo'&&str_contains($reading['rest'],'Fictieve bron')&&str_contains($reading['rest'],'Met vriendelijke groet'),'Reading view dropped forwarded content');
    // Live PDF shape: label and value can be concatenated by managed extraction.
    $missingNumber=array_fill_keys(array_keys($fields),null);
    $number='CC-TEST-20261213-01';
    $mergedLabels="TESTDOCUMENT - FICTIEFFactuurFactuurnummer".$number."Factuurdatum13-12-2026";
    $liveNumber=\Brebo\Office\Finance\OfficeInvoiceSourceFields::review($missingNumber,$mergedLabels);
    $must(($liveNumber['fields']['invoice_number']['value']??null)===$number
        &&$liveNumber['fields']['invoice_number']['evidence']==='Factuurnummer'.$number,'Concatenated invoice label not recovered');
    foreach(["Factuurnummer".$number,"Factuurnummer: ".$number,"Factuurnummer\n".$number,"| Factuurnummer | ".$number." |","Invoice number: ".$number] as $labelled){
        $n=\Brebo\Office\Finance\OfficeInvoiceSourceFields::review($missingNumber,$labelled);
        $must(($n['fields']['invoice_number']['value']??null)===$number,'Explicit invoice number lost');
    }
    foreach(["Factuurnummer: ".$number."\nFactuurnummer: OTHER-1","Ordernummer: ".$number,"Proformafactuurnummer: ".$number,"Factuurnummer: ".$number." EXTRA","Factuurnummering2026"] as $ambiguous){
        $n=\Brebo\Office\Finance\OfficeInvoiceSourceFields::review($missingNumber,$ambiguous);
        $must(!isset($n['fields']['invoice_number']),'Ambiguous or unlabelled invoice number invented');
    }
    // Do not mistake joined adjacent order, date, total or unknown fields for a number.
    foreach([
        "FactuurnummerINV-123OrdernummerPO-456\nFactuurdatum13-12-2026",
        "Factuurnummer: INV-123ORDERNUMBERPO-456",
        "FactuurnummerINV-123Totaal1210\nFactuurdatum13-12-2026",
        "FactuurnummerINV-123TOTAL1210",
        "FactuurnummerINV-123UnknownField45",
        "FactuurnummerINV-123UNKNOWNFIELD45",
        "FactuurnummerORDERNUMMER123",
        "FactuurnummerFACTUURDATUM13-12-2026",
    ] as $unclearBoundary){
        $n=\Brebo\Office\Finance\OfficeInvoiceSourceFields::review($missingNumber,$unclearBoundary);
        $must(!isset($n['fields']['invoice_number']),'Fallback consumed an adjacent field');
    }
    foreach(["FactuurnummerINV-123Factuurdatum13-12-2026","Factuurnummer: INV-123\nOrdernummerPO-456"] as $clearBoundary){
        $n=\Brebo\Office\Finance\OfficeInvoiceSourceFields::review($missingNumber,$clearBoundary);
        $must(($n['fields']['invoice_number']['value']??null)==='INV-123','Unambiguous invoice number lost');
    }
    $wrongNumber=$missingNumber;
    $wrongNumber['invoice_number']=['value'=>'ORDER-123','evidence'=>'Ordernummer: ORDER-123'];
    $conflict=\Brebo\Office\Finance\OfficeInvoiceSourceFields::review($wrongNumber,"Factuurnummer: ".$number."\nOrdernummer: ORDER-123");
    $must(!isset($conflict['fields']['invoice_number'])&&in_array('Tegenstrijdige factuurnummers; controleer het origineel.',$conflict['warnings'],true),'Conflicting AI number accepted');
    $joinedNumber=$missingNumber;
    $joinedNumber['invoice_number']=['value'=>$number,'evidence'=>'Factuurnummer'.$number];
    $joined=\Brebo\Office\Finance\OfficeInvoiceSourceFields::review($joinedNumber,$mergedLabels);
    $must(($joined['fields']['invoice_number']['value']??null)===$number,'Literal joined AI number rejected');
    $firstSignature=\Brebo\Office\Mail\OfficeMailReadingView::parts("\nMet kleurrijke groet,\n\nTestnaam\nTestadres");
    $must($firstSignature['head']===''&&str_starts_with($firstSignature['rest'],'Met kleurrijke groet')&&str_contains($firstSignature['rest'],'Testadres'),'Signature on first line not collapsed');
    $firstForward=\Brebo\Office\Mail\OfficeMailReadingView::parts("----- Doorgestuurd bericht -----\nFictieve tekst");
    $must($firstForward['head']===''&&str_contains($firstForward['rest'],'Fictieve tekst'),'Forward on first line lost');
    $plain=\Brebo\Office\Mail\OfficeMailReadingView::parts("Korte zakelijke vraag.\nDank.");
    $must($plain['head']==="Korte zakelijke vraag.\nDank."&&$plain['rest']==='','Ordinary message hidden');
    $mailView=file_get_contents(__DIR__.'/../public/office-email.php');
    $must(str_contains($mailView,'class="mail-invoice-fields"')&&str_contains($mailView,'Niet vastgesteld — controleer origineel')&&!str_contains($mailView,"if (!isset(\$mailAiResult['invoice'][\$key])) continue;"),'Missing invoice field hidden in review UI');
    // Real synthetic invoice has side-by-side headers, not label/value on one line.
    $columnSource="Leverancier".str_repeat(' ',58)."Factuurnummer\n"
        ."Voorbeeld Bouwmaterialen Test BV".str_repeat(' ',37).$number."\n"
        ."Fictieve leverancier - uitsluitend voor acceptatietest\n";
    $labelled=\Brebo\Office\Finance\OfficeInvoiceSourceFields::labelledInvoiceNumber($columnSource);
    $must(($labelled['value']??null)===$number&&str_contains($columnSource,$labelled['evidence']),'Aligned PDF columns lost');
    $markdown="| Leverancier | Factuurnummer | Factuurdatum |\n| --- | --- | --- |\n| Test BV | F-123 | 13-12-2026 |";
    $must((\Brebo\Office\Finance\OfficeInvoiceSourceFields::labelledInvoiceNumber($markdown)['value']??null)==='F-123','Structured table column lost');
    foreach([
        str_replace(str_repeat(' ',37).$number,str_repeat(' ',36).$number,$columnSource),
        "Factuurnummer   Factuurdatum\n\f\nF-123          13-12-2026",
        "Leverancier   Factuurnummer\nINV-123",
        "Leverancier   Factuurnummer\n              INV-123",
        $markdown."\n| Other BV | F-124 | 13-12-2026 |",
        "Leverancier   Factuurnummer\nTest BV       INV-123\nOther BV      INV-456",
        "Proformafactuurnummer: F-123",
        "Factuurnummer: F-123\nFactuurnummer: F-124",
    ] as $unclear){
        $must(\Brebo\Office\Finance\OfficeInvoiceSourceFields::labelledInvoiceNumber($unclear)===null,'Ambiguous PDF table association accepted');
    }
    $flat="Factuurnummer 123456OtherField\nTotaal incl. BTW: 242,00";
    $localProvider=static function($payload)use($provider,$missingNumber){$r=$provider($payload);$r['invoiceFields']=$missingNumber;return $r;};
    $localPreview=new OfficeMailAiPreview($db,$localProvider,static fn()=>['status'=>'extracted','text'=>$flat],
        static function($input)use($bytes,$columnSource,$must){$must($input===$bytes,'Layout extraction did not receive verified original');return $columnSource;});
    $localResult=$localPreview->preview('7',71,11,true);
    $must(($localResult['invoice']['invoice_number']['value']??null)===$number
        &&$localResult['invoice_number_source']['attachmentSha256']===$stored['sha256']
        &&$localResult['invoice_number_source']['sourceSha256']===hash('sha256',$columnSource)
        &&$localResult['pdf_review_text']===null,'Local text layer not independently source bound');
    $unavailableLayout=new OfficeMailAiPreview($db,$localProvider,static fn()=>['status'=>'extracted','text'=>$flat],static fn()=>null);
    $unavailableResult=$unavailableLayout->preview('7',71,11,true);
    $must(!isset($unavailableResult['invoice']['invoice_number'])&&$unavailableResult['invoice_number_source']===null
        &&$unavailableResult['pdf_review_text']===$flat,'Unavailable layout invented a number or hid selected source');
    $different=$missingNumber;
    $different['invoice_number']=['value'=>'F-999','evidence'=>'F-999'];
    $differentPreview=new OfficeMailAiPreview($db,static function($payload)use($provider,$different){$r=$provider($payload);$r['invoiceFields']=$different;return $r;},
        static fn()=>['status'=>'extracted','text'=>$flat],static fn()=>$columnSource);
    $differentResult=$differentPreview->preview('7',71,11,true);
    $must(!isset($differentResult['invoice']['invoice_number']),'Local layout silently overrode conflicting AI candidate');
    $revokedLayout=new OfficeMailAiPreview($db,$localProvider,static fn()=>['status'=>'extracted','text'=>$flat],
        static function()use($db,$columnSource){$db->exec('UPDATE office_mail_mailbox_access SET can_read=0 WHERE operator_id=7 AND mailbox_id=1');return $columnSource;});
    $deny(fn()=>$revokedLayout->preview('7',71,11,true),'Revoked access during layout returned evidence');
    $db->exec('UPDATE office_mail_mailbox_access SET can_read=1 WHERE operator_id=7 AND mailbox_id=1');
    // Exercise the real preview normalization, not just the standalone parser.
    $pageMarker=\Brebo\Office\Finance\OfficeInvoiceSourceFields::PDF_PAGE_BREAK;
    foreach([
        "Leverancier   Factuurnummer\n\f\nOther BV      INV-123\n",
        "Leverancier   Factuurnummer\fOther BV      INV-123\n",
        "Factuurnummer\fINV-123\n",
        "Factuurnummer\n\f\nINV-123\n",
        "| Leverancier | Factuurnummer |\n| --- | --- |\n\f\n| Other BV | INV-123 |",
    ] as $acrossPages){
        $normalized=str_replace("\f","\n".$pageMarker."\n",$acrossPages);
        $pageProvider=static function($payload)use($localProvider,$must,$pageMarker){
            $must(str_contains($payload['sourceText'],$pageMarker)&&!str_contains($payload['sourceText'],"\f"),'PDF page boundary lost or control byte sent to provider');
            return $localProvider($payload);
        };
        $pagePreview=new OfficeMailAiPreview($db,$pageProvider,static fn()=>['status'=>'extracted','text'=>$acrossPages],static fn()=>null);
        $pageResult=$pagePreview->preview('7',71,11,true);
        $must(!isset($pageResult['invoice']['invoice_number'])&&str_contains($pageResult['pdf_review_text']??'',$pageMarker),'Cross-page invoice number accepted after normalization');
        $must(\Brebo\Office\Finance\OfficeInvoiceSourceFields::labelledInvoiceNumber($normalized)===null,'Explicit page separator ignored');
    }
    $samePagePreview=new OfficeMailAiPreview($db,$localProvider,
        static fn()=>['status'=>'extracted','text'=>"Voorblad\f".$columnSource],static fn()=>null);
    $samePage=$samePagePreview->preview('7',71,11,true);
    $must(($samePage['invoice']['invoice_number']['value']??null)===$number&&$samePage['invoice_number_source']===null,'Valid same-page table lost after page separation');
    $crossCandidate=$missingNumber;
    $crossCandidate['invoice_number']=['value'=>'INV-123','evidence'=>"Factuurnummer\n".$pageMarker."\nINV-123"];
    $crossEvidence=\Brebo\Office\Finance\OfficeInvoiceSourceFields::review($crossCandidate,$crossCandidate['invoice_number']['evidence']);
    $must(!isset($crossEvidence['fields']['invoice_number']),'AI evidence crossed page boundary');
    // Real PDF text extraction when the existing native utilities are available.
    if(\Brebo\Office\Mail\OfficeMailPdfLayout::available()){
        $stream="BT /F1 12 Tf 50 750 Td (Leverancier) Tj ET\nBT /F1 12 Tf 330 750 Td (Factuurnummer) Tj ET\n"
            ."BT /F1 12 Tf 50 730 Td (Voorbeeld Test BV) Tj ET\nBT /F1 12 Tf 330 730 Td (INV-123) Tj ET\n";
        $objects=['<< /Type /Catalog /Pages 2 0 R >>','<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>','<< /Length '.strlen($stream)." >>\nstream\n".$stream."endstream"];
        $real="%PDF-1.4\n";$offsets=[];
        foreach($objects as $i=>$object){$offsets[]=strlen($real);$real.=($i+1)." 0 obj\n".$object."\nendobj\n";}
        $xref=strlen($real);$real.="xref\n0 6\n0000000000 65535 f \n";
        foreach($offsets as $offset)$real.=sprintf("%010d 00000 n \n",$offset);
        $real.="trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
        $layout=\Brebo\Office\Mail\OfficeMailPdfLayout::extract($real);
        $must(is_string($layout)&&(\Brebo\Office\Finance\OfficeInvoiceSourceFields::labelledInvoiceNumber($layout)['value']??null)==='INV-123','Real PDF layout extraction failed');
        $must(\Brebo\Office\Mail\OfficeMailPdfLayout::extract("%PDF-1.4\ninvalid\n")===null,'Invalid PDF accepted');
        echo "OFFICE_MAIL_NATIVE_PDF_LAYOUT=PASS\n";
    }else{
        echo "OFFICE_MAIL_NATIVE_PDF_LAYOUT=NOT_AVAILABLE\n";
    }
    $before=$providerCalls;
    $unavailablePdf=new OfficeMailAiPreview($db,$provider,static fn()=>['status'=>'provider_unavailable']);
    $deny(fn()=>$unavailablePdf->preview('7',71,11,true),'Unavailable PDF silently fell back to email');
    $emptyPdf=new OfficeMailAiPreview($db,$provider,static fn()=>['status'=>'extracted','text'=>' ']);
    $deny(fn()=>$emptyPdf->preview('7',71,11,true),'Empty PDF silently fell back to email');
    $must($providerCalls===$before,'Failed PDF triggered AI provider');
    $bad=new OfficeMailAiPreview($db,static function($p)use($provider){$r=$provider($p);$r['source']['messageId']='76';return $r;},$extract);
    $deny(fn()=>$bad->preview('7',71,null,true),'Wrong source binding accepted');
    $badEvidence=new OfficeMailAiPreview($db,static function($p)use($provider){$r=$provider($p);$r['mailObservation']['evidence']='invented';return $r;});
    $deny(fn()=>$badEvidence->preview('7',71,null,true),'Invented evidence accepted');
    $badTools=new OfficeMailAiPreview($db,static function($p)use($provider){$r=$provider($p);$r['suggestedTools']=['pay'];return $r;});
    $deny(fn()=>$badTools->preview('7',71,null,true),'Tool execution proposal accepted');
    $revoked=new OfficeMailAiPreview($db,static function($p)use($provider,$db){$r=$provider($p);$db->exec('UPDATE office_mail_mailbox_access SET can_read=0 WHERE operator_id=7 AND mailbox_id=1');return $r;});
    $deny(fn()=>$revoked->preview('7',71,null,true),'Revoked access returned provider output');
    $db->exec('UPDATE office_mail_mailbox_access SET can_read=1 WHERE operator_id=7 AND mailbox_id=1');
    $longText="Factuurnummer 123456\nTotaal incl. BTW: 121,00\n".str_repeat('x',11000);
    $db->prepare('UPDATE office_mail_messages SET body_text=? WHERE id=71')->execute([$longText]);
    $long=$preview->preview('7',71,null,true);
    $must($long['source']['sourceTruncated']===true&&$long['invoice']===[],'Truncated monetary source parsed as complete');
    $must((int)$db->query("SELECT COUNT(*) FROM office_mail_messages")->fetchColumn()===6
        &&$db->query("SELECT module_key FROM office_mail_board_routes WHERE message_id=71")->fetchColumn()==='nieuw','Preview wrote mail routing or new records');
} finally {foreach($old as $key=>$value)putenv($value===false?$key:$key.'='.$value);$clean($root);}
echo "OFFICE_MAIL_AI_PREVIEW_PASS checks=$checks\n";
