<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Intake/OfficeIntakeReceiverEnvironment.php';
use Brebo\Office\Intake\OfficeIntakeReceiverEnvironment as Environment;
$vps = 'mysql:host=localhost;dbname=brebo_office_test;charset=utf8mb4';
$shared = 'mysql:host=127.0.0.1;dbname=u213420663_office_test;charset=utf8mb4';
$expect = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$expect(Environment::databaseName($vps, 'brebo_office_test', 'office-test.brebobv.nl', true) === 'brebo_office_test', 'Native test identity');
$expect(Environment::databaseName($shared, 'u213420663_office_test', 'brebobv.nl', false) === 'u213420663_office_test', 'Shared test identity');
foreach ([
    [$vps, 'brebo_office_test', 'office-test.brebobv.nl', false],
    [$vps, 'brebo_office_test', 'office.brebobv.nl', true],
    [$vps, 'brebo_office_test', 'office-test.brebobv.nl.evil.invalid', true],
    [$vps, 'root', 'office-test.brebobv.nl', true],
    [$vps, 'brebo_office_test', 'brebobv.nl', false],
    [$shared, 'u213420663_office_test', 'office-test.brebobv.nl', true],
    [str_replace('localhost', 'remote.invalid', $vps), 'brebo_office_test', 'office-test.brebobv.nl', true],
    [str_replace('brebo_office_test', 'brebo_office', $vps), 'brebo_office', 'office-test.brebobv.nl', true],
    [$vps.';port=3307', 'brebo_office_test', 'office-test.brebobv.nl', true],
] as $invalid) {
    $expect(Environment::databaseName(...$invalid) === null, 'Unexpected receiver environment accepted');
}
echo "OfficeIntakeReceiverEnvironmentTest PASS\n";
