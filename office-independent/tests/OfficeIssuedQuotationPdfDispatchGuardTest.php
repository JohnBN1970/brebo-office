<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Quotation/OfficeIssuedQuotationOutputSource.php';
use Brebo\Office\Quotation\OfficeIssuedQuotationOutputSource;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_quotations(id INTEGER PRIMARY KEY,opportunity_id INTEGER);
CREATE TABLE office_quotation_versions(quotation_id INTEGER,version INTEGER,snapshot_json TEXT,snapshot_sha256 TEXT);
CREATE TABLE office_order_quotation_numbers(quotation_id INTEGER,quotation_version INTEGER,series_id INTEGER,offer_revision INTEGER,calculation_version INTEGER,snapshot_sha256 TEXT);
CREATE TABLE office_issued_quotation_documents(quotation_id INTEGER,quotation_version INTEGER,quotation_number TEXT,snapshot_sha256 TEXT,document_sha256 TEXT);
INSERT INTO office_quotations VALUES(30,7)");
$raw=json_encode(['amount_ex_vat_cents'=>12500,'currency'=>'EUR'],JSON_THROW_ON_ERROR);
$hash=hash('sha256',$raw);
$db->prepare('INSERT INTO office_quotation_versions VALUES(30,1,?,?)')->execute([$raw,$hash]);
$db->prepare('INSERT INTO office_order_quotation_numbers VALUES(30,1,123,1,2,?)')->execute([$hash]);
$pdf="%PDF-1.4\nissued\n%%EOF";
$docHash=hash('sha256',$pdf);
$source=new OfficeIssuedQuotationOutputSource($db);
function rejects(callable $call): void {
    try {$call();} catch (DomainException $e) {return;}
    throw new RuntimeException('Expected issued PDF rejection');
}
rejects(fn()=>$source->registeredPdfForDispatch(7,30,1,$pdf));
$number=$source->read(7,30,1)['document_number'];
$db->prepare('INSERT INTO office_issued_quotation_documents VALUES(30,1,?,?,?)')->execute([$number,$hash,$docHash]);
$payload=$source->registeredPdfForDispatch(7,30,1,$pdf);
if ($payload['bytes']!==$pdf || $payload['sha256']!==$docHash || $payload['filename']!==$number.'.pdf') {
    throw new RuntimeException('Incorrect immutable PDF payload');
}
rejects(fn()=>$source->registeredPdfForDispatch(7,30,1,"%PDF-1.4\nchanged"));
rejects(fn()=>$source->registeredPdfForDispatch(7,30,1,'not-pdf'));
rejects(fn()=>$source->registeredPdfForDispatch(7,30,2,$pdf));
$db->exec("UPDATE office_issued_quotation_documents SET snapshot_sha256='wrong'");
rejects(fn()=>$source->registeredPdfForDispatch(7,30,1,$pdf));
// Native calculation drafts must use the existing final PDF renderer after
// commercial pricing, without losing their captured quantities.
require_once dirname(__DIR__).'/src/Quotation/OfficeIssuedQuotationPdf.php';
$render=new ReflectionMethod(\Brebo\Office\Quotation\OfficeIssuedQuotationPdf::class,'render');
$native=['document_number'=>'O-000123-01','quotation_version'=>2,'deal_id'=>7,
    'calculation_version'=>3,'snapshot'=>[
        'source'=>['deal_id'=>7,'draft_id'=>12,'calculation_version'=>3],
        'title'=>'Kozijnvervanging','currency'=>'EUR','direct_cost_ex_vat'=>'21.2300',
        'commercial_sale_price_ex_vat'=>'125.00','status'=>'draft',
        'lines'=>[['description'=>'HR++ beglazing','quantity'=>'1.2345']],
        'amount_ex_vat_cents'=>12500,
    ]];
