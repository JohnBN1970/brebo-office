<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceInput.php';
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceTwinqExport.php';

use Brebo\Office\Maintenance\OfficeMaintenanceInput;
use Brebo\Office\Maintenance\OfficeMaintenanceTwinqExport as Export;

$checks = 0;
$check = static function(bool $truth, string $message) use (&$checks): void {
    $checks++;
    if (!$truth) throw new RuntimeException('TWINQ_XML: '.$message);
};
$reject = static function(callable $fn, string $message) use ($check): void {
    try { $fn(); } catch (InvalidArgumentException $e) { $check(true, $message); return; }
    $check(false, $message);
};

$d = OfficeMaintenanceInput::defaults(2026);
$d['settings']['horizon'] = 10; // future 2070 must not be silently omitted
$d['elements'] = [
    [
        'id'=>'gevel','code'=>'210101','classification'=>'210101',
        'name'=>'Gevelconstructie metselwerk','zone'=>'Gevel & poort',
        'quantity'=>6,'unit'=>'m2',
    ],
    [
        'id'=>'boei','code'=>'462102','classification'=>'462102',
        'name'=>'Buitenschilderwerk boeiboord <hout>','zone'=>'',
        'quantity'=>7.5,'unit'=>'m2',
    ],
];
$d['measures'] = [
    [
        'id'=>'vervangen','element_id'=>'gevel','description'=>'Vervangen metselwerk',
        'quantity'=>6,'unit'=>'m2','unit_cost_cents'=>94500,'vat_bps'=>2100,
        'first_year'=>2051,'cycle_years'=>0,'source'=>'Fictieve raming',
    ],
    [
        'id'=>'schilderen','element_id'=>'boei','description'=>'Vervangen schilderwerk & dekkend',
        'quantity'=>7.5,'unit'=>'m2','unit_cost_cents'=>12500,'vat_bps'=>900,
        'first_year'=>2070,'cycle_years'=>36,'source'=>'Fictieve raming',
    ],
];
$d = OfficeMaintenanceInput::validate($d);
$options = [
    'twinq_objectcode'=>'toon', 'twinq_fund_default'=>'10 - Verhuurder',
    'twinq_funds'=>['schilderen'=>'20 - Huurder'],
];
$xml = Export::render($d, $options);
$check(str_starts_with($xml, '<?xml version="1.0" encoding="utf-8"?>')
    && str_contains($xml,'msdata:MainDataTable="TTWinq"')
    && str_contains($xml,'xmlns:xs="http://www.w3.org/2001/XMLSchema"'),
    'DataSet wrapper matches supplied Twinq XML schema');
$check(substr_count($xml,'<TTWinq>') === 2, 'one row per measure, not per recurrence');
$check(str_contains($xml,'<prijs>6860.7000</prijs>')
    && str_contains($xml,'<han_prijs>945.00</han_prijs>')
    && str_contains($xml,'<han_hvhreken>6.0000</han_hvhreken>'),
    '21% high-VAT amount derives from rate and quantity as in supplied export');
$check(str_contains($xml,'<prijs>1021.8750</prijs>')
    && str_contains($xml,'<han_prijs>125.00</han_prijs>')
    && str_contains($xml,'<han_hvhreken>7.5000</han_hvhreken>'),
    '9% low-VAT amount retains fourth decimal rather than rounding to whole cents');
$check(str_contains($xml,'<han_btwtarief>H</han_btwtarief>')
    && str_contains($xml,'<han_btwtarief>L</han_btwtarief>'),
    'both sampled Twinq VAT codes');
$check(str_contains($xml,'<Startjaar>2051</Startjaar>')
    && str_contains($xml,'<Startjaar>2070</Startjaar>')
    && str_contains($xml,'<cyclus>36</cyclus>')
    && str_contains($xml,'<cyclus>0</cyclus>'),
    'years outside the 10-year horizon and cycles retained without recurrence duplication');
$check(str_contains($xml,'<han_fonds>10 - Verhuurder</han_fonds>')
    && str_contains($xml,'<han_fonds>20 - Huurder</han_fonds>'),
    'user-assigned funds per measure');
$check(str_contains($xml,'<groepscode>21</groepscode>')
    && str_contains($xml,'<cod_oms>Buitenwanden</cod_oms>')
    && str_contains($xml,'<groepscode>46</groepscode>'),
    'sampled main codes and labels retained');
$check(str_contains($xml,'Gevel &amp; poort')
    && str_contains($xml,'&lt;hout&gt;')
    && str_contains($xml,'schilderwerk &amp; dekkend')
    && !str_contains($xml,'<ele_pk>') && !str_contains($xml,'<han_pk>'),
    'XML escaping and no invented Hobs database IDs');
$check(str_contains($xml,'<Locatie />'), 'empty locations use sample-compatible self-closing elements');
if (function_exists('simplexml_load_string')) {
    $parsed = simplexml_load_string($xml);
    $check($parsed !== false && count($parsed->TTWinq) === 2,
        'generated DataSet is well-formed XML with two records');
}
$check($xml === Export::render($d,$options), 'repeat download deterministic for unchanged dossier');

$reject(static fn()=>Export::render($d,array_replace($options,['twinq_objectcode'=>''])),
    'missing external objectcode rejected');
$reject(static fn()=>Export::render($d,array_replace($options,['twinq_objectcode'=>'<xml>'])),
    'invalid objectcode rejected');
$reject(static fn()=>Export::render($d,array_replace($options,['twinq_fund_default'=>''])),
    'missing fund selection rejected');
$reject(static fn()=>Export::render($d,array_replace($options,['twinq_funds'=>['unknown'=>'20 - Huurder']])),
    'foreign measure fund rejected');
$reject(static fn()=>Export::render($d,array_replace($options,['twinq_funds'=>['schilderen'=>'70 - onbestaand']])),
    'foreign fund code rejected');
$broken=$d;
$broken['elements'][0]['classification']='geen-code';
$reject(static fn()=>Export::render($broken,$options), 'unclassified building cannot be mapped silently');
$broken=$d;
$broken['measures'][0]['vat_bps']=0;
$reject(static fn()=>Export::render($broken,$options), 'VAT codes not proven by sample rejected');
$broken=$d;
$broken['measures'][0]['unit_cost_cents']=0;
$reject(static fn()=>Export::render($broken,$options), 'missing estimate rejected');
$broken=$d;
$broken['measures']=[];
$reject(static fn()=>Export::render($broken,$options), 'empty exports rejected');
$broken=$d;
$broken['measures'][0]['description']="Bad\x01XML";
$reject(static fn()=>Export::render($broken,$options), 'invalid XML characters rejected');

$controller=file_get_contents(dirname(__DIR__).'/public/office-maintenance.php');
$view=file_get_contents(dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceView.php');
$check(is_string($controller)
    && str_contains($controller, "if (\$action === 'export_twinq')")
    && str_contains($controller,'OfficeMaintenanceTwinqExport::render')
    && str_contains($controller,'csrf_token')
    && str_contains($controller,'Revisieconflict'),
    'existing authenticated CSRF/revision controller wraps download');
$check(is_string($view)
    && str_contains($view,'name="twinq_objectcode"')
    && str_contains($view,'name="twinq_fund_default"')
    && str_contains($view,'twinq_funds[')
    && str_contains($view,'Twinq XML downloaden'),
    'report screen allows explicit objectcode and fund mapping');
echo "MJOP_TWINQ_XML_EXPORT_CONTRACTS_PASS checks=".$checks."\n";
