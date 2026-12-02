<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Crm/OfficeOrderNumbers.php';
use Brebo\Office\Crm\OfficeOrderNumbers as N;
if (!in_array('sqlite',PDO::getAvailableDrivers(),true)) {
    echo "SKIP: sqlite unavailable\n";
    exit(0);
}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE office_order_number_series (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    calculation_id INTEGER UNIQUE,
    direct_project_id INTEGER UNIQUE,
    quotation_id INTEGER UNIQUE,
    CHECK ((calculation_id IS NOT NULL)+(direct_project_id IS NOT NULL)+(quotation_id IS NOT NULL)=1)
)');
$db->exec('CREATE TABLE office_quotation_versions(quotation_id INTEGER,version INTEGER,PRIMARY KEY(quotation_id,version))');
$db->exec('INSERT INTO office_quotation_versions VALUES (30,2),(31,3)');
$db->beginTransaction();
N::reserve($db,'calculation_id',23);
N::reserveQuotation($db,30);
N::reserve($db,'direct_project_id',77);
$db->commit();
$q=$db->query('SELECT id,calculation_id,direct_project_id,quotation_id FROM office_order_number_series ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
if (count($q)!==3 || (int)$q[0]['calculation_id']!==23 || (int)$q[1]['quotation_id']!==30 || (int)$q[2]['direct_project_id']!==77) {
    throw new RuntimeException('Shared C/O/G series order is incorrect');
}
if (N::quotation($db,30,3)!==null) throw new RuntimeException('Offertenummer zonder eigen versie');
if (N::quotation($db,30,2)!=='O-000002-02' || N::directAward($db,77)!=='G-000003-01'
    || N::format('C',1,1)!=='C-000001-01') {
    throw new RuntimeException('Shared C/O/G formatting is incorrect');
}
try { N::reserveQuotation($db,31); throw new RuntimeException('Missing transaction guard'); }
catch (DomainException $ok) {}
$db->beginTransaction();
try { N::reserveQuotation($db,30); throw new RuntimeException('Missing duplicate quotation guard'); }
catch (PDOException $ok) {}
$db->rollBack();
if (N::quotation($db,30,2)!=='O-000002-02') throw new RuntimeException('Quotation number changed');
echo "PASS C/O/G shared number series\n";
