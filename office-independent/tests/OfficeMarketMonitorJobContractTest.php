<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$timer=file_get_contents($root.'/deployment/vps/brebo-office-test-market-monitor.timer');
$service=file_get_contents($root.'/deployment/vps/brebo-office-test-market-monitor.service');
$cli=file_get_contents($root.'/bin/office-market-monitor-import.php');
foreach([
    [$timer,'OnCalendar=Mon *-*-* 08:00:00 Europe/Amsterdam'],
    [$timer,'Persistent=true'],
    [$service,'User=brebo-deploy'],
    [$service,'EnvironmentFile=/etc/brebo/office-test-market-monitor.env'],
    [$service,'NoNewPrivileges=yes'],
    [$service,'ProtectSystem=strict'],
    [$service,'OFFICE-TEST --check'],
    [$cli,'posix_geteuid()===0'],
    [$cli,'dbname=brebo_office_test'],
    [$cli,'MARKET_JOB_PREFLIGHT=PASS'],
    [$cli,"'partial'=>2"],
] as [$source,$needle]){
    if(!str_contains($source,$needle))throw new RuntimeException('Missing market job boundary: '.$needle);
}
if(str_contains($service,'User=root')||str_contains($service,'SuccessExitStatus=2'))throw new RuntimeException('Unsafe job identity or hidden partial coverage');
echo "MARKET_JOB_CONTRACT_PASS\n";
