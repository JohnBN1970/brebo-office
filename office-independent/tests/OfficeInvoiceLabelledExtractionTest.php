<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Finance/OfficeInvoiceExtractionProposal.php';
require_once dirname(__DIR__).'/src/Finance/OfficeInvoiceLineProposal.php';
use Brebo\Office\Finance\OfficeInvoiceExtractionProposal as Header;
use Brebo\Office\Finance\OfficeInvoiceLineProposal as Lines;

function checkValue(bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}

// Synthetic fixture with the same flattened-text structure as the test PDF.
$text = "TESTDOCUMENT FICTIEF - NIET BETALENFactuurLeverancierVoorbeeld Bouwmaterialen Test BVFictieve leverancier - uitsluitend voor acceptatietestFactuur aanCompanyControl SandboxFactuurnummerCC-TEST-20261213-01Factuurdatum13-12-2026Omschrijving Aantal Bedrag excl. btwFictieve bouwmaterialen voor test 1 EUR 1.000,00\nTotaal exclusief btw EUR 1.000,00\nBtw 21% EUR 210,00Totaal inclusief btw EUR 1.210,00IBANFICTIEF";
$header = Header::fromText($text);
foreach (['supplier_name'=>'Voorbeeld Bouwmaterialen Test BV', 'invoice_number'=>'CC-TEST-20261213-01',
    'invoice_date'=>'2026-12-13', 'amount_inc_vat'=>'1210.00', 'vat_amount'=>'210.00'] as $key=>$expected) {
    checkValue(($header[$key]['value']??null)===$expected && ($header[$key]['confidence']??null)==='review', 'Missing review suggestion: '.$key);
}
checkValue(!isset($header['due_date']), 'No due date should be invented');
$rows=Lines::fromText($text);
checkValue(count($rows)===1 && $rows[0]['description']==='Fictieve bouwmaterialen voor test' && $rows[0]['quantity']==='1'
    && $rows[0]['line_total']==='1000.00' && $rows[0]['unit_price']==='' && $rows[0]['unit']==='' && $rows[0]['vat_rate']==='', 'Only explicitly stated line fields');
foreach (['Deurkozijn', 'Montage door monteur'] as $description) {
    $example=Lines::fromText(str_replace('Fictieve bouwmaterialen voor test',$description,$text));
    checkValue(count($example)===1 && $example[0]['description']===$description, 'Ordinary Dutch words must not be currency markers');
}
$broken=str_replace('1.210,00','1.220,00',$text);
$bad=Header::fromText($broken);
checkValue(!isset($bad['amount_inc_vat'],$bad['vat_amount']) && !isset($bad['amount_inc_vat']) && !isset($bad['vat_amount']), 'Non-reconciling new footer rejected');
checkValue(Lines::fromText(str_replace('Totaal exclusief btw EUR 1.000,00','Totaal exclusief btw EUR 2.000,00',$text))===[], 'Line does not represent whole single-row net');
checkValue(!isset(Header::fromText('Factuurdatum31-02-2026')['invoice_date']), 'Invalid calendar date rejected');
checkValue(!isset(Header::fromText("FactuurnummerABC-12\nFactuurnummerDEF-34\n")['invoice_number']), 'Conflicting alphanumeric numbers rejected');
checkValue((Header::fromText("Factuurnummer 123456\nTotaal incl. BTW: € 121,00\nBTW-bedrag: € 21,00")['invoice_number']['value']??null)==='123456', 'Preserve older numeric recognition');
checkValue((Header::fromText("Factuurnummer EX-123\nVervaldatum 28-02-2026\n")['due_date']['value']??null)==='2026-02-28', 'Explicit due date');
checkValue(Header::fromText("Bedrijf op regel zonder label\nEuro 42,00")===[], 'Do not guess unlabelled fields');
echo "OFFICE_INVOICE_LABELLED_EXTRACTION_PASS\n";