$rendered=$render->invoke(null,$native);
if (!str_starts_with($rendered,'%PDF-')
    || !str_contains($rendered,'O-000123-01')
    || !str_contains($rendered,'1.2345')
    || !str_contains($rendered,'HR++ beglazing')) {
    throw new RuntimeException('Native Calc quotation did not render as issued customer PDF');
}
$native['snapshot']['term_schedule']=\Brebo\Office\Quotation\OfficeQuotationTermSchedule::parse("20% Bij opdracht\n80% Na oplevering");
$scheduled=$render->invoke(null,$native);
if (!str_contains($scheduled,'Bij opdracht') || !str_contains($scheduled,'25.00') || !str_contains($scheduled,'Na oplevering')) {
    throw new RuntimeException('Termijnschema ontbreekt in klant-PDF.');
}
$incomplete=$native;
unset($incomplete['snapshot']['amount_ex_vat_cents']);
rejects(fn()=>$render->invoke(null,$incomplete));
$unsupported=$native;
$unsupported['snapshot']['hidden_customer_terms']='Do not silently omit';
rejects(fn()=>$render->invoke(null,$unsupported));
// A professional narrative must wrap at word boundaries and paginate without
// losing the registered number, customer content or exact commercial amount.
$long=$native;
$long['snapshot']['lines']=[];
for ($i=1;$i<=65;$i++) {
    $long['snapshot']['lines'][]=['description'=>'Montage en afwerking van de bestaande gevelopening zorgvuldig uitvoeren '.$i,'quantity'=>'1'];
}
$multi=$render->invoke(null,$long);
if (!preg_match('/\/Type \/Pages \/Kids \[[^\]]+\] \/Count ([0-9]+)/',$multi,$pages)
    || (int)$pages[1]<2
    || substr_count($multi,'O-000123-01')!==(int)$pages[1]
    || !str_contains($multi,'zorgvuldig uitvoeren 65')
    || !str_contains($multi,'125,00')
    || !str_contains($multi,'(Investering) Tj')
    || str_contains($multi,'21.2300')) {
    throw new RuntimeException('Professional multi-page quotation lost content, price or pagination.');
}
$prose=$native;
$prose['snapshot']['customer_text']=\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::customerText([
    'introduction'=>'Dank voor uw aanvraag.',
    'scope'=>'Vervanging van de bestaande beglazing.',
    'planning'=>'Planning in overleg.',
]);
$prosePdf=$render->invoke(null,$prose);
foreach (['Dank voor uw aanvraag.','Vervanging van de bestaande beglazing.','Planning in overleg.','125,00'] as $expected) {
    if (!str_contains($prosePdf,$expected)) throw new RuntimeException('Klanttekst of verkoopprijs ontbreekt.');
}
$prose['snapshot']['customer_text']['amount_ex_vat_cents']='999';
rejects(fn()=>$render->invoke(null,$prose));
rejects(fn()=>\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::customerText(['scope'=>['invalid']]));
// VAT from an exactly confirmed external commercial source is rendered without
// a native percentage approximation; a mismatch must fail before issue.
$external=$native;
$external['snapshot']['commercial_breakdown']=[
    'method'=>'external_confirmed_source','calculation_version'=>3,
    'amount_ex_vat_cents'=>12500,'sales_price_ex_vat'=>'125.00',
    'vat_amount'=>'26.25','sale_incl_vat'=>'151.25','source_hash'=>str_repeat('a',64),
];
$externalPdf=$render->invoke(null,$external);
if (!str_contains($externalPdf,'Btw: EUR 26,25')
    || !str_contains($externalPdf,'Totaal inclusief btw: EUR 151,25')
    || str_contains($externalPdf,'external_confirmed_source')) {
    throw new RuntimeException('Confirmed external VAT does not appear exactly in customer PDF.');
}
$external['snapshot']['commercial_breakdown']['sale_incl_vat']='151.26';
rejects(fn()=>$render->invoke(null,$external));
echo "ISSUED_QUOTATION_PDF_DISPATCH_GUARD=PASS\n";
