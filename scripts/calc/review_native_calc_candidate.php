<?php
declare(strict_types=1);

// Confidential read-only bridge to the existing native preflight, not a
// web endpoint. Input must come from an authorized private source review.
// No database access or source/Deal identity, commercial or import approval.
if (PHP_SAPI !== 'cli') {http_response_code(404);exit(2);}
require_once __DIR__.'/../../office-independent/src/Calculation/OfficeCalcExternalImportPreflight.php';

try {
    $limit=32*1024*1024;
    $raw=stream_get_contents(STDIN,$limit+1);
    if (!is_string($raw)||strlen($raw)>$limit) throw new DomainException('payload size');
    $candidate=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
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
    echo json_encode(['contract'=>'office-calc-access-native-preflight-v1',
        'status'=>$result['status'],'line_count'=>$result['line_count'],
        'source_identity_verified'=>false,'commercial_reconciled'=>false,
        'canonical_import_performed'=>false,'import_approved'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    // No original records, paths, amounts or exception details in logs.
    fwrite(STDERR,"CALC_NATIVE_PREFLIGHT_BLOCKED: native_review_required\n");
    exit(2);
}
