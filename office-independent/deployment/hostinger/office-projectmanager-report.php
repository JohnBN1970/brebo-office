<?php
declare(strict_types=1);

use Brebo\Office\Mail\OfficeMailOutboundDeliveryRepository;
use Brebo\Office\Mail\OfficeMailOutboundDispatchService;
use Brebo\Office\Mail\OfficeMailPostfixTransportAdapter;
use Brebo\Office\Project\OfficeNativeProjectAccess;
use Brebo\Office\Project\OfficeProjectmanagerReport;
use Brebo\Office\Project\OfficeProjectmanagerRepository;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (($argv[1] ?? '') !== '--send' || getenv('OFFICE_BASE_PATH') !== '/office'
    || getenv('OFFICE_PROJECTMANAGER_REPORT_DISPATCH_ENABLED') !== 'enabled'
    || getenv('OFFICE_MAIL_OUTBOUND_ENABLED') !== 'enabled'
    || getenv('OFFICE_MAIL_TRANSPORT_ENABLED') !== 'enabled') {
    fwrite(STDOUT, "PROJECTMANAGER_REPORT_DISPATCH=DISABLED\n");
    exit(0);
}
$mailboxId = filter_var(getenv('OFFICE_PROJECTMANAGER_REPORT_MAILBOX_ID'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
$dsn = getenv('OFFICE_INTAKE_PDO_DSN');
if (!is_int($mailboxId) || !$dsn) throw new RuntimeException('Projectmanager report configuration incomplete.');
$root = dirname(__DIR__, 2);
require_once $root.'/src/Project/OfficeProjectmanagerRepository.php';
require_once $root.'/src/Project/OfficeProjectmanagerReport.php';
foreach (['OfficeMailOutgoingPolicy','OfficeMailSendPreflight','OfficeMailOutboundDeliveryRepository',
    'OfficeMailOutboundDispatchService','OfficeMailPostfixTransportAdapter'] as $name) {
    require_once $root.'/src/Mail/'.$name.'.php';
}
foreach (['Contract/SmtpTransportInterface', 'Contract/StdinCommandRunnerInterface',
    'Infrastructure/NativeStdinCommandRunner','Infrastructure/PostfixSendmailTransport'] as $name) {
    require_once $root.'/packages/brebo-mail-gateway/src/'.$name.'.php';
}

$db = new PDO($dsn, getenv('OFFICE_INTAKE_DB_USER') ?: '', getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
$database = $db->query('SELECT DATABASE()')->fetchColumn();
if (!is_string($database) || $database === '' || stripos($database, 'test') !== false
    || $database !== getenv('OFFICE_PROJECTMANAGER_REPORT_DATABASE')) {
    throw new RuntimeException('Unexpected Projectmanager report database.');
}
$command = '/usr/sbin/sendmail';
if (!is_executable($command)) throw new RuntimeException('Office mail transport unavailable.');
$runner = new \Brebo\MailGateway\Infrastructure\NativeStdinCommandRunner([$command]);
$transport = new OfficeMailPostfixTransportAdapter(
    new \Brebo\MailGateway\Infrastructure\PostfixSendmailTransport($runner, true, $command)
);
$ledger = new OfficeMailOutboundDeliveryRepository($db);
if (!$ledger->schemaReady()) throw new RuntimeException('Office outgoing mail ledger unavailable.');
$dispatch = new OfficeMailOutboundDispatchService($db, $ledger);
$alreadyReserved = $db->prepare('SELECT 1 FROM office_mail_outbound_deliveries WHERE idempotency_key=? LIMIT 1');
$repo = new OfficeProjectmanagerRepository($db);
$access = new OfficeNativeProjectAccess($db);
$now = new DateTimeImmutable();
$schedules = $db->query("SELECT p.id,p.title,r.payload,r.updated_by_operator_id
    FROM office_projectmanager_records r JOIN office_projects p ON p.id=r.project_id
    WHERE r.record_type='report_schedule' AND r.record_key='main' AND r.archived_at IS NULL");
$failed = 0;
foreach ($schedules->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $projectId = (int)$row['id'];
    $actor = (int)$row['updated_by_operator_id'];
    try {
        $settings = json_decode($row['payload'], true, 64, JSON_THROW_ON_ERROR);
        if (($settings['dispatch'] ?? false) !== true || !$access->canManage($actor, $projectId)) continue;
        $period = OfficeProjectmanagerReport::due($settings, $now);
        if ($period === null) continue;
        $read = static function (string $type) use ($repo, $projectId, $actor): array {
            foreach ($repo->list($projectId, $actor, $type) as $record) {
                if ($record['record_key'] === 'main') return json_decode($record['payload'], true, 64, JSON_THROW_ON_ERROR);
            }
            return [];
        };
        $finance = null;
        if (($settings['includeFinance'] ?? false) === true) {
            $finance = [
                'depot'=>$read('depot'),
                'terms'=>array_map(static fn(array $term): array => json_decode($term['payload'], true, 64, JSON_THROW_ON_ERROR),
                    $repo->list($projectId, $actor, 'contractor_term')),
            ];
        }
        $body = OfficeProjectmanagerReport::text($row['title'], $period,
            $read('activities'), array_values(array_filter($read('restpoints'),
                static fn(array $item): bool => empty($item['archivedAt']) && empty($item['deletedAt']))), $read('planning_review'), $finance);
        $subject = 'Managementrapportage '.$row['title'].' · '.$period[1];
        foreach (OfficeProjectmanagerReport::recipients($settings) as $recipient) {
            $deliveryKey = hash('sha256', 'office-projectmanager|'.$projectId.'|'.$period[1].'|'.$recipient);
            $alreadyReserved->execute([$deliveryKey]);
            if ($alreadyReserved->fetchColumn() !== false) continue;
            try {
                $dispatch->dispatch((string)$actor, $mailboxId, $recipient, $subject, $body, $deliveryKey, [$transport, 'send']);
            } catch (Throwable $error) {
                ++$failed;
                error_log('Projectmanager report dispatch failed for project '.$projectId.': '.get_class($error));
            }
        }
    } catch (Throwable $error) {
        ++$failed;
        error_log('Projectmanager report preparation failed for project '.$projectId.': '.get_class($error));
    }
}
exit($failed > 0 ? 1 : 0);
