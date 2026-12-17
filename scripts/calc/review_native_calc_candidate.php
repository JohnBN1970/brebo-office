<?php
declare(strict_types=1);

// Confidential read-only bridge to the existing native preflight, not a
// web endpoint. Input must come from an authorized private source review.
// No database access or source/Deal identity, commercial or import approval.
if (PHP_SAPI !== 'cli') {http_response_code(404);exit(2);}
require_once __DIR__.'/../../office-independent/src/Calculation/OfficeCalcExternalImportPreflight.php';

// Confirm the complete ordered source-record inventory is consistent with the
// native priced projection. This is structural consistency, not source
// authenticity, interpretation of headings or authorization for persistence.
function reviewStructure(array $package): array
{
    $hash=$package['source_sha256']??null;
    $manifest=$package['source_manifest_sha256']??null;
    $candidate=$package['native_candidate']??null;
    $rows=$package['source_records']??null;
    $links=$package['records']??null;
    $fail=static function (): never { throw new DomainException('structure evidence'); };
    if (!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash)
        ||!is_string($manifest)||!preg_match('/^[a-f0-9]{64}$/D',$manifest)
        ||!is_array($candidate)||($candidate['source_sha256']??null)!==$hash
        ||!is_array($rows)||!array_is_list($rows)||count($rows)<1||count($rows)>10000
        ||!is_array($links)||!array_is_list($links)||count($links)!==count($rows)
        ||($candidate['source_row_count']??null)!==count($rows)
        ||!is_array($candidate['pairs']??null)||!array_is_list($candidate['pairs'])
        ||!is_array($candidate['source_commercial_evidence']??null)) $fail();
    foreach (['structure_semantics_verified','canonical_import_performed','import_approved'] as $key) {
        if (($package[$key]??null)!==false) $fail();
    }
    $priced=[];
    foreach ($candidate['pairs'] as $pair) {
        $key=$pair['source_key']??null;
        if (!is_string($key)||!preg_match('/^data:([1-9][0-9]{0,4})$/D',$key,$m)) $fail();
        $ordinal=(int)$m[1];
        if ($ordinal>count($rows)||isset($priced[$ordinal])||!is_array($pair['row']??null)) $fail();
        $priced[$ordinal]=$pair['row'];
    }
    $unprojected=[];
    $groups=[];$paragraphs=[];$closures=[];$positions=[];$sourceKeys=[];$kinds=[];
    $empty=['','__OFFICE_NULL_REVIEW__'];
    foreach ($rows as $i=>$row) {
        $n=$i+1;
        if (!is_array($row)||array_is_list($row)) $fail();
        foreach ($row as $value) if (!is_string($value)) $fail();
        $type=$row['rectype']??null;$group=$row['groep']??null;$paragraph=$row['paragraaf']??null;
        if (!in_array($type,['0','4','8','16'],true)
            ||!is_string($group)||in_array($group,$empty,true)||!is_string($paragraph)) $fail();
        // JSON tuple keys preserve string identity, including numeric labels.
        $g=json_encode([$group],JSON_THROW_ON_ERROR);
        $p=json_encode([$group,$paragraph],JSON_THROW_ON_ERROR);
        $sourceKeys[$n]=[$g,$p];
        if (!isset($priced[$n])) $unprojected[]=$n;
        if ($type!=='0'&&isset($priced[$n])) $fail();
        switch ($type) {
            case '8':
                if (isset($groups[$g])) $fail();
                $groups[$g]=$n;$kinds[$n]='group_candidate';break;
            case '4':
                if (isset($paragraphs[$p])) $fail();
                $paragraphs[$p]=$n;$kinds[$n]='paragraph_candidate';break;
            case '16':
                if (isset($closures[$g])) $fail();
                $closures[$g]=$n;$kinds[$n]='closure_candidate';break;
            case '0':
                foreach (['volgnr','tabs'] as $key) {
                    if (!is_string($row[$key]??null)||in_array($row[$key],$empty,true)) $fail();
                }
                $pos=json_encode([$group,$paragraph,$row['volgnr'],$row['tabs']],JSON_THROW_ON_ERROR);
                if (isset($positions[$pos])) $fail();
                $positions[$pos]=true;
                if (isset($priced[$n])) {
                    if (($row['omschrijving']??null)!==($priced[$n]['description']??null)
                        ||($row['eenheid']??null)!==($priced[$n]['unit']??null)) $fail();
                    $kinds[$n]='priced_leaf';
                } else {
                    foreach (['aantal','prijs','kosteneh','norm','minuten'] as $field) {
                        $v=$row[$field]??null;
                        if (!is_string($v)||(!in_array($v,$empty,true)
                            &&!preg_match('/^[+-]?0+(?:\\.0+)?(?:[eE][+-]?[0-9]{1,3})?$/D',$v))) $fail();
                    }
                    $kinds[$n]='nonfinancial_leaf_candidate';
                }
                break;
            default:$fail();
        }
    }
    if (!$groups||array_diff_key($groups,$closures)||array_diff_key($closures,$groups)
        ||($candidate['unprojected_data_ordinals']??null)!==$unprojected) $fail();
    $counts=[];
    foreach ($links as $i=>$link) {
        $n=$i+1;[$g,$p]=$sourceKeys[$n];$kind=$kinds[$n];
        $parent=match($kind) {
            'group_candidate'=>null,
            'closure_candidate','paragraph_candidate'=>$groups[$g]??0,
            default=>$paragraphs[$p]??0,
        };
        if ($parent===0||$parent===$n||!is_array($link)||count($link)!==3
            ||($link['ordinal']??null)!==$n||($link['kind']??null)!==$kind
            ||!array_key_exists('parent_ordinal',$link)||$link['parent_ordinal']!==$parent) $fail();
        $counts[$kind]=($counts[$kind]??0)+1;
    }
    return ['record_count'=>count($rows),'record_kinds'=>$counts];
}

try {
    $limit=32*1024*1024;
    $raw=stream_get_contents(STDIN,$limit+1);
    if (!is_string($raw)||strlen($raw)>$limit) throw new DomainException('payload size');
    $candidate=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    $structure=null;
    if (is_array($candidate)&&($candidate['contract']??null)==='office-calc-access-structure-evidence-v1') {
        $structure=reviewStructure($candidate);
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
        'structure_record_inventory'=>$structure,'structure_semantics_verified'=>false,
        'source_identity_verified'=>false,'commercial_reconciled'=>false,
        'canonical_import_performed'=>false,'import_approved'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    // No original records, paths, amounts or exception details in logs.
    fwrite(STDERR,"CALC_NATIVE_PREFLIGHT_BLOCKED: native_review_required\n");
    exit(2);
}
