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
// Forwarding a synthetic PDF through the functional test mailbox produced
// colon-labelled fields and a table with all layout line breaks removed.
$forward = "FICTIEVE TESTFACTUURUitsluitend test - niet betalen of boekenLeverancier: Voorbeeld ProefleverancierFactuurnummer: TEST-MAIL-20261218-02\nFactuurdatum: 18-12-2026\nVervaldatum: 01-01-2027\nValuta: EUR\nGeadresseerde: TestomgevingOmschrijving Aantal Prijs excl. btw Bedrag excl.Testdienst 1 50,00 50,00Subtotaal excl. btw: EUR 50,00\nBTW 21%: EUR 10,50Totaal incl. btw: EUR 60,50GEEN ECHTE FACTUUR";
$forwardHeader=Header::fromText($forward);
foreach (['supplier_name'=>'Voorbeeld Proefleverancier','invoice_number'=>'TEST-MAIL-20261218-02',
    'invoice_date'=>'2026-12-18','due_date'=>'2027-01-01','amount_inc_vat'=>'60.50','vat_amount'=>'10.50'] as $key=>$expected) {
    checkValue(($forwardHeader[$key]['value']??null)===$expected, 'Forwarded PDF review field: '.$key);
}
$forwardRows=Lines::fromText($forward);
checkValue(count($forwardRows)===1 && $forwardRows[0]===['description'=>'Testdienst','quantity'=>'1',
    'unit'=>'','unit_price'=>'50.00','vat_rate'=>'','line_total'=>'50.00'], 'Flattened four-column row');
checkValue(Lines::fromText(str_replace('1 50,00 50,00','2 50,00 50,00',$forward))===[], 'Wrong quantity times price rejected');
checkValue(Lines::fromText(str_replace('Subtotaal excl. btw: EUR 50,00','Subtotaal excl. btw: EUR 51,00',$forward))===[], 'Different net subtotal rejected');
checkValue(Lines::fromText(str_replace('Testdienst 1 50,00 50,00','Eerste dienst 1 25,00 25,00Tweede dienst 1 50,00 50,00',$forward))===[], 'Flattened multiple rows not merged');
checkValue(!isset(Header::fromText($forward."\nLeverancier: Andere leverancierFactuurnummer: TEST-MAIL-20261218-02\n")['supplier_name']), 'Conflicting explicit suppliers rejected');
checkValue(!isset(Header::fromText('Leverancier: Onbegrensde tekst zonder volgend label')['supplier_name']), 'Unbounded supplier without legal form rejected');
$decimal = str_replace(['1 50,00 50,00','Subtotaal excl. btw: EUR 50,00'],['1,005 10,00 10,05','Subtotaal excl. btw: EUR 10,05'],$forward);
checkValue((Lines::fromText($decimal)[0]['line_total']??null)==='10.05','Exact decimal quantity');

// Synthetic column-first document. No supplier identity can be derived
// from the recipient name. Quantities, descriptions and dates are fictional.
$column = "Contents\nPage 1\nArtikelcode Omschrijving Aantal Prijs/eenheid BedragEenheid10,00 Meter 2,00€ 20,00€ABC-001 Proeflat 10x20 mm. 1234\n"
    ."5,00 Per stuk 3,00€ 15,00€ABC-002 Testmateriaal 123\n"
    ."1,00 Per stuk 1.200,00€ 1.200,00€ABC-003 Fictieve arbeid\n"
    ."1.235,00€1.494,35€TotalenTotaal excl. BTWBedankt!\nEen voorbeeld. BTW 21% 259,35€\n"
    ."Fictieve ontvanger B.V.FactuurFactuurdatum\nFactuurnummer\nOrdernummer\nDebiteurnummer\n:\n:\n:\n:\nVervaldatum :\nUw referentie :\n"
    ."05-03-2025\n12345678\n987654\n876543\n04-04-2025\nTestlocatiePagina /1 1";
$columnHeader = Header::fromText($column);
foreach (['invoice_number'=>'12345678','invoice_date'=>'2025-03-05','due_date'=>'2025-04-04',
    'reference'=>'Testlocatie','amount_inc_vat'=>'1494.35','vat_amount'=>'259.35'] as $key=>$expected) {
    checkValue(($columnHeader[$key]['value']??null)===$expected && ($columnHeader[$key]['confidence']??null)==='review','Column-first header '.$key);
}
checkValue(!isset($columnHeader['supplier_name']), 'Do not mistake recipient for supplier');
$columnRows = Lines::fromText($column);
checkValue(count($columnRows)===3, 'All column-first rows recognized');
checkValue($columnRows[0]===['description'=>'ABC-001 Proeflat 10x20 mm. 1234','quantity'=>'10.00','unit'=>'Meter',
    'unit_price'=>'2.00','vat_rate'=>'','line_total'=>'20.00'], 'Column-first row fields');
checkValue($columnRows[2]['line_total']==='1200.00' && $columnRows[2]['vat_rate']==='', 'Grouped amount and no assumed VAT');
checkValue(Lines::fromText(str_replace('20,00€ABC-001','21,00€ABC-001',$column))===[], 'Wrong row amount rejected');
checkValue(Lines::fromText(str_replace('1.235,00€','1.236,00€',$column))===[], 'Nonreconciling table rejected');
checkValue(Lines::fromText(str_replace('ABC-002','???',$column))===[], 'Malformed row blocks partial suggestion');
checkValue(!isset(Header::fromText(str_replace('259,35€','259,36€',$column))['vat_amount']), 'Nonreconciling VAT withheld');
checkValue(!isset(Header::fromText(str_replace('05-03-2025','31-02-2025',$column))['invoice_date']), 'Invalid column date withheld');
checkValue(!isset(Header::fromText($column."\n".$column)['invoice_number']), 'Ambiguous repeated blocks withheld');

echo "OFFICE_INVOICE_LABELLED_EXTRACTION_PASS\n";
