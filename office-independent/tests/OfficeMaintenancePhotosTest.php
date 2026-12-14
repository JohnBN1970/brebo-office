<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenancePhotos.php';

use Brebo\Office\Documents\OfficePrivateFileStorage;
use Brebo\Office\Maintenance\OfficeMaintenancePhotos;

// Small, generated, non-personal RGB image; no GD/Pillow requirement for this test.
const MAINTENANCE_PHOTO_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAABAAAAAMCAIAAADkharWAAAAF0lEQVR4nGMM61vMQApgIkn1qIYRpAEAnMIBn2J9FdkAAAAASUVORK5CYII=';
const MAINTENANCE_PHOTO_PROGRESSIVE_BASE64 = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wgARCAAMABADASIAAhEBAxEB/8QAFAABAAAAAAAAAAAAAAAAAAAAAP/EABQBAQAAAAAAAAAAAAAAAAAAAAT/2gAMAwEAAhADEAAAAQSH/8QAFBABAAAAAAAAAAAAAAAAAAAAIP/aAAgBAQABBQIf/8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAwEBPwF//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPwF//8QAFBABAAAAAAAAAAAAAAAAAAAAIP/aAAgBAQAGPwIf/8QAFBABAAAAAAAAAAAAAAAAAAAAIP/aAAgBAQABPyEf/9oADAMBAAIAAwAAABAH/8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAwEBPxB//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPxB//8QAFBABAAAAAAAAAAAAAAAAAAAAIP/aAAgBAQABPxAf/9k=';

$photoChecks = 0;
function photoCheck(bool $ok, string $message): void
{
    global $photoChecks;
    $photoChecks++;
    if (!$ok) throw new RuntimeException($message);
}
function photoReject(callable $fn, string $message, ?string $diagnostic = null): void
{
    try { $fn(); } catch (DomainException $error) {
        photoCheck($diagnostic === null || str_contains($error->getMessage(), $diagnostic), $message.' (diagnostic)');
        return;
    }
    throw new RuntimeException('Expected rejection: '.$message);
}
function photoDatabase(): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    foreach ([
        'CREATE TABLE office_buildings (id INTEGER PRIMARY KEY,building_name TEXT,street_address TEXT,postal_code TEXT,city TEXT,active INTEGER)',
        'CREATE TABLE office_operator_accounts (id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER)',
        'CREATE TABLE office_projects (id INTEGER PRIMARY KEY)',
        'CREATE TABLE office_project_buildings (project_id INTEGER,building_id INTEGER)',
        'CREATE TABLE office_project_memberships (project_id INTEGER,operator_id INTEGER,permission TEXT)',
        'CREATE TABLE office_building_register_grants (building_id INTEGER,operator_id INTEGER)',
        'CREATE TABLE office_document_originals (id INTEGER PRIMARY KEY,sha256 TEXT,storage_provider TEXT,storage_key TEXT,byte_size INTEGER)',
        'CREATE TABLE office_documents (id INTEGER PRIMARY KEY,original_id INTEGER,mime_type TEXT,lifecycle_status TEXT)',
        'CREATE TABLE office_document_contexts (document_id INTEGER,context_type TEXT,context_id TEXT)',
    ] as $sql) $db->exec($sql);
    $db->exec("INSERT INTO office_buildings VALUES (10,'CI A','Test 1','0000AA','Teststad',1),(20,'CI B','Test 2','0000AA','Teststad',1),(30,'CI inactive','Test 3','0000AA','Teststad',0)");
    $db->exec('INSERT INTO office_operator_accounts VALUES (1,1,1),(2,1,0),(3,1,1),(4,0,1),(5,1,0)');
    $db->exec('INSERT INTO office_projects VALUES (100),(200),(300)');
    $db->exec('INSERT INTO office_project_buildings VALUES (100,10),(200,20),(300,30)');
    $db->exec("INSERT INTO office_project_memberships VALUES (100,1,'manage'),(200,1,'manage'),(300,1,'manage'),(100,2,'read'),(200,3,'manage'),(100,4,'manage')");
    $db->exec('INSERT INTO office_building_register_grants VALUES (10,5)');
    return $db;
}
function photoDocument(PDO $db, OfficePrivateFileStorage $storage, string $root, int $id, string $bytes, string $mime = 'image/jpeg', array $contexts = [['building','10']]): array
{
    $source = tempnam($root, 'fixture-');
    if ($source === false) throw new RuntimeException('Photo fixture unavailable.');
    try { file_put_contents($source, $bytes); $stored = $storage->put($source); } finally { @unlink($source); }
    $find = $db->prepare('SELECT id FROM office_document_originals WHERE sha256=?');
    $find->execute([$stored['sha256']]);
    $originalId = $find->fetchColumn();
    if ($originalId === false) {
        $insert = $db->prepare('INSERT INTO office_document_originals (sha256,storage_provider,storage_key,byte_size) VALUES (?,?,?,?)');
        $insert->execute([$stored['sha256'], $stored['storage_provider'], $stored['storage_key'], $stored['size']]);
        $originalId = (int)$db->lastInsertId();
    }
    $db->prepare("INSERT INTO office_documents VALUES (?,?,?,'active')")->execute([$id, $originalId, $mime]);
    foreach ($contexts as [$type,$contextId]) $db->prepare('INSERT INTO office_document_contexts VALUES (?,?,?)')->execute([$id,$type,$contextId]);
    return $stored + ['original_id'=>(int)$originalId];
}
function photoDossier(mixed $documentId = 101): array
{
    return ['defects'=>[['id'=>'defect-a','element_id'=>'element-a','description'=>'Beschadigde verflaag','photo_document_id'=>$documentId,'photo_caption'=>'Oostgevel · detail vóór herstel']]];
}
/** Valid JPEG COM segments make a large fixture without needing image libraries. */
function photoJpegWithComments(string $jpeg, int $size): string
{
    $comments = '';
    while (strlen($jpeg) + strlen($comments) < $size) {
        $payload = min(65533, max(0, $size - strlen($jpeg) - strlen($comments) - 4));
        $comments .= "\xff\xfe".pack('n', $payload + 2).str_repeat('C', $payload);
    }
    return substr($jpeg, 0, 2).$comments.substr($jpeg, 2);
}
function photoRemoveTree(string $directory): void
{
    foreach (new FilesystemIterator($directory) as $entry) {
        if ($entry->isDir() && !$entry->isLink()) photoRemoveTree($entry->getPathname()); else unlink($entry->getPathname());
    }
    rmdir($directory);
}

