<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Sales/OfficeSalesPdf.php';
require dirname(__DIR__).'/src/Sales/OfficeSalesService.php';
require dirname(__DIR__).'/src/Sales/OfficeSalesView.php';
use Brebo\Office\Sales\OfficeSalesPdf;
use Brebo\Office\Sales\OfficeSalesService;
use Brebo\Office\Sales\OfficeSalesView;
function pdfCheck(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
$totals=OfficeSalesService::totals([
  ['description'=>'Bouwkundig advies en opname (begane grond)','quantity'=>'2','price'=>'95.00','vat'=>'21'],
  ['description'=>'Uitwerking rapportage - café en entrée','quantity'=>'1','price'=>'180.00','vat'=>'9'],
]);
$invoice=['relation_id'=>4,'office_project_id'=>null,'id'=>12,'revision'=>1,'status'=>'draft','invoice_number'=>null,'invoice_date'=>'2026-11-07','due_date'=>'2026-11-21','reference'=>'Voorbeeld voor visuele controle','customer_json'=>json_encode(['legal_name'=>'Voorbeeld Vastgoed B.V.','display_name'=>'Voorbeeld','street'=>'Voorbeeldstraat 12','postal_code'=>'1234 AB','city'=>'Voorbeeldstad','country_code'=>'NL']), 'lines_json'=>json_encode($totals['lines'])]+$totals;
$pdf=OfficeSalesPdf::render($invoice);
pdfCheck(str_starts_with($pdf,'%PDF-1.4'),'Real PDF signature');
pdfCheck(str_contains($pdf,'/Shading << /PaperWash << /ShadingType 2 /ColorSpace /DeviceRGB'),'Native vector BREBO background resource');
pdfCheck(str_contains($pdf,"stream\nq /PaperWash sh Q\n0.12 g\nBT")||str_contains($pdf,"stream\nq /PaperWash sh Q\n0.12 g\nq"),'Background painted before logo and readable dark invoice text');
pdfCheck(str_contains($pdf,'/Mask [255 255 255 255 255 255]'),'White logo background does not cover the pastel paper');
pdfCheck(str_contains($pdf,'/Bounds [0.5] /Encode [0 1 0 1]'),'Continuous two-stage color transition without white plateau');
pdfCheck(str_contains($pdf,'/C0 [0.737255 0.874510 0.976471] /C1 [0.945098 0.960784 0.988235]'),'Visible BREBO blue to light central reading area');
pdfCheck(str_contains($pdf,'/C0 [0.945098 0.960784 0.988235] /C1 [0.878431 0.784314 0.949020]'),'Visible light central area to pastel lilac');
pdfCheck(str_contains($pdf,'CONCEPTFACTUUR')&&str_contains($pdf,'Geen betaalverzoek'),'Draft clearly marked');
pdfCheck(str_contains($pdf,'\\(begane grond\\)'),'PDF string delimiters escaped');
preg_match('/startxref\n(\d+)\n/',$pdf,$match);
pdfCheck(substr($pdf,(int)$match[1],4)==='xref','Correct cross-reference offset');
preg_match_all('/(\d+) 0 obj\n/',$pdf,$objects,PREG_OFFSET_CAPTURE);
foreach($objects[1] as $object){$id=(int)$object[0];$offset=strpos($pdf,$id.' 0 obj');pdfCheck(str_contains($pdf,sprintf('%010d 00000 n',$offset)),'Object offset '.$id);}
$sent=$invoice;$sent['status']='sent';$sent['invoice_number']='2026-0042';
$sentPdf=OfficeSalesPdf::render($sent);
pdfCheck(!str_contains($sentPdf,'CONCEPTFACTUUR')&&str_contains($sentPdf,'Factuur: 2026-0042'),'Acknowledged invoice number used');
pdfCheck(str_contains($sentPdf,'/PaperWash sh'),'Same paper wash on a newly issued invoice');
$many=$invoice;$manyTotals=OfficeSalesService::totals(array_fill(0,100,['description'=>'Fictieve bouwkundige werkzaamheden op locatie','quantity'=>'2','price'=>'95.00','vat'=>'21']));
$many=array_replace($many,$manyTotals,['lines_json'=>json_encode($manyTotals['lines'])]);
$manyPdf=OfficeSalesPdf::render($many);
preg_match('~/Count (\d+)~',$manyPdf,$count);
pdfCheck((int)$count[1]>1,'Many lines paginate');
pdfCheck(substr_count($manyPdf,"q /PaperWash sh Q\n0.12 g\n")===(int)$count[1]&&substr_count($manyPdf,'/Shading << /PaperWash << /ShadingType 2')===(int)$count[1],'Every continuation page has one background behind text');
$html=OfficeSalesView::render([],null,[['id'=>4,'display_name'=>'Voorbeeld Vastgoed B.V.']],[['id'=>10,'title'=>'Voorbeeldproject']],[],'csrf',true,false,'2026-11-07','',true,false,[],'testnonce');
pdfCheck(substr_count($html,'name="lines[')===4,'One initial editable line');
$newHtml=$html;
pdfCheck(str_contains($html,'id="sales-add-line"')&&str_contains($html,'data-remove-line'),'Add and remove controls');
$html=OfficeSalesView::render([],$invoice,[],[],[],'csrf',true,false,'2026-11-07');
pdfCheck(substr_count($html,'name="lines[')===8,'Only saved lines rendered');
pdfCheck(str_contains($html,'download=pdf'),'Saved invoice PDF link');
echo "OFFICE_SALES_PDF_OK\n";
if(($argv[1]??'')==='--sample')foreach(str_split(base64_encode($pdf),8000) as $part)echo 'SALES_PDF_SAMPLE_PART='.$part."\n";

if(($argv[1]??'')==='--pdf-fixtures'){
  foreach(['sales-concept.pdf'=>$pdf,'sales-issued-example.pdf'=>$sentPdf,'sales-multipage-example.pdf'=>$manyPdf] as $name=>$bytes){
    if(file_put_contents($argv[2].'/'.$name,$bytes)!==strlen($bytes))throw new RuntimeException('PDF fixture failed');
  }
}
if(($argv[1]??'')==='--layout-fixture'){
  if(file_put_contents($argv[2],$newHtml)!==strlen($newHtml))throw new RuntimeException('Fixture failed');

}
