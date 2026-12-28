<?php
declare(strict_types=1);
/** Isolated full authenticated receiver test; no live database credentials. */
$root = dirname(__DIR__) . '/src';
foreach ([
 '/Intake/OfficeDisciplineCatalog.php',
 '/Intake/OfficeProcessBlueprint.php',
 '/Intake/OfficeIntakeProcessPlan.php',
 '/Intake/OfficeCanonicalIntakeSchema.php',
 '/Intake/OfficeCanonicalIntakeRepository.php',
 '/Intake/OfficeCanonicalIntakeAdapter.php',
 '/Buildings/OfficeIntakeBuildingResolver.php',
 '/Intake/OfficeCanonicalIntakeBuildingHandoff.php',
 '/Intake/OfficeIntakeSourceAuthenticator.php',
 '/Intake/OfficeIntakeReplayGuard.php',
 '/Intake/OfficeIntakeSecureReceiver.php',
 '/Intake/OfficeKozijnKlaarIntakeDetails.php',
 '/Intake/OfficeKozijnKlaarIntakeSchema.php',
] as $file) {
    require_once $root . $file;
}
use Brebo\Office\Intake\OfficeCanonicalIntakeSchema;
use Brebo\Office\Intake\OfficeCanonicalIntakeRepository;
use Brebo\Office\Intake\OfficeCanonicalIntakeBuildingHandoff;
use Brebo\Office\Intake\OfficeIntakeSourceAuthenticator;
use Brebo\Office\Intake\OfficeIntakeReplayGuard;
use Brebo\Office\Intake\OfficeIntakeSecureReceiver;
use Brebo\Office\Intake\OfficeKozijnKlaarIntakeSchema;
use Brebo\Office\Buildings\OfficeIntakeBuildingResolver;
$dsn = getenv('OFFICE_INTAKE_INTEGRATION_DSN');
$user = getenv('OFFICE_INTAKE_INTEGRATION_USER');
$pass = getenv('OFFICE_INTAKE_INTEGRATION_PASSWORD');
if (!is_string($dsn) || !preg_match('/(?:^|;)dbname=office_intake_ci(?:;|$)/D', $dsn)
 || !is_string($user) || !is_string($pass)) {
    throw new RuntimeException('isolated_mysql_required');
}
$db = new PDO($dsn, $user, $pass, [
 PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
 PDO::ATTR_EMULATE_PREPARES => false,
]);
if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'office_intake_ci') {
    throw new RuntimeException('wrong_database');
}
$db->exec('CREATE TABLE office_buildings (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, address_line VARCHAR(255), postal_code VARCHAR(32), city VARCHAR(128)) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_crm_relations (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB');
foreach (OfficeCanonicalIntakeSchema::statements() as $sql) {
    $db->exec($sql);
}
$db->exec(OfficeIntakeReplayGuard::schema());
foreach (OfficeKozijnKlaarIntakeSchema::statements() as $sql) $db->exec($sql);
require_once __DIR__ . '/fixtures/OfficeKozijnKlaarIntakeFixture.php';
$db->exec("INSERT INTO office_buildings (id, address_line, postal_code, city) VALUES (42, 'Marktstraat 10', '1234 AB', 'Rotterdam')");
$key = str_repeat('s', 48);
$receiver = new OfficeIntakeSecureReceiver(
 new OfficeIntakeSourceAuthenticator(['website' => $key, 'kozijnklaar' => str_repeat('k', 48)]),
 new OfficeIntakeReplayGuard($db),
 new OfficeCanonicalIntakeBuildingHandoff(
  new OfficeIntakeBuildingResolver($db),
  new OfficeCanonicalIntakeRepository($db)
 )
);
$now = 1793836800;
$timestamp = (string) $now;
$body = json_encode([
 'source' => 'website', 'request_id' => 'WEB-SIGNED-001',
 'disciplines' => ['bouw'], 'address' => 'Marktstraat 10',
 'postal_code' => '1234ab', 'city' => 'Rotterdam',
 'campaign_id' => 12, 'campaign_source_code' => 'winter_2026',
 'first_touch_channel' => 'website',
], JSON_THROW_ON_ERROR);
$sign = static fn (string $raw, string $nonce): string => 'sha256=' . hash_hmac('sha256', "website\n" . $timestamp . "\n" . $nonce . "\n" . $raw, $key);
$nonce = hash('sha256', 'delivery-1');
$first = $receiver->receive('website', $body, $timestamp, $sign($body, $nonce), $nonce, $now);
if ($first['request_id'] < 1 || (string) $first['building_id'] !== '42'
 || $first['building_resolution'] !== 'linked') {
    throw new RuntimeException('signed_registration_failed');
}
$expectRejected = static function (callable $attempt, string $reason): void {
    try {
        $attempt();
    } catch (DomainException | InvalidArgumentException $expected) {
        return;
    }
    throw new RuntimeException($reason);
};
$expectRejected(
 static fn () => $receiver->receive('website', $body, $timestamp, $sign($body, $nonce), $nonce, $now),
 'replay_was_accepted'
);
$expectRejected(
 static fn () => $receiver->receive('website', $body . ' ', $timestamp, $sign($body, hash('sha256', 'delivery-tampered')), hash('sha256', 'delivery-tampered'), $now),
 'tampered_payload_accepted'
);
$expectRejected(
 static fn () => $receiver->receive('website', $body, (string) ($now - 301), $sign($body, hash('sha256', 'delivery-expired')), hash('sha256', 'delivery-expired'), $now),
 'expired_payload_accepted'
);
$expectRejected(
 static fn () => $receiver->receive('website', $body, $timestamp, $sign($body, $nonce), hash('sha256', 'forged-nonce'), $now),
 'nonce_substitution_accepted'
);
$retry = $receiver->receive('website', $body, $timestamp, $sign($body, hash('sha256', 'delivery-2')), hash('sha256', 'delivery-2'), $now);
if ($retry !== $first) {
    throw new RuntimeException('fresh_nonce_retry_failed');
}
$attribution = $db->prepare('SELECT campaign_id,campaign_source_code,first_touch_channel FROM office_intake_attribution WHERE request_id=?');
$attribution->execute([$first['request_id']]);
$saved = $attribution->fetch(PDO::FETCH_ASSOC);
if (!is_array($saved) || (int)$saved['campaign_id'] !== 12
 || $saved['campaign_source_code'] !== 'winter_2026'
 || $saved['first_touch_channel'] !== 'website') {
    throw new RuntimeException('signed_intake_lost_campaign_attribution');
}
$conflictingBody = json_encode(array_replace(json_decode($body, true, 32, JSON_THROW_ON_ERROR), ['campaign_id' => 13]), JSON_THROW_ON_ERROR);
$conflictingNonce = hash('sha256', 'delivery-conflicting-attribution');
$expectRejected(
 static fn () => $receiver->receive('website', $conflictingBody, $timestamp, $sign($conflictingBody, $conflictingNonce), $conflictingNonce, $now),
 'signed_attribution_conflict_accepted'
);
$attribution->execute([$first['request_id']]);
if ($attribution->fetch(PDO::FETCH_ASSOC) !== $saved) {
    throw new RuntimeException('signed_conflict_overwrote_attribution');
}
foreach ([
 'office_intake_requests' => 1,
 'office_intake_events' => 1,
 'office_intake_request_disciplines' => 1,
 'office_intake_attribution' => 1,
 'office_intake_signed_nonces' => 3,
] as $table => $expected) {
    if ((int) $db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn() !== $expected) {
        throw new RuntimeException('count_mismatch_' . $table);
    }
}
// Full authenticated Kozijn Klaar route through the existing canonical handoff.
$kk = officeKozijnKlaarFixture();
$kkEnvelope = [
 'source'=>'kozijnklaar', 'request_id'=>'KK-SIGNED-001',
 'disciplines'=>['levering_montage'], 'kozijnklaar_details'=>$kk,
];
$kkBody = json_encode($kkEnvelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
$kkKey = str_repeat('k', 48);
$kkSign = static fn (string $raw, string $nonce): string =>
 'sha256=' . hash_hmac('sha256', "kozijnklaar\n" . $timestamp . "\n" . $nonce . "\n" . $raw, $kkKey);
$kkNonce = hash('sha256', 'kozijnklaar-delivery-1');
$kkResult = $receiver->receive('kozijnklaar', $kkBody, $timestamp, $kkSign($kkBody, $kkNonce), $kkNonce, $now);
if ($kkResult['request_id'] < 1 || $kkResult['building_resolution'] !== 'required') {
 throw new RuntimeException('kozijnklaar_signed_handoff_failed');
}
$kkRetryNonce = hash('sha256', 'kozijnklaar-delivery-retry');
$kkRetry = $receiver->receive('kozijnklaar', $kkBody, $timestamp, $kkSign($kkBody, $kkRetryNonce), $kkRetryNonce, $now);
if ($kkRetry !== $kkResult) throw new RuntimeException('kozijnklaar_signed_retry_failed');
try {
 $receiver->receive('kozijnklaar', $kkBody, $timestamp, $kkSign($kkBody, $kkNonce), $kkNonce, $now);
 throw new RuntimeException('kozijnklaar_signed_replay_accepted');
} catch (DomainException $expected) {
}
$kkDetail = $db->prepare('SELECT payload_json,payload_sha256 FROM office_intake_kozijnklaar_details WHERE request_id=?');
$kkDetail->execute([$kkResult['request_id']]);
$savedKK = $kkDetail->fetch(PDO::FETCH_ASSOC);
$canonicalKK = \Brebo\Office\Intake\OfficeKozijnKlaarIntakeDetails::storageJson($kk);
if (!is_array($savedKK) || $savedKK['payload_json'] !== $canonicalKK
 || $savedKK['payload_sha256'] !== hash('sha256', $canonicalKK)) {
 throw new RuntimeException('kozijnklaar_signed_detail_readback_failed');
}
// The brand-specific 48 KiB transport accepts a legitimate 30-design envelope
// that exceeds the unchanged 8 KiB website/email limit.
$large = $kk;
$large['designs'] = [];
for ($i=1; $i<=30; $i++) {
 $design=$kk['designs'][0];
 $design['id']=$i;
 $design['location']=str_repeat('🪟', 60);
 $large['designs'][]=$design;
}
$largeEnvelope = [
 'source'=>'kozijnklaar', 'request_id'=>'KK-SIGNED-LARGE-001',
 'disciplines'=>['levering_montage'], 'kozijnklaar_details'=>$large,
];
$largeBody = json_encode($largeEnvelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
if (strlen($largeBody) <= 8192 || strlen($largeBody) > 49152) {
 throw new RuntimeException('kozijnklaar_large_fixture_size_invalid');
}
$largeNonce = hash('sha256', 'kozijnklaar-large');
$largeResult = $receiver->receive('kozijnklaar', $largeBody, $timestamp, $kkSign($largeBody, $largeNonce), $largeNonce, $now);
if ($largeResult['request_id'] < 1) throw new RuntimeException('kozijnklaar_large_payload_rejected');
foreach ([
 'office_intake_requests' => 3,
 'office_intake_events' => 3,
 'office_intake_signed_nonces' => 6,
 'office_intake_kozijnklaar_details' => 2,
] as $table => $expected) {
 if ((int) $db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn() !== $expected) {
  throw new RuntimeException('kozijnklaar_receiver_count_mismatch_'.$table);
 }
}
echo "OfficeIntakeSecureReceiverMySqlTest OK (website + Kozijn Klaar HMAC, replay, 30 designs >8 KiB)\n";

 // Signed image transport and private document registration using a disposable DB.
foreach ([
 '/Documents/OfficePrivateFileStorage.php',
 '/Documents/OfficeDocumentRegistry.php',
 '/Intake/OfficeKozijnKlaarPhotoRegistry.php',
 '/Intake/OfficeKozijnKlaarPhotoReceiver.php',
] as $file) require_once $root . $file;
foreach (\Brebo\Office\Documents\OfficeDocumentRegistry::schema() as $sql) $db->exec($sql);
$db->exec(\Brebo\Office\Intake\OfficeKozijnKlaarPhotoRegistry::schema());
$photoDir = sys_get_temp_dir() . '/office-photo-ci-' . bin2hex(random_bytes(12));
if (!mkdir($photoDir, 0700)) throw new RuntimeException('fixture_storage_failed');
try {
 $photoDetails = $kk;
 $photoDetails['benefit']['answers']['photos'] = 'yes';
 $photoIntake = json_encode([
   'source'=>'kozijnklaar', 'request_id'=>'KK-PHOTO-CI-001',
   'disciplines'=>['levering_montage'], 'kozijnklaar_details'=>$photoDetails,
 ], JSON_THROW_ON_ERROR);
 $n = hash('sha256', 'photo-intake');
 $photoParent = $receiver->receive('kozijnklaar', $photoIntake, $timestamp, $kkSign($photoIntake,$n),$n,$now);
 $storage = new \Brebo\Office\Documents\OfficePrivateFileStorage($photoDir);
 $photoKey = str_repeat('p',48);
 $photoReceiver = new \Brebo\Office\Intake\OfficeKozijnKlaarPhotoReceiver(
   new OfficeIntakeSourceAuthenticator(['kozijnklaar-photo'=>$photoKey]),
   new OfficeIntakeReplayGuard($db),
   new \Brebo\Office\Intake\OfficeKozijnKlaarPhotoRegistry($db,$storage,
     new \Brebo\Office\Documents\OfficeDocumentRegistry($db))
 );
 $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=';
 $envelope = static fn(string $id,string $image):string => json_encode([
   'version'=>'kozijnklaar-photo-v1','request_id'=>$id,'image_base64'=>$image,
 ], JSON_THROW_ON_ERROR);
 $photoBody = $envelope('KK-PHOTO-CI-001',$png);
 $send = static function(string $raw,string $label) use ($photoReceiver,$photoKey,$timestamp,$now):array {
   $nonce = hash('sha256',$label);
   $sig = 'sha256='.hash_hmac('sha256',"kozijnklaar-photo\n".$timestamp."\n".$nonce."\n".$raw,$photoKey);
   return $photoReceiver->receive($raw,$timestamp,$sig,$nonce,$now);
 };
 $photo = $send($photoBody,'photo-1');
 if ($photo['document_id'] < 1 || $send($photoBody,'photo-retry') !== $photo) {
   throw new RuntimeException('photo_retry_failed');
 }
 $expectRejected(static fn()=>$send($photoBody,'photo-1'),'photo_replay_accepted');
 $expectRejected(static fn()=>$send($envelope('KK-NOT-FOUND',$png),'photo-no-parent'),'photo_without_intake_accepted');
 $expectRejected(static fn()=>$send($envelope('KK-PHOTO-CI-001',base64_encode('not an image')),'photo-fake'),'fake_photo_accepted');
 $noDetails = $kk;
 $noDetails['benefit']['answers']['photos']='no';
 $noBody = json_encode(['source'=>'kozijnklaar','request_id'=>'KK-PHOTO-NO','disciplines'=>['levering_montage'],'kozijnklaar_details'=>$noDetails],JSON_THROW_ON_ERROR);
 $n=hash('sha256','no-photo-intake');
 $receiver->receive('kozijnklaar',$noBody,$timestamp,$kkSign($noBody,$n),$n,$now);
 $expectRejected(static fn()=>$send($envelope('KK-PHOTO-NO',$png),'photo-no-answer'),'photo_without_yes_accepted');
 $q=$db->prepare('SELECT p.request_id,p.sha256,o.storage_key FROM office_intake_kozijnklaar_photos p JOIN office_documents d ON d.id=p.document_id JOIN office_document_originals o ON o.id=d.original_id WHERE p.document_id=?');
 $q->execute([$photo['document_id']]);
 $row=$q->fetch(PDO::FETCH_ASSOC);
 if (!$row || (int)$row['request_id']!==$photoParent['request_id']
   || $row['sha256']!==hash('sha256',base64_decode($png,true))
   || file_get_contents($storage->authorizedPath($row['storage_key']))!==base64_decode($png,true)
   || (int)$db->query('SELECT COUNT(*) FROM office_intake_kozijnklaar_photos')->fetchColumn()!==1) {
   throw new RuntimeException('photo_readback_failed');
 }
 echo "Kozijn Klaar signed photo integration OK\n";
} finally {
 $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($photoDir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
 foreach($it as $entry) { if($entry->isDir()) rmdir($entry->getPathname()); else unlink($entry->getPathname()); }
 rmdir($photoDir);
}
