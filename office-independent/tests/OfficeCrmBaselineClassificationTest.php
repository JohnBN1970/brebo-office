<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Crm/OfficeCrmRelationClassification.php';
require_once __DIR__.'/../src/Crm/OfficeCrmLeadConversionReport.php';
use Brebo\Office\Crm\OfficeCrmRelationClassification as Classification;
use Brebo\Office\Crm\OfficeCrmLeadConversionReport as Report;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_crm_relation_roles(relation_id INTEGER,role_code TEXT);
CREATE TABLE office_crm_leads(relation_id INTEGER,stage TEXT,received_at TEXT,converted_opportunity_id INTEGER);
CREATE TABLE office_crm_opportunities(relation_id INTEGER,stage TEXT);
INSERT INTO office_crm_relation_roles VALUES(1,'supplier'),(2,'customer'),(2,'supplier'),(3,'prospect');
INSERT INTO office_crm_leads VALUES(1,'rejected','2026-01-01',NULL),(2,'converted','2026-01-01',5),(4,'junk','2026-01-01',NULL);
INSERT INTO office_crm_opportunities VALUES(2,'lost'),(5,'lost');");
function verify(bool $ok):void {if(!$ok)throw new RuntimeException('CRM baseline assertion failed');}
verify(Classification::forRelation($db,1)===['classification'=>'Geïnteresseerde','also_supplier'=>true]);
verify(Classification::forRelation($db,2)===['classification'=>'Klant','also_supplier'=>true]);
verify(Classification::forRelation($db,3)['classification']===null);
verify(Classification::forRelation($db,5)['classification']==='Geïnteresseerde');
verify(Report::forReceivedYear($db,2026)===['leads'=>2,'converted'=>1,'rejected'=>1,'conversion_percent'=>50.0]);
$db->exec("UPDATE office_crm_leads SET stage='new' WHERE stage='junk'");
verify(Report::forReceivedYear($db,2026)['leads']===3);
echo "CRM_BASELINE_CLASSIFICATION=PASS\n";
