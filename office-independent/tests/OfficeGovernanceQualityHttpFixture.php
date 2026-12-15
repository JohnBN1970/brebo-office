<?php
declare(strict_types=1);
// Only the disposable MariaDB fixture; never a configured Office database.
$dsn=getenv('GOVERNANCE_QUALITY_TEST_DSN');
$user=getenv('GOVERNANCE_QUALITY_TEST_USER');
$password=getenv('GOVERNANCE_QUALITY_TEST_PASSWORD');
if (PHP_SAPI!=='cli' || $dsn!=='mysql:host=127.0.0.1;port=3306;dbname=governance_quality_ci;charset=utf8mb4'
    || $user!=='quality_ci' || $password!=='quality_ci_fixture' || !in_array($argv[1]??'', ['seed','seed-drawings','verify'], true)) {
    throw new RuntimeException('DISPOSABLE_QUALITY_FIXTURE_REQUIRED');
}
$db=new PDO($dsn,$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if ($db->query('SELECT DATABASE()')->fetchColumn()!=='governance_quality_ci') throw new RuntimeException('FIXTURE_SCOPE');
$root=dirname(__DIR__);
require_once $root.'/src/Governance/OfficeGovernanceSchema.php';
require_once $root.'/src/Documents/OfficeDocumentRegistry.php';
use Brebo\Office\Governance\OfficeGovernanceSchema;
use Brebo\Office\Documents\OfficeDocumentRegistry;
$check=static function(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo 'PASS '.$label.PHP_EOL;
};
if ($argv[1]==='seed') {
    if ($db->query('SHOW TABLES')->fetchColumn()!==false) throw new RuntimeException('FIXTURE_NOT_EMPTY');
    foreach ([
        'CREATE TABLE office_operator_accounts (id VARCHAR(128) PRIMARY KEY,username VARCHAR(128),active INTEGER NOT NULL,can_edit_crm INTEGER NOT NULL DEFAULT 0)',
        'CREATE TABLE office_operator_sessions (token_hash CHAR(64) PRIMARY KEY,operator_id VARCHAR(128),expires_at DATETIME,revoked_at DATETIME NULL)',
        'CREATE TABLE office_module_permissions (operator_id VARCHAR(128),module VARCHAR(32),permission VARCHAR(32),PRIMARY KEY(operator_id,module,permission))',
        'CREATE TABLE office_projects (id BIGINT UNSIGNED PRIMARY KEY,title VARCHAR(128)) ENGINE=InnoDB',
        'CREATE TABLE office_buildings (id BIGINT UNSIGNED PRIMARY KEY,building_name VARCHAR(128)) ENGINE=InnoDB',
        'CREATE TABLE office_project_memberships (project_id BIGINT UNSIGNED,operator_id VARCHAR(128),permission VARCHAR(32))',
        'CREATE TABLE office_project_buildings (project_id BIGINT UNSIGNED,building_id BIGINT UNSIGNED,PRIMARY KEY(project_id,building_id)) ENGINE=InnoDB',
        'CREATE TABLE office_inspections (id BIGINT PRIMARY KEY,project_id BIGINT,building_id BIGINT)',
        'CREATE TABLE office_inspection_findings (id BIGINT PRIMARY KEY,inspection_id BIGINT,observation VARCHAR(128))',
        'CREATE TABLE office_building_dwellings (id BIGINT PRIMARY KEY,building_id BIGINT,dwelling_code VARCHAR(32),house_number VARCHAR(32),active INTEGER)',
        'CREATE TABLE office_building_dwelling_rooms (id BIGINT PRIMARY KEY,dwelling_id BIGINT,room_name VARCHAR(128),room_code VARCHAR(32),active INTEGER)',
    ] as $sql) $db->exec($sql);
    foreach (OfficeGovernanceSchema::statements('mysql') as $sql) $db->exec($sql);
    foreach (OfficeDocumentRegistry::schema() as $sql) $db->exec($sql);
    foreach (['office-test-restpoint-photos-schema-review.sql','office-test-restpoint-document-markers-schema-review.sql'] as $name) {
        $raw=file_get_contents($root.'/deployment/hostinger/sql/'.$name);
        if (!is_string($raw)) throw new RuntimeException('FIXTURE_DDL_MISSING');
        $raw=preg_replace('/^--.*$/m','',$raw);
        foreach (explode(';',$raw) as $sql) if (trim($sql)!=='') $db->exec($sql);
    }
    $db->exec("INSERT INTO office_projects VALUES (10,'CI Quality A'),(20,'CI Quality B')");
    $db->exec("INSERT INTO office_buildings VALUES (100,'CI Building A'),(200,'CI Building B')");
    $db->exec("INSERT INTO office_project_buildings VALUES (10,100),(20,200)");
    $db->exec("INSERT INTO office_inspections VALUES (1,10,100),(2,20,200)");
    $db->exec("INSERT INTO office_inspection_findings VALUES (1,1,'CI finding A'),(2,2,'CI finding B')");
    $db->exec("INSERT INTO office_building_dwellings VALUES (11,100,'A1','1',1),(22,200,'B1','2',1)");
    $db->exec("INSERT INTO office_building_dwelling_rooms VALUES (111,11,'Room A','A',1),(222,22,'Room B','B',1)");
    $a=$db->prepare('INSERT INTO office_operator_accounts(id,username,active) VALUES (?,?,1)');
    $m=$db->prepare('INSERT INTO office_project_memberships VALUES (?,?,?)');
    $g=$db->prepare("INSERT INTO office_module_permissions VALUES (?,'quality',?)");
    $s=$db->prepare('INSERT INTO office_operator_sessions VALUES (?,?,?,NULL)');
    foreach (['101'=>['Maker',10,'manage',['read','write']], '102'=>['Reviewer',10,'manage',['read','write','approve']], '103'=>['Reader',10,'read',['read']], '104'=>['Other project',20,'manage',['read','write','approve']]] as $id=>$row) {
        $id=(string)$id;
        $a->execute([$id,$row[0]]);$m->execute([$row[1],$id,$row[2]]);
        foreach($row[3] as $permission) $g->execute([$id,$permission]);
        $s->execute([hash('sha256',hash('sha256',$id)),$id,gmdate('Y-m-d H:i:s',time()+3600)]);
    }
    echo "QUALITY_HTTP_FIXTURE_READY\n";
    exit;
}
if ($argv[1]==='seed-drawings') {
    // Fixture-only binary generated in Python; never accept arbitrary live paths.
    $dir=realpath($argv[2]??'');
    if (!is_string($dir) || !preg_match('~^/tmp/office-quality-http-[A-Za-z0-9_-]+$~D',$dir)
        || !is_file($dir.'/fixture.pdf') || is_link($dir.'/fixture.pdf') || is_link($dir.'/private')
        || (int)$db->query('SELECT COUNT(*) FROM office_documents')->fetchColumn()!==0) throw new RuntimeException('DRAWING_FIXTURE_SCOPE');
    require_once $root.'/src/Documents/OfficePrivateFileStorage.php';
    $storage=new \Brebo\Office\Documents\OfficePrivateFileStorage($dir.'/private');
    $stored=$storage->put($dir.'/fixture.pdf');
    $registry=new OfficeDocumentRegistry($db);
    $ids=[];
    foreach (['own'=>['CI Drawing A',[10]],'foreign'=>['CI Drawing B',[20]],'mixed'=>['CI Restricted Drawing',[10,20]]] as $key=>[$title,$projects]) {
        $id=$registry->register($stored,$title,'fixture.pdf','application/pdf','quality_ci_fixture');
        foreach($projects as $project) $registry->attachContext($id,'project',(string)$project,'origin');
        $ids[$key]=$id;
    }
    echo json_encode($ids,JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}
$rows=$db->query('SELECT * FROM office_quality_checks ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$check(count($rows)===2,'two records only; rejected and replayed requests do not create extras');
[$quality,$restpoint]=$rows;
$check($quality['status']==='accepted' && (int)$quality['revision']===4 && $quality['updated_by']==='102','quality lifecycle persisted with reviewer');
$qp=json_decode($quality['payload_json'],true,32,JSON_THROW_ON_ERROR);
$check($qp['blocks_release']===false && $qp['evidence']==='CI evidence' && $qp['inspection_finding_id']===1,'quality evidence and inspection context retained');
$rp=json_decode($restpoint['payload_json'],true,32,JSON_THROW_ON_ERROR);
$check($restpoint['status']==='accepted' && (int)$restpoint['revision']===4 && $restpoint['updated_by']==='102' && $rp['record_kind']==='restpunt' && $rp['dwelling_id']===11 && $rp['room_id']===111,'restpoint lifecycle and location retained');
$check((int)$db->query('SELECT COUNT(*) FROM office_governance_audit')->fetchColumn()===8,'one immutable audit revision per successful mutation');
$check((int)$db->query('SELECT COUNT(*) FROM office_governance_commands')->fetchColumn()===8,'exact command deduplication');
$photos=$db->query('SELECT p.restpoint_id,p.photo_role,p.created_by,d.mime_type,o.storage_provider,o.sha256,c.context_id,c.context_type FROM office_restpoint_photos p JOIN office_documents d ON d.id=p.document_id JOIN office_document_originals o ON o.id=d.original_id JOIN office_document_contexts c ON c.document_id=d.id ORDER BY p.id')->fetchAll(PDO::FETCH_ASSOC);
$check(count($photos)===3 && array_column($photos,'photo_role')===['before','after','review'] && array_column($photos,'created_by')===['101','101','102'],'three correctly attributed photo roles');
foreach($photos as $photo) $check((int)$photo['restpoint_id']===(int)$restpoint['id'] && $photo['mime_type']==='image/png' && $photo['storage_provider']==='office_private' && $photo['context_type']==='project' && $photo['context_id']==='10','canonical private project document link');
$check((int)$db->query('SELECT COUNT(*) FROM office_documents')->fetchColumn()===6 && (int)$db->query('SELECT COUNT(*) FROM office_document_originals')->fetchColumn()===2,'no invalid upload documents; immutable identical binary deduplicated');
$markers=$db->query('SELECT m.*,d.mime_type,d.title,d.original_id AS source_original FROM office_restpoint_document_markers m JOIN office_documents d ON d.id=m.document_id ORDER BY m.id')->fetchAll(PDO::FETCH_ASSOC);
$check(count($markers)===3,'only authorized photo and two PDF page markers persisted');
[$photoMarker,$pageOne,$pageTwo]=$markers;
$check($photoMarker['mime_type']==='image/png' && (int)$photoMarker['revision']===3 && (int)$photoMarker['active']===0 && (int)$photoMarker['x_millionths']===400000 && (int)$photoMarker['y_millionths']===500000,'photo marker create move remove preserves final coordinates and history');
foreach ([$pageOne,$pageTwo] as $marker) $check($marker['mime_type']==='application/pdf' && $marker['title']==='CI Drawing A' && (int)$marker['original_id']===(int)$marker['source_original'] && (int)$marker['restpoint_id']===(int)$restpoint['id'],'PDF marker bound to exact authorized original and restpoint');
$check((int)$pageOne['page_number']===1 && (int)$pageOne['revision']===1 && (int)$pageOne['active']===1 && (int)$pageOne['x_millionths']===120000 && (int)$pageOne['y_millionths']===230000,'page one remains active and unaffected by page two mutations');
$check((int)$pageTwo['page_number']===2 && (int)$pageTwo['revision']===3 && (int)$pageTwo['active']===0 && (int)$pageTwo['x_millionths']===650000 && (int)$pageTwo['y_millionths']===750000,'page two marker move and removal preserve coordinates');
$q=$db->prepare('SELECT event_type FROM office_restpoint_document_marker_events WHERE marker_id=? ORDER BY revision');
foreach ([[$photoMarker,['created','moved','removed']],[$pageOne,['created']],[$pageTwo,['created','moved','removed']]] as [$marker,$expected]) {
    $q->execute([$marker['id']]);
    $check($q->fetchAll(PDO::FETCH_COLUMN)===$expected,'marker event revisions exact');
}
$check((int)$db->query('SELECT COUNT(*) FROM office_restpoint_document_marker_events')->fetchColumn()===7,'no unauthorized or stale marker audit events');
echo "QUALITY_PDF_MARKER_PERSISTENCE=PASS\n";
echo "QUALITY_RESTPOINT_PERSISTENCE=PASS\n";
