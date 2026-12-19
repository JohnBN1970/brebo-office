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

        // Once the first imported source is confirmed, later .calc uploads
        // still append to the same canonical calculation as immutable history.
        $db->prepare('UPDATE calculation_versions SET status=? WHERE id=?')
            ->execute(['external_confirmed',$active]);
        $confirmedBefore=$audit->state($draft);
        $laterReview=$make('f','2026-11-15T10:00:00Z');
        $later=$append($laterReview);
        $expect($later['status']==='historical_revision_stored'&&!$later['active_version_changed']
            &&$later['version_id']!==$active,'new_upload_after_confirmation_becomes_history_revision');
        $afterLater=$counts();
        $changedEnvelope=$laterReview;$changedEnvelope['upload_job_id']=str_repeat('1',32);
        $changedEnvelope['preview_review_sha256']=str_repeat('2',64);
        $duplicateAfterConfirm=$append($changedEnvelope);
        $expect($duplicateAfterConfirm['status']==='already_registered'
            &&$duplicateAfterConfirm['version_id']===$later['version_id']
            &&$counts()===$afterLater,'confirmed_source_reupload_is_idempotent');
        $confirmedAfter=$audit->state($draft);
        $expect((int)$confirmedAfter['version']['id']===$active
            &&$confirmedAfter['version']['status']==='external_confirmed'
            &&$confirmedAfter['lines']===$confirmedBefore['lines'],'later_source_does_not_replace_active_revision');

        $q=$db->prepare('SELECT version_id FROM office_calc_external_version_sources WHERE calculation_id=? ORDER BY modified_at_utc');
        $q->execute([$native]);$chronology=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
        $expect($chronology===[$older['version_id'],$first['version_id'],$later['version_id']],'source_dates_not_version_numbers_define_history');
        $state=$audit->state($draft);
        $expect((int)$state['version']['id']===$active&&$state['lines']===$before['lines']
            &&\Brebo\Office\Crm\OfficeOrderNumbers::calculation($db,$draft)===$number,'active_workbench_and_number_unchanged');
        // Restore the synthetic active draft for the following real HTTP workbench check.
        $db->prepare('UPDATE calculation_versions SET status=? WHERE id=?')->execute(['draft',$active]);
        $deny(fn()=>\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::create($db,$deal,$draft,$older['version_no'],$actor),
            'historical_source_cannot_create_quotation');

        // Complete raw hierarchy retained by the confirmed private review;
        // the native archive contains the independently reconciled priced row
        // only, and must remain inactive even when source texts are long.
        $archive=$make('e','2026-10-25T10:00:00Z');
        $candidate=$archive['candidate'];unset($archive['candidate']);
        $candidate['source_row_count']=5;$candidate['unprojected_data_ordinals']=[1,2,4,5];
        $candidate['pairs'][0]['source_key']='data:3';$candidate['pairs'][0]['evidence']['source_key']='data:3';
        $base=['groep'=>'G','paragraaf'=>'P','aantal'=>'0','prijs'=>'0','kosteneh'=>'0','norm'=>'0','minuten'=>'0'];
        $archive['contract']='office-calc-confirmed-external-structure-archive-v1';
        $archive['mapping_complete']=false;$archive['archive_only']=true;$archive['structure_archive_confirmed']=true;
        $archive['structure_evidence']=[
            'contract'=>'office-calc-access-structure-evidence-v1','source_sha256'=>$candidate['source_sha256'],
            'source_manifest_sha256'=>$archive['source_manifest_sha256'],
            'records'=>[
                ['ordinal'=>1,'parent_ordinal'=>null,'kind'=>'group_candidate'],
                ['ordinal'=>2,'parent_ordinal'=>1,'kind'=>'paragraph_candidate'],
                ['ordinal'=>3,'parent_ordinal'=>2,'kind'=>'priced_leaf'],
                ['ordinal'=>4,'parent_ordinal'=>2,'kind'=>'nonfinancial_leaf_candidate'],
                ['ordinal'=>5,'parent_ordinal'=>1,'kind'=>'closure_candidate']],
            'source_records'=>[
                array_merge($base,['rectype'=>'8','omschrijving'=>'FICTIEF groep']),
                array_merge($base,['rectype'=>'4','omschrijving'=>'FICTIEF paragraaf']),
                array_merge($base,['rectype'=>'0','volgnr'=>'1','tabs'=>'0','aantal'=>'2','prijs'=>'3',
                    'kosteneh'=>'23','norm'=>'0.5','minuten'=>'30','omschrijving'=>$candidate['pairs'][0]['row']['description'],'eenheid'=>'st']),
                array_merge($base,['rectype'=>'0','volgnr'=>'2','tabs'=>'0','omschrijving'=>str_repeat('fictieve notitie ',100)]),
                array_merge($base,['rectype'=>'16'])],
            'native_candidate'=>$candidate,'structure_semantics_verified'=>false,'canonical_import_performed'=>false,'import_approved'=>false];
        $beforeArchive=$counts();
        $bad=$archive;$bad['structure_archive_confirmed']=false;
        $deny(fn()=>$append($bad),'unconfirmed_structure_archive_rejected');
        $bad=$archive;$bad['mapping_complete']=true;
        $deny(fn()=>$append($bad),'structure_archive_cannot_claim_mapping_complete');
        $bad=$archive;$bad['structure_evidence']['records'][2]['parent_ordinal']=1;
        $deny(fn()=>$append($bad),'structure_archive_wrong_parent_rejected');
        $bad=$archive;$bad['structure_evidence']['source_manifest_sha256']=str_repeat('b',64);
        $deny(fn()=>$append($bad),'structure_archive_manifest_mismatch_rejected');
        $bad=$archive;$bad['structure_evidence']['source_records'][3]['prijs']='0.01';
        $deny(fn()=>$append($bad),'structure_archive_unmapped_cost_rejected');
        $expect($counts()===$beforeArchive,'structure_archive_rejections_atomic');
        $saved=$append($archive);
        $expect($saved['status']==='historical_revision_stored'&&$saved['structure_archive_only']
            &&$saved['source_record_count']===5&&!$saved['approved_for_execution'],'confirmed_structure_archive_stored_inactive');
        $q=$db->prepare('SELECT s.review_sha256,s.source_manifest_sha256,v.status FROM office_calc_external_version_sources s JOIN calculation_versions v ON v.id=s.version_id WHERE v.id=?');
        $q->execute([$saved['version_id']]);$binding=$q->fetch(PDO::FETCH_ASSOC);
        $expect($binding['status']==='external_history'&&$binding['source_manifest_sha256']===$archive['source_manifest_sha256']
            &&$binding['review_sha256']===hash('sha256',json_encode($archive,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)),
            'structure_archive_exact_private_review_bound');
        $q=$db->prepare('SELECT COUNT(*) FROM calculation_lines WHERE version_id=?');$q->execute([$saved['version_id']]);
        $expect((int)$q->fetchColumn()===1,'structure_archive_only_priced_native_rows');
        $afterArchive=$counts();
        $again=$append($archive);
        $expect($again['status']==='already_registered'&&$again['version_id']===$saved['version_id']&&$counts()===$afterArchive,
            'structure_archive_repeat_idempotent');
        $bad=$archive;$bad['structure_evidence']['source_records'][3]['omschrijving']='other raw text';
        $deny(fn()=>$append($bad),'changed_raw_private_review_rejected_even_with_same_financials');
        $expect($counts()===$afterArchive&&(int)$audit->state($draft)['version']['id']===$active,
            'structure_archive_keeps_active_revision');
        $deny(fn()=>\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::create($db,$deal,$draft,$saved['version_no'],$actor),
            'structure_archive_cannot_create_quotation');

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
