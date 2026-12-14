<?php
declare(strict_types=1);
// Static wiring check, not a substitute for an isolated database integration test.
$workbench = file_get_contents(dirname(__DIR__).'/public/office-calc-crm-workbench.php');
if (!is_string($workbench)) throw new RuntimeException('Workbench unreadable');
$start = strpos($workbench, "if(\$action==='add_material')");
$end = $start === false ? false : strpos($workbench, "if(\$collaboration!==null&&in_array", $start);
if ($start === false || $end === false || $end <= $start) throw new RuntimeException('Material action missing');
$action = substr($workbench, $start, $end-$start);
foreach (["OfficeCalcRecipeMaterialWriter.php","OfficeCalcRecipeMaterialWriter(\$repo,\$materialSource)","expected_revision","supplier_article_id","price_id","material_line_id"] as $required) {
    if (!str_contains($action, $required)) throw new RuntimeException('Missing material wiring: '.$required);
}
if (str_contains($action, '\$repo->save(')) throw new RuntimeException('Material action bypasses writer');
echo "Recipe material workbench wiring: OK\n";
