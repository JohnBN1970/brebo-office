<?php
declare(strict_types=1);

/** Synthetic confirmed-review fixtures for the real isolated MariaDB workbench acceptance. */
function exerciseExternalCalcHistory(PDO $db,int $draft,int $actor):void
{
    require_once dirname(__DIR__,2).'/office-independent/src/Calculation/OfficeCalcExternalHistoryStore.php';
    require_once dirname(__DIR__,2).'/office-independent/src/Quotation/OfficeCalculationQuotationDraft.php';
    require_once dirname(__DIR__,2).'/office-independent/src/Crm/OfficeOrderNumbers.php';
    $flags=[
        'OFFICE_BASE_PATH'=>'/office-test',
        'OFFICE_TEST_CALC_EXTERNAL_HISTORY_ENABLED'=>'enabled',
        'OFFICE_CALC_EXTERNAL_HISTORY_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_CALC_DRAFT_COLLABORATION_ENABLED'=>'enabled',
        'OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_CALC_LABOR_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_CALC_MARGIN_METHOD_SCHEMA_VERIFIED'=>'disabled',
        'OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED'=>'disabled',
    ];
    $previous=[];foreach ($flags as $k=>$v) {$previous[$k]=getenv($k);putenv($k.'='.$v);}
    $expect=static function(bool $ok,string $label):void {
        if (!$ok) throw new RuntimeException('EXTERNAL_HISTORY_FAILED='.$label);
        echo 'EXTERNAL_HISTORY_PASS='.$label.PHP_EOL;
    };
    $deny=static function(callable $fn,string $label) use ($expect):void {
        try {$fn();} catch (DomainException $e) {$expect(true,$label);return;}
        $expect(false,$label);
    };
    try {
        $audit=new \Brebo\Office\Calculation\OfficeCalcDraftCollaboration($db);
        $store=new \Brebo\Office\Calculation\OfficeCalcExternalHistoryStore($db);
        $before=$audit->state($draft);
        $native=(int)$before['calculation']['id'];
        $active=(int)$before['version']['id'];
        $number=\Brebo\Office\Crm\OfficeOrderNumbers::calculation($db,$draft);
        $q=$db->prepare('SELECT opportunity_id FROM office_calc_crm_drafts WHERE id=?');$q->execute([$draft]);$deal=(int)$q->fetchColumn();
        $rights=static fn(PDO $db,int $operator,int $opportunity):bool=>$operator===$actor&&$opportunity===$deal;
        $token=static fn():string=>$audit->token($audit->state($draft));
        $make=static function(string $letter,string $date) use ($native,$draft,$actor):array {
            $sha=str_repeat($letter,64);
            $row=['line_type'=>'item','description'=>'FICTIEF historische importregel','unit'=>'st','quantity'=>'2.0000',
                'labour_unit_cost'=>'20.0000','material_unit_cost'=>'3.0000','equipment_unit_cost'=>'0.0000',
                'subcontracting_unit_cost'=>'0.0000','other_unit_cost'=>'0.0000',
                'calc_labor_norm'=>'0.5000','calc_labor_hours'=>'1.0000','calc_labor_hourly_rate'=>'40.0000',
                'calc_labor_driver'=>'norm','source_details'=>'{"_office_rule_v1":{"type":"normal","vat_percent":"21.00"}}'];
            $components=['labor'=>'40','material'=>'6','equipment'=>'0','subcontract'=>'0','other'=>'0'];
            $evidence=['source_key'=>'data:1','quantity'=>'2','unit'=>'st','rule_type'=>'normal','vat_percent'=>'21',
                'entered_component_totals'=>$components,'direct_total'=>'46','option_total'=>'0',
                'labor_hours'=>'1','labor_norm'=>'0.5','labor_hourly_rate'=>'40','labor_driver'=>'norm'];
            // Independent, fictional source amounts; not derived by the native kernel.
            $tail=[
                ['itemtype'=>'32','loon'=>'40','materiaal'=>'6','totaal'=>'46'],
                ['itemtype'=>'1','percentage'=>'0.10','loon'=>'4','materiaal'=>'0.60','subtotaal'=>'4.60'],
                ['itemtype'=>'4','totaal'=>'50.60'],
                ['itemtype'=>'64','totaal'=>'50.60'],
                ['itemtype'=>'256','bedrag'=>'50.60','percentage'=>'0.21','subtotaal'=>'10.63'],
                ['itemtype'=>'512','bedrag'=>'0','percentage'=>'0.09','subtotaal'=>'0'],
                ['itemtype'=>'128','bedrag'=>'50.60','subtotaal'=>'10.63','totaal'=>'61.23'],
            ];
            $candidate=['contract'=>'office-calc-access-native-candidate-v1',
                'mapping_version'=>'access-v29-simple-direct-candidate-v1','source_sha256'=>$sha,
                'pairs'=>[['source_key'=>'data:1','row'=>$row,'evidence'=>$evidence]],
                'source_totals'=>['component_totals'=>$components,'direct_total'=>'46','options_total'=>'0',
                    'labor_hours'=>'1','option_labor_hours'=>'0'],
                'source_row_count'=>1,'unprojected_data_ordinals'=>[],'rate_scope'=>'file_level_candidate_only',
                'source_identity_verified'=>false,'source_rule_semantics_verified'=>false,
                'commercial_reconciled'=>false,'canonical_import_performed'=>false,'import_approved'=>false,
                'source_commercial_evidence'=>['contract'=>'office-calc-access-commercial-evidence-v1',
                    'source_sha256'=>$sha,'tail_rows'=>$tail,'direct_source_decimal'=>'46',
                    'sale_ex_vat_display'=>'50.60','vat_display'=>'10.63','sale_incl_vat_display'=>'61.23',
                    'source_commercial_trace_reconciled'=>true,'native_commercial_binding_verified'=>false,
                    'source_identity_verified'=>false,'canonical_import_performed'=>false,'import_approved'=>false]];
            return ['contract'=>'office-calc-confirmed-external-review-v1','draft_id'=>$draft,
                'native_calculation_id'=>$native,'reviewed_by'=>$actor,'source_retained'=>true,
                'identity_confirmed'=>true,'mapping_complete'=>true,'source_manifest_sha256'=>str_repeat('f',64),
                'revision'=>['calculation_id'=>$native,'source_sha256'=>$sha,'modified_at_utc'=>$date,
                    'modified_origin'=>'embedded_modified'],'candidate'=>$candidate];
        };
        $append=static function(array $review,?string $expected=null,?int $operator=null) use ($store,$draft,$actor,$token,$rights):array {
            $raw=json_encode($review,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            return $store->append($draft,$operator??$actor,$expected??$token(),hash('sha256',$raw),$rights,
                static fn()=> $raw);
        };
        $counts=static function()use($db):array {
            return array_map(static fn($table)=>(int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn(),
                ['calculation_versions','calculation_lines','office_calc_external_version_sources','office_calc_crm_draft_changes']);
        };
        $originalCounts=$counts();
        $review=$make('a','2026-10-12T10:15:00Z');
        $bad=$review;$bad['candidate']['unprojected_data_ordinals']=[2];
        $deny(fn()=>$append($bad),'incomplete_source_mapping_rejected');
        $bad=$review;$bad['native_calculation_id']=$native+1;
        $deny(fn()=>$append($bad),'foreign_identity_rejected');
        $deny(fn()=>$append($review,str_repeat('0',64)),'stale_revision_rejected');
        $deny(fn()=>$append($review,null,9),'unauthorized_operator_rejected');
        $expect($counts()===$originalCounts,'negative_probes_no_partial_writes');
        putenv('OFFICE_TEST_CALC_EXTERNAL_HISTORY_ENABLED=disabled');
        $deny(fn()=>$append($review),'disabled_gate_rejected');
        putenv('OFFICE_TEST_CALC_EXTERNAL_HISTORY_ENABLED=enabled');
        $first=$append($review);
        $expect($first['status']==='historical_revision_stored'&&!$first['active_version_changed']
            &&!$first['approved_for_execution'],'first_history_saved');
        $q=$db->prepare('SELECT status,version_no,direct_cost,sales_price FROM calculation_versions WHERE id=?');
        $q->execute([$first['version_id']]);$v=$q->fetch(PDO::FETCH_ASSOC);
        $expect($v['status']==='external_history'&&(int)$v['version_no']===$first['version_no']
            &&bccomp((string)$v['direct_cost'],'46',8)===0&&bccomp((string)$v['sales_price'],'50.60',2)===0,
            'exact_source_amounts_stored_in_native_version');
        $q=$db->prepare('SELECT commercial_json,commercial_sha256 FROM office_calc_external_version_sources WHERE version_id=?');
        $q->execute([$first['version_id']]);$source=$q->fetch(PDO::FETCH_ASSOC);
        $expect(hash_equals($source['commercial_sha256'],hash('sha256',$source['commercial_json']))
            &&json_decode($source['commercial_json'],true,32,JSON_THROW_ON_ERROR)===$review['candidate']['source_commercial_evidence'],
            'original_commercial_evidence_bound');
        $afterFirst=$counts();
        $duplicate=$append($review);
        $expect($duplicate['status']==='already_registered'&&$duplicate['version_id']===$first['version_id']
            &&$counts()===$afterFirst,'same_source_idempotent');
        $conflict=$make('b','2026-10-12T10:15:00Z');
        $deny(fn()=>$append($conflict),'different_hash_same_date_rejected');
        $older=$append($make('c','2026-09-01T10:00:00Z'));
        $expect($older['version_no']>$first['version_no'],'backfill_does_not_renumber');
        $q=$db->prepare('SELECT version_id FROM office_calc_external_version_sources WHERE calculation_id=? ORDER BY modified_at_utc');
        $q->execute([$native]);$chronology=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
        $expect($chronology===[$older['version_id'],$first['version_id']],'source_dates_not_version_numbers_define_history');
        $state=$audit->state($draft);
        $expect((int)$state['version']['id']===$active&&$state['lines']===$before['lines']
            &&\Brebo\Office\Crm\OfficeOrderNumbers::calculation($db,$draft)===$number,'active_workbench_and_number_unchanged');
        $deny(fn()=>\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::create($db,$deal,$draft,$older['version_no'],$actor),
            'historical_source_cannot_create_quotation');

        // Deliberate audit failure must roll back native version, rows and
        // commercial source binding as one transaction.
        $beforeFailure=$counts();
        $db->exec("CREATE TRIGGER reject_external_history_audit BEFORE INSERT ON office_calc_crm_draft_changes
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic rollback'");
        try {
            $failed=false;
            try {$append($make('d','2026-11-01T10:00:00Z'));} catch (PDOException $e) {$failed=true;}
            $expect($failed&&$counts()===$beforeFailure,'audit_failure_rolls_back_everything');
        } finally {$db->exec('DROP TRIGGER reject_external_history_audit');}
    } finally {
        foreach ($previous as $k=>$v) putenv($v===false?$k:$k.'='.$v);
    }
}