$root = sys_get_temp_dir().'/brebo-maintenance-photos-'.bin2hex(random_bytes(6));
if (!mkdir($root, 0700)) throw new RuntimeException('Photo test directory unavailable.');
$priorStorage = getenv('OFFICE_DOCUMENT_STORAGE_ROOT');
$priorGrants = getenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED');
putenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED');
putenv('OFFICE_DOCUMENT_STORAGE_ROOT='.$root);

try {
    $db = photoDatabase();
    $storage = new OfficePrivateFileStorage($root);
    $service = new OfficeMaintenancePhotos($db);
    $jpeg = file_get_contents(__DIR__.'/fixtures/office-maintenance-photo.jpg');
    $png = base64_decode(MAINTENANCE_PHOTO_PNG_BASE64, true);
    photoCheck(is_string($jpeg) && is_string($png), 'Embedded fixtures decode.');
    $original = photoDocument($db, $storage, $root, 101, $jpeg);
    $source = $service->inspectionPhoto(1,10,101);
    photoCheck($source['document_id'] === 101 && OfficeMaintenancePhotos::decode($source) === $jpeg, 'Unlinked inspection photo uses verified existing original.');
    photoCheck(OfficeMaintenancePhotos::decode($service->inspectionPhoto(2,10,101)) === $jpeg, 'Read-only building member can inspect the authorized photo.');
    photoReject(fn()=>$service->inspectionPhoto(3,10,101), 'Foreign building access denied before source read.');
    photoReject(fn()=>$service->inspectionPhoto(1,20,101), 'Photo cannot cross building context even for manager of both.');
    photoReject(fn()=>$service->inspectionPhoto(1,10,0), 'Invalid photo identity rejected.');
    photoReject(fn()=>$service->inspectionPhoto(1,10,999999), 'Unknown photo rejected.');
    $plan = ['selected_element_ids'=>['element-a']];
    $dossier = photoDossier();
    $photos = $service->capture(1, 10, $dossier, $plan, true);
    photoCheck(count($photos) === 1 && $photos[0]['status'] === 'ready', 'Selected authorized photo captured.');
    $frozen = $photos[0];
    photoCheck($frozen['document_id'] === 101 && $frozen['defect_id'] === 'defect-a', 'Photo retains document and defect identities.');
    photoCheck($frozen['caption'] === 'Oostgevel · detail vóór herstel', 'Caption retained verbatim.');
    photoCheck($frozen['width'] === 16 && $frozen['height'] === 12 && $frozen['mime_type'] === 'image/jpeg', 'JPEG dimensions/type are measured server-side.');
    photoCheck($frozen['sha256'] === hash('sha256', $jpeg) && $frozen['original_sha256'] === $original['sha256'], 'Hashes cover actual original and frozen bytes.');
    photoCheck(OfficeMaintenancePhotos::decode($frozen) === $jpeg, 'JPEG captures losslessly without GD.');
    $progressive = base64_decode(MAINTENANCE_PHOTO_PROGRESSIVE_BASE64,true);
    photoDocument($db,$storage,$root,118,$progressive);
    photoCheck(OfficeMaintenancePhotos::decode($service->capture(1,10,photoDossier(118),$plan,true)[0]) === $progressive, 'Standard progressive JPEG with multiple scans remains usable without GD.');
    photoCheck(!isset($frozen['path'], $frozen['storage_key'], $frozen['bytes']), 'Snapshot exposes no storage path or unencoded binary.');
    photoCheck($service->capture(2, 10, $dossier, $plan, true)[0]['status'] === 'ready', 'Existing read-only building permission can preview.');

    foreach ([[3,10],[4,10],[1,30],[0,10],[1,0]] as [$actor,$building]) {
        photoReject(fn()=>$service->capture($actor,$building,$dossier,$plan), 'Building ACL/inactive identity rejected.', 'niet toegankelijk');
    }
    photoReject(fn()=>$service->capture(5,10,$dossier,$plan), 'Register grant requires existing gate.');
    putenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED=enabled');
    photoCheck($service->capture(5,10,$dossier,$plan,true)[0]['status'] === 'ready', 'Existing register read grant is respected.');
    putenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED');
    photoReject(fn()=>$service->capture(1,10,$dossier,[]), 'Missing report selection never defaults to all photos.');
    photoCheck($service->capture(1,10,$dossier,['selected_element_ids'=>[]],true) === [], 'Empty selection captures no photographs.');

    foreach ([
        102=>[['building','20']],
        103=>[['building','10'],['building','20']],
        104=>[['building','10'],['project','100']],
        105=>[['project','100']],
        106=>[],
        107=>[['building','010']],
    ] as $id=>$contexts) {
        photoDocument($db,$storage,$root,$id,$jpeg,'image/jpeg',$contexts);
        photoReject(fn()=>$service->inspectionPhoto(1,10,$id), 'Wrong/shared/missing context denied in inspection source.');
        $result = $service->capture(1,10,photoDossier($id),$plan);
        photoCheck($result[0]['status'] === 'unavailable' && !isset($result[0]['data_base64']), 'Wrong/shared/missing context never yields image bytes: '.$id);
        photoReject(fn()=>$service->capture(1,10,photoDossier($id),$plan,true), 'Wrong/shared context blocks issuance: '.$id);
    }
    photoDocument($db,$storage,$root,108,$jpeg,'image/jpeg',[['building','10'],['building','10']]);
    photoCheck($service->capture(1,10,photoDossier(108),$plan,true)[0]['status'] === 'ready', 'Multiple roles for the same exclusive building remain valid.');
    $selectedOnly = $dossier;
    $selectedOnly['defects'][] = ['id'=>'outside','element_id'=>'element-b','photo_document_id'=>103,'description'=>'Outside scope'];
    photoCheck(count($service->capture(1,10,$selectedOnly,$plan,true)) === 1, 'Unselected inaccessible photo cannot block or leak into scoped report.');
    $fallbackCaption = $dossier;
    $fallbackCaption['defects'][0]['photo_caption'] = '';
    photoCheck($service->capture(1,10,$fallbackCaption,$plan,true)[0]['caption'] === 'Beschadigde verflaag', 'Description is the default caption.');
    $fallbackCaption['defects'][0]['photo_caption'] = str_repeat('é',600);
    photoCheck(mb_strlen($service->capture(1,10,$fallbackCaption,$plan,true)[0]['caption']) === 500, 'Caption length stays bounded without splitting UTF-8.');

    foreach ([0,-1,'00101','../101','101 OR 1=1','https://invalid.test/image.jpg',PHP_INT_MAX.'0'] as $invalidId) {
        photoCheck($service->capture(1,10,photoDossier($invalidId),$plan)[0]['status'] === 'unavailable', 'Noncanonical IDs are rejected.');
        photoReject(fn()=>$service->capture(1,10,photoDossier($invalidId),$plan,true), 'Noncanonical ID prevents issuance.');
    }
    photoDocument($db,$storage,$root,109,$jpeg);
    $db->exec("UPDATE office_documents SET lifecycle_status='archived' WHERE id=109");
    photoCheck($service->capture(1,10,photoDossier(109),$plan)[0]['status'] === 'unavailable', 'Archived document is unavailable.');
    photoDocument($db,$storage,$root,110,$jpeg,'image/png');
    photoCheck($service->capture(1,10,photoDossier(110),$plan)[0]['status'] === 'unavailable', 'Image content must match registered MIME type.');
    photoDocument($db,$storage,$root,111,$jpeg,'application/pdf');
    photoCheck($service->capture(1,10,photoDossier(111),$plan)[0]['status'] === 'unavailable', 'Non-image document rejected.');
    photoDocument($db,$storage,$root,112,'not an image');
    photoCheck($service->capture(1,10,photoDossier(112),$plan)[0]['status'] === 'unavailable', 'Invalid image bytes rejected.');
    $sof = strpos($jpeg, "\xff\xc0");
    photoCheck($sof !== false, 'Fixture has baseline SOF.');
    $hugePixels = substr_replace($jpeg,pack('n',4000).pack('n',4000),$sof+5,4);
    photoDocument($db,$storage,$root,113,$hugePixels);
    photoCheck($service->capture(1,10,photoDossier(113),$plan)[0]['status'] === 'unavailable', 'Pixel limit rejects decompression-sized images before conversion.');

    $sos = strpos($jpeg,"\xff\xda");
    $sosLength = ord($jpeg[$sos+2])*256 + ord($jpeg[$sos+3]);
    $scanStart = $sos+2+$sosLength;
    $dqt = strpos($jpeg,"\xff\xdb");
    $dht = strpos($jpeg,"\xff\xc4");
    $brokenImages = [
        'header only'=>substr($jpeg,0,300),
        'header with forged EOI'=>substr($jpeg,0,300)."\xff\xd9",
        'no entropy scan'=>substr($jpeg,0,$scanStart)."\xff\xd9",
        'truncated scan'=>substr($jpeg,0,-4),
        'missing EOI'=>substr($jpeg,0,-2),
        'data after EOI'=>$jpeg.'trailing bytes',
        'segment too short'=>substr_replace($jpeg,pack('n',1),$dqt+2,2),
        'segment overruns file'=>substr_replace($jpeg,pack('n',65535),4,2),
        'invalid SOF component count'=>substr_replace($jpeg,"\x02",$sof+9,1),
        'zero scan components'=>substr_replace($jpeg,"\x00",$sos+4,1),
        'unknown scan component'=>substr_replace($jpeg,"\x7f",$sos+5,1),
        'missing quantization table'=>substr_replace($jpeg,"\x03",$sof+12,1),
        'invalid Huffman symbol count'=>substr_replace($jpeg,str_repeat("\xff",16),$dht+5,16),
    ];
    foreach ($brokenImages as $label=>$brokenBytes) {
        $id = 300 + array_search($label,array_keys($brokenImages),true);
        photoDocument($db,$storage,$root,$id,$brokenBytes);
        $preview = $service->capture(1,10,photoDossier($id),$plan)[0];
        photoCheck($preview['status'] === 'unavailable' && str_contains($preview['message'],'geldige JPEG/PNG'), 'Incomplete JPEG is rejected before optional conversion: '.$label);
        photoReject(fn()=>$service->capture(1,10,photoDossier($id),$plan,true), 'Incomplete JPEG blocks issuance: '.$label);
        $corruptFrozen = array_replace($frozen,['data_base64'=>base64_encode($brokenBytes),'sha256'=>hash('sha256',$brokenBytes),'original_sha256'=>hash('sha256',$brokenBytes),'byte_size'=>strlen($brokenBytes)]);
        photoCheck(OfficeMaintenancePhotos::decode($corruptFrozen) === null, 'Even matching hashes cannot make a partial JPEG renderable: '.$label);
    }

    // Mutate only temporary fixture registry rows; restore each before the next case.
    $originalRow = $db->query('SELECT * FROM office_document_originals WHERE id='.$original['original_id'])->fetch(PDO::FETCH_ASSOC);
    foreach ([
        ['storage_key','../../outside-image.jpg'], ['storage_key','originals/00/'.$original['sha256']],
        ['storage_provider','external_url'], ['sha256',str_repeat('a',64)],
        ['byte_size',strlen($jpeg)-1], ['byte_size',OfficeMaintenancePhotos::MAX_SOURCE_BYTES+1],
    ] as [$field,$value]) {
        $db->prepare('UPDATE office_document_originals SET '.$field.'=? WHERE id=?')->execute([$value,$original['original_id']]);
        $unavailable = $service->capture(1,10,$dossier,$plan)[0];
        photoCheck($unavailable['status'] === 'unavailable' && !isset($unavailable['data_base64']), 'Unsafe identity/storage metadata rejected: '.$field);
        photoCheck(!str_contains(json_encode($unavailable),$root) && !str_contains($unavailable['message'],'../../'), 'Failure never discloses a private path.');
        photoReject(fn()=>$service->capture(1,10,$dossier,$plan,true), 'Unsafe storage metadata blocks issuance.');
        $db->prepare('UPDATE office_document_originals SET '.$field.'=? WHERE id=?')->execute([$originalRow[$field],$original['original_id']]);
    }

    $noStorage = new OfficeMaintenancePhotos($db,$root.'/absent');
    photoCheck($noStorage->capture(1,10,['defects'=>[]],$plan,true) === [], 'Empty dossier does not require/create storage.');
    photoCheck(!is_dir($root.'/absent'), 'Capture creates no second storage.');
    photoCheck($noStorage->capture(1,10,$dossier,$plan)[0]['status'] === 'unavailable', 'Missing storage is explicit in preview.');
    photoReject(fn()=>$noStorage->capture(1,10,$dossier,$plan,true), 'Missing storage blocks issuance.');

    $escapedBytes = photoJpegWithComments($jpeg,1200);
    $escaped = photoDocument($db,$storage,$root,117,$escapedBytes);
    file_put_contents($root.'/outside-originals.jpg',$escapedBytes);
    unlink($root.'/'.$escaped['storage_key']);
    if (!symlink($root.'/outside-originals.jpg',$root.'/'.$escaped['storage_key'])) throw new RuntimeException('Symlink fixture unavailable.');
    photoCheck($service->capture(1,10,photoDossier(117),$plan)[0]['status'] === 'unavailable', 'Correct-hash symlink escaping original storage is rejected.');
    photoReject(fn()=>$service->capture(1,10,photoDossier(117),$plan,true), 'Storage symlink escape blocks issuance.');

    photoDocument($db,$storage,$root,114,$png,'image/png');
    $pngPreview = $service->capture(1,10,photoDossier(114),$plan)[0];
    if (extension_loaded('gd')) {
        photoCheck($pngPreview['status'] === 'ready' && OfficeMaintenancePhotos::decode($pngPreview) !== null, 'Existing GD instrument converts PNG to RGB JPEG.');
        photoCheck($pngPreview['original_sha256'] === hash('sha256',$png) && $pngPreview['sha256'] !== $pngPreview['original_sha256'], 'Conversion retains distinct original/rendered hashes.');
    } else {
        photoCheck($pngPreview['status'] === 'unavailable' && str_contains($pngPreview['message'],'beeldconversie'), 'Missing GD is explicit; PNG is not silently discarded.');
        photoReject(fn()=>$service->capture(1,10,photoDossier(114),$plan,true), 'Unrenderable PNG blocks issuance.', 'beeldconversie');
    }
    $largeJpeg = photoJpegWithComments($jpeg,OfficeMaintenancePhotos::MAX_IMAGE_BYTES+100);
    photoDocument($db,$storage,$root,115,$largeJpeg);
    $largePreview = $service->capture(1,10,photoDossier(115),$plan)[0];
    if (extension_loaded('gd')) {
        photoCheck($largePreview['status'] === 'ready' && $largePreview['byte_size'] <= OfficeMaintenancePhotos::MAX_IMAGE_BYTES, 'Large source JPEG is normalized by existing image instrument.');
    } else {
        photoCheck($largePreview['status'] === 'unavailable', 'Large JPEG cannot bypass rendered-image cap without GD.');
        photoReject(fn()=>$service->capture(1,10,photoDossier(115),$plan,true), 'Unconvertible large JPEG blocks issuance.');
    }

    photoDocument($db,$storage,$root,116,photoJpegWithComments($jpeg,1900000));
    $budgetDossier = ['defects'=>[]];
    for ($i=0;$i<3;$i++) $budgetDossier['defects'][] = ['id'=>'budget-'.$i,'element_id'=>'element-a','description'=>'Bounded copy','photo_document_id'=>116];
    $budgetPhotos = $service->capture(1,10,$budgetDossier,$plan);
    photoCheck(array_column($budgetPhotos,'status') === ['ready','ready','unavailable'], 'Duplicate document copies each count toward 5 MiB snapshot budget.');
    photoCheck(array_sum(array_column($budgetPhotos,'byte_size')) <= OfficeMaintenancePhotos::MAX_TOTAL_BYTES, 'Preview never exceeds total frozen-image byte budget.');
    photoReject(fn()=>$service->capture(1,10,$budgetDossier,$plan,true), 'Excess total image bytes block issuance.', '5 MiB');
    $many = ['defects'=>[]];
    for ($i=0;$i<OfficeMaintenancePhotos::MAX_PHOTOS;$i++) $many['defects'][] = ['id'=>'many-'.$i,'element_id'=>'element-a','photo_document_id'=>101];
    photoCheck(count($service->capture(1,10,$many,$plan,true)) === OfficeMaintenancePhotos::MAX_PHOTOS, 'Exact photograph count limit accepted.');
    $many['defects'][] = ['id'=>'too-many','element_id'=>'element-a','photo_document_id'=>101];
    photoReject(fn()=>$service->capture(1,10,$many,$plan), 'Photograph count overflow is explicit in preview.', 'maximaal 40');
    photoReject(fn()=>$service->capture(1,10,$many,$plan,true), 'Photograph count overflow blocks issuance.');

    foreach ([
        ['status','unavailable'], ['mime_type','image/png'], ['data_base64','@@invalid@@'],
        ['data_base64',$frozen['data_base64']."\n"], ['sha256',str_repeat('0',64)],
        ['original_sha256','invalid'], ['width',17], ['height',13], ['byte_size',strlen($jpeg)+1],
        ['data_base64',str_repeat('A',(int)ceil(OfficeMaintenancePhotos::MAX_IMAGE_BYTES/3)*4+4)],
    ] as [$field,$value]) {
        $tampered = $frozen;
        $tampered[$field] = $value;
        photoCheck(OfficeMaintenancePhotos::decode($tampered) === null, 'Frozen image verification rejects altered '.$field.'.');
    }
    $originalPath = $root.'/'.$original['storage_key'];
    file_put_contents($originalPath,'changed after issuance');
    photoCheck($service->capture(1,10,$dossier,$plan)[0]['status'] === 'unavailable', 'Changed original fails existing storage SHA check.');
    photoReject(fn()=>$service->capture(1,10,$dossier,$plan,true), 'Changed original blocks new issuance.');
    photoCheck(OfficeMaintenancePhotos::decode($frozen) === $jpeg, 'Previously frozen image survives later source mutation.');
    unlink($originalPath);
    photoCheck(OfficeMaintenancePhotos::decode($frozen) === $jpeg, 'Previously frozen image survives source deletion.');
    photoCheck($service->capture(1,10,$dossier,$plan)[0]['status'] === 'unavailable', 'Missing source is explicit in new previews.');

    $emptyDb = photoDatabase();
    foreach (['office_document_contexts','office_documents','office_document_originals'] as $table) $emptyDb->exec('DROP TABLE '.$table);
    $noDocuments = new OfficeMaintenancePhotos($emptyDb,$root.'/never-create');
    photoCheck($noDocuments->capture(1,10,['defects'=>[]],$plan,true) === [], 'No photo links need no document tables.');
    photoReject(fn()=>$noDocuments->capture(3,10,$dossier,$plan), 'Unauthorized actor is stopped before document-table/storage access.', 'niet toegankelijk');
    photoCheck((int)$emptyDb->query("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE 'office_document%'")->fetchColumn() === 0, 'Service performs no schema writes.');

    echo 'MAINTENANCE_PHOTOS='.$photoChecks." PASS\n";
    echo 'MAINTENANCE_PHOTO_GD_CONVERSION='.(extension_loaded('gd')?'VERIFIED':'UNAVAILABLE_REJECTION_VERIFIED')."\n";
    echo "MAINTENANCE_PHOTO_SCOPE=DISPOSABLE_LOCAL_FIXTURE_NOT_LIVE_ACCEPTANCE\n";
} finally {
    putenv($priorStorage === false ? 'OFFICE_DOCUMENT_STORAGE_ROOT' : 'OFFICE_DOCUMENT_STORAGE_ROOT='.$priorStorage);
    putenv($priorGrants === false ? 'OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED' : 'OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED='.$priorGrants);
    photoRemoveTree($root);
}
