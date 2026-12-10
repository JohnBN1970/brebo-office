<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Calculation/OfficeAcceptedQuotationCalculationGuard.php';
use Brebo\Office\Calculation\OfficeAcceptedQuotationCalculationGuard;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_quotations(id INTEGER PRIMARY KEY, opportunity_id INTEGER, calculation_id INTEGER, calculation_version INTEGER, version INTEGER, status TEXT);
CREATE TABLE calculations(id INTEGER PRIMARY KEY,office_calculation_id INTEGER);
CREATE TABLE calculation_versions(id INTEGER PRIMARY KEY,calculation_id INTEGER,version_no INTEGER);
CREATE TABLE office_order_quotation_numbers(quotation_id INTEGER,quotation_version INTEGER,series_id INTEGER,calculation_version INTEGER);
CREATE TABLE office_order_number_series(id INTEGER PRIMARY KEY,calculation_id INTEGER);
INSERT INTO office_order_number_series VALUES(123,102),(124,101);
INSERT INTO office_order_quotation_numbers VALUES(2,3,123,2);
INSERT INTO calculations VALUES(1,101),(2,102);
INSERT INTO calculation_versions VALUES(1,1,1),(2,2,1),(3,2,2);
INSERT INTO office_quotations VALUES(1,7,101,1,1,'sent'),(2,7,102,2,3,'accepted'),(3,8,102,2,3,'accepted'),(4,7,102,9,1,'accepted');");
$guard=new OfficeAcceptedQuotationCalculationGuard($db);
$valid=['quotation_id'=>2,'quotation_version'=>3,'crm_opportunity_id'=>'7','calculation_id'=>102,'calculation_version'=>2];
$reject=static function(array $input)use($guard):void{
    try{$guard->assertMatches($input);}catch(DomainException $e){return;}
    throw new RuntimeException('Invalid acceptance was allowed');
};
$reject($valid);
$db->beginTransaction();
$guard->assertMatches($valid);
foreach ([['quotation_id'=>1],['quotation_id'=>3],['quotation_version'=>2],['calculation_id'=>101],['calculation_version'=>1],['quotation_id'=>4,'quotation_version'=>1,'calculation_version'=>9]] as $change) $reject(array_replace($valid,$change));
$db->exec('UPDATE office_order_quotation_numbers SET series_id=124');
$reject($valid);
$db->exec('UPDATE office_order_quotation_numbers SET series_id=123, calculation_version=1');
$reject($valid);
$db->exec('DELETE FROM office_order_quotation_numbers');
$reject($valid);
$db->rollBack();
echo "Accepted quotation guard PASS\n";
