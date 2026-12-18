<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Calculation/OfficeCalcExternalRevisionPlan.php';

(function (): void {
    $make=static function(string $letter,string $date,string $origin='embedded_modified',?int $version=null,int $calculation=17): array {
        $row=['calculation_id'=>$calculation,'source_sha256'=>str_repeat($letter,64),
            'modified_at_utc'=>$date,'modified_origin'=>$origin];
        if ($version!==null) $row['version_id']=$version;
        return $row;
    };
    $expect=static function(bool $ok,string $why): void {
        if (!$ok) throw new RuntimeException($why);
    };
    $reject=static function(callable $fn): void {
        try {$fn();} catch (DomainException $e) {return;}
        throw new RuntimeException('Invalid external revision evidence accepted');
    };
    $class=\Brebo\Office\Calculation\OfficeCalcExternalRevisionPlan::class;
    $expect($class::embeddedDutchModified('2026-07-14T13:15:00')['modified_at_utc']==='2026-07-14T11:15:00Z','Summer UTC offset');
    $expect($class::embeddedDutchModified('2026-01-02T13:15:00')['modified_at_utc']==='2026-01-02T12:15:00Z','Winter UTC offset');
    $expect($class::embeddedDutchModified('__OFFICE_NULL_REVIEW__')===null,'Missing date fallback');
    foreach(['2026-10-25T02:30:00','2026-03-29T02:30:00','2026-02-30T00:00:00','2026-01-01'] as $date)
        $reject(fn()=>$class::embeddedDutchModified($date));
    $reject(fn()=>$class::embeddedDutchModified('2026-01-01T10:00:00','2026-01-01T11:00:00'));
    $a=$make('a','2026-10-01T10:00:00Z');
    $b=$make('b','2026-10-02T10:00:00.1Z');
    $c=$make('c','2026-10-03T10:00:00Z');
    $copy=$make('b','2026-12-01T12:00:00Z','provider_modified');
    $plan=$class::plan(17,[],[$c,$copy,$a,$b]);
    $expect($plan['status']==='chronology_proposed','Chronology was not proposed');
    $expect(array_column($plan['chronology'],'source_sha256')===array_column([$a,$b,$c],'source_sha256'),'Wrong chronological order');
    $expect($plan['duplicate_source_count']===1,'Provider copy was counted as a revision');
    $expect($plan['chronology'][1]['modified_at_utc']==='2026-10-02T10:00:00.100000Z','Subsecond precision lost');
    $expect($plan['latest_source_sha256']===$c['source_sha256'],'Wrong latest source');
    $expect(!$plan['active_version_changed']&&!$plan['canonical_import_performed']&&!$plan['import_approved'],'A plan must not authorize or mutate');
    $stored=$b+['version_id'=>88];
    $plan=$class::plan(17,[$stored],[$a,$c,$b,$copy]);
    $expect($plan['duplicate_source_count']===2,'Existing hash was imported again');
    $expect(array_column($plan['chronology'],'action')===['propose_historical_revision','keep_existing_revision','propose_new_revision'],'Backfill changed stored identity or chronology');
    $expect($plan['chronology'][1]['version_id']===88,'Existing version identity changed');
    $expect(count($plan['proposals'])===2,'Wrong proposal count');
    $plan=$class::plan(17,[$stored],[$copy]);
    $expect($plan['proposals']===[]&&$plan['latest_source_sha256']===$b['source_sha256'],'Copy became latest revision');
    $sameTime=$make('d','2026-10-02T10:00:00.100000Z');
    $fallbackA=$make('e','2026-10-04T10:00:00Z','filesystem_modified');
    $fallbackB=$make('e','2026-10-05T10:00:00Z','provider_modified');
    foreach ([
        [[$stored],[$sameTime,$c]],
        [[],[$fallbackA,$fallbackB]],
        [[$stored],[$make('b','2026-10-09T00:00:00Z')]],
        [[],[$b,$make('b','2026-10-09T00:00:00Z')]],
    ] as [$history,$new]) {
        $plan=$class::plan(17,$history,$new);
        $expect($plan['status']==='manual_review_required'&&$plan['proposals']===[]&&$plan['latest_source_sha256']===null,'Ambiguous evidence must block a proposal');
    }
    foreach ([
        $make('a','2026-02-30T00:00:00Z'),
        $make('a','2026-10-01T10:00:00'),
        $make('a','2026-10-01T10:00:00+02:00'),
        $make('a','2026-10-01T24:00:00Z'),
        $make('a','2026-10-01T10:00:00Z','upload_time'),
        $make('a','2026-10-01T10:00:00Z','embedded_modified',null,18),
        $make('a','2026-10-01T10:00:00Z','embedded_modified',90),
        $make('x','2026-10-01T10:00:00Z'),
    ] as $invalid) $reject(static fn()=>$class::plan(17,[],[$invalid]));
    $reject(static fn()=>$class::plan(17,[$stored,$stored],[]));
    $reject(static fn()=>$class::plan(17,[$stored,$a+['version_id'=>88]],[]));
    $expect($class::plan(17,[],[])['proposals']===[],'Empty batch invented a revision');
    echo "OFFICE_CALC_EXTERNAL_REVISION_PLAN=PASS\n";
})();
