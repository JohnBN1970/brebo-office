<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Crm/OfficeCrmFunnel.php';
require_once __DIR__.'/../src/Crm/OfficeCrmStageHistoryView.php';
use Brebo\Office\Crm\OfficeCrmStageHistoryView;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,username TEXT);
CREATE TABLE office_crm_lead_events(id INTEGER PRIMARY KEY,lead_id INTEGER,old_stage TEXT,new_stage TEXT,created_at TEXT,actor_operator_id TEXT);
CREATE TABLE office_crm_opportunity_stage_events(id INTEGER PRIMARY KEY,opportunity_id INTEGER,old_stage TEXT,new_stage TEXT,created_at TEXT,actor_operator_id INTEGER);
INSERT INTO office_operator_accounts VALUES(1,'<test>');
INSERT INTO office_crm_lead_events VALUES(1,7,'contacted','qualified','2026-11-29 10:00:00','1'),(2,8,'new','junk','2026-11-29 11:00:00','1');
INSERT INTO office_crm_opportunity_stage_events VALUES(1,7,'proposal','negotiation','2026-11-29 12:00:00',1);");
$lead=OfficeCrmStageHistoryView::render($db,7,true);
$deal=OfficeCrmStageHistoryView::render($db,7,false);
foreach (['<details>','Gekwalificeerd','In behandeling','&lt;test&gt;','2026-11-29 10:00:00'] as $needle) if (!str_contains($lead,$needle)) throw new RuntimeException('Missing lead history: '.$needle);
if (str_contains($lead,'Junk')||str_contains($lead,'<test>')) throw new RuntimeException('History scope or escaping failed');
foreach (['Offerte','Onderhandeling','2026-11-29 12:00:00'] as $needle) if (!str_contains($deal,$needle)) throw new RuntimeException('Missing deal history: '.$needle);
if (!str_contains(OfficeCrmStageHistoryView::render($db,99,false),'Geen geregistreerde fasehistorie')) throw new RuntimeException('Empty history failed');
echo "CRM_STAGE_HISTORY_VIEW=PASS\n";
