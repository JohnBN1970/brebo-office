<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Dashboard/OfficeAgenda.php';
require_once __DIR__.'/../src/Inzet/OfficeInzetCalendar.php';
use Brebo\Office\Dashboard\OfficeAgenda;
use Brebo\Office\Inzet\OfficeInzetCalendar;

$day=OfficeAgenda::time('2026-12-22T00:00');
$period=static fn($a,$b)=>['availability_kind'=>'appointment','starts_at'=>"2026-12-22 $a:00 UTC",'ends_at'=>"2026-12-22 $b:00 UTC"];
foreach([[[],480],[[$period('08:00','12:00')],240],[[$period('08:00','12:00'),$period('11:00','13:00')],180],[[$period('06:00','16:00')],0]] as [$periods,$expected]){
    if(OfficeInzetCalendar::day($day,$periods,[])['capacity']!==$expected)throw new RuntimeException('Calendar capacity mismatch');
}
foreach(['2026-02-30T12:00','2026-03-29T02:30'] as $date){
    try{OfficeAgenda::time($date);throw new RuntimeException('Unexpected valid time');}catch(DomainException){}
}
echo "Agenda capacity and time checks passed\n";
