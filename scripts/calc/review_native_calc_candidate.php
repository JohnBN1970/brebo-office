<?php
declare(strict_types=1);

// Confidential read-only bridge to the existing native preflight, not a
// web endpoint. Input must come from an authorized private source review.
// No database access or source/Deal identity, commercial or import approval.
if (PHP_SAPI !== 'cli') {http_response_code(404);exit(2);}
$base=dirname(__DIR__,2);
if (basename(__DIR__)==='archive-worker' && basename(dirname(__DIR__))==='runtime') {
    $marker=$base.'/.office-source-sha';
    if (!preg_match('/^[a-f0-9]{40}$/D',basename($base)) || !is_file($marker) || is_link($marker)
        || trim((string)file_get_contents($marker))!==basename($base)) exit(2);
    $preflight=$base.'/src/Calculation/OfficeCalcExternalImportPreflight.php';
} elseif (basename(__DIR__)==='calc' && basename(dirname(__DIR__))==='scripts') {
    $preflight=$base.'/office-independent/src/Calculation/OfficeCalcExternalImportPreflight.php';
} else exit(2);
if (!is_file($preflight) || is_link($preflight)) exit(2);
require_once $preflight;

try {
    $limit=32*1024*1024;
    $raw=stream_get_contents(STDIN,$limit+1);
    if (!is_string($raw)||strlen($raw)>$limit) throw new DomainException('payload size');
    $candidate=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    $structure=null;
    if (is_array($candidate)&&($candidate['contract']??null)==='office-calc-access-structure-evidence-v1') {
        $structure=\Brebo\Office\Calculation\OfficeCalcExternalImportPreflight::reviewStructure($candidate);
        $candidate=$candidate['native_candidate'];
    }
    if (!is_array($candidate)||($candidate['contract']??null)!=='office-calc-access-native-candidate-v1'
        ||($candidate['mapping_version']??null)!=='access-v29-simple-direct-candidate-v1'
        ||($candidate['rate_scope']??null)!=='file_level_candidate_only') throw new DomainException('payload contract');
    foreach (['source_identity_verified','source_rule_semantics_verified','commercial_reconciled',
              'canonical_import_performed','import_approved'] as $key) {
        if (($candidate[$key]??null)!==false) throw new DomainException('payload boundary');
    }
    $result=\Brebo\Office\Calculation\OfficeCalcExternalImportPreflight::review(
        $candidate['source_sha256'], $candidate['mapping_version'],
        $candidate['pairs'], $candidate['source_totals']
    );
    $budget=$structure!==null?\Brebo\Office\Calculation\OfficeCalcExternalImportPreflight::reviewWorkBudgetProjection($candidate,$result):null;
    // Optional source trace remains read-only evidence. Confirm it belongs
    // to the same candidate and has the same exact direct-cost basis. This
    // is not authentication of the payload or native commercial calculation.
    $attached=false;
    if (array_key_exists('source_commercial_evidence',$candidate)) {
        $commercial=$candidate['source_commercial_evidence'];
        if (!is_array($commercial)
            ||($commercial['contract']??null)!=='office-calc-access-commercial-evidence-v1'
            ||($commercial['source_sha256']??null)!==$result['source_sha256']
            ||($commercial['source_commercial_trace_reconciled']??null)!==true
            ||!is_array($commercial['tail_rows']??null)||!array_is_list($commercial['tail_rows'])
            ||count($commercial['tail_rows'])<6||count($commercial['tail_rows'])>1000) {
            throw new DomainException('source commercial evidence contract');
        }
        foreach (['native_commercial_binding_verified','source_identity_verified',
                  'canonical_import_performed','import_approved'] as $key) {
            if (($commercial[$key]??null)!==false) throw new DomainException('commercial evidence boundary');
        }
        $direct=$commercial['direct_source_decimal']??null;
        if (!is_string($direct)||!preg_match('/^(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,24})?$/D',$direct)
            ||bccomp($direct,$result['direct_total'],24)!==0) {
            throw new DomainException('source commercial direct basis');
        }
        $attached=true;
    }
    echo json_encode(['contract'=>'office-calc-access-native-preflight-v1',
        'status'=>$result['status'],'line_count'=>$result['line_count'],
        'source_commercial_trace_attached'=>$attached,
        'structure_record_inventory_checked'=>$structure!==null,
        'structure_record_inventory'=>$structure,'work_budget_projection'=>$budget,'structure_semantics_verified'=>false,
        'source_identity_verified'=>false,'commercial_reconciled'=>false,
        'canonical_import_performed'=>false,'import_approved'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    // No original records, paths, amounts or exception details in logs.
    fwrite(STDERR,"CALC_NATIVE_PREFLIGHT_BLOCKED: native_review_required\n");
    exit(2);
}
