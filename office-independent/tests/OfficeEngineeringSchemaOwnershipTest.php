<?php
declare(strict_types=1);
$base=file_get_contents(__DIR__.'/../sql/20261208_engineering_memos.sql');
$ownership=file_get_contents(__DIR__.'/../sql/20261208_engineering_building_ownership.sql');
if ($base===false || $ownership===false) throw new RuntimeException('Engineering SQL missing');
if (!preg_match('/building_id\\s+BIGINT\\s+UNSIGNED\\s+NOT\\s+NULL/i',$base)) {
 throw new RuntimeException('New engineering memos must require a building at database level');
}
if (!str_contains($ownership,'ix_engineering_building_history')) {
 throw new RuntimeException('Building history index missing');
}
echo "Engineering schema ownership contract PASS\n";
