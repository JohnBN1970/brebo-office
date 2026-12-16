<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Crm/OfficeFormalRevisionPolicy.php';
use Brebo\Office\Crm\OfficeFormalRevisionPolicy as Policy;
foreach ([[0,false,'external',true,true,1,0],[2,true,'internal',true,true,null,2],[2,true,'external',true,false,1,2],[2,true,'external',true,true,1,3],[2,false,'autosave',false,false,null,2]] as $case) {
    $expected=array_pop($case);
    if (Policy::nextRevision(...$case)!==$expected) throw new RuntimeException('Unexpected revision.');
}
foreach ([[2,true,'external',false,true,1],[2,true,'external',true,true,null]] as $case) {
    try {Policy::nextRevision(...$case);} catch (DomainException $e) {continue;}
    throw new RuntimeException('Unapproved recall accepted.');
}
echo "FORMAL_REVISION_POLICY=PASS\n";
