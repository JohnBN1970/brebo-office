<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Inzet/OfficeInzetOvertimeGrantSchema.php';
use Brebo\Office\Inzet\OfficeInzetOvertimeGrantSchema;

$statements=OfficeInzetOvertimeGrantSchema::statements();
if(count($statements)!==2)throw new RuntimeException('Expected grant and audit migration');
foreach(['project_id','person_id','work_date','allowed_until','source_kind','status','granted_by','granted_at','revoked_by','revoked_at','revision','idx_overtime_lookup'] as $field) {
    if(!str_contains($statements[0],$field))throw new RuntimeException('Missing grant field: '.$field);
}
foreach(['grant_id','revision','action','actor','recorded_at','snapshot_json','fk_overtime_audit_grant'] as $field) {
    if(!str_contains($statements[1],$field))throw new RuntimeException('Missing audit field: '.$field);
}
echo "Overtime grant migration contract OK\n";
