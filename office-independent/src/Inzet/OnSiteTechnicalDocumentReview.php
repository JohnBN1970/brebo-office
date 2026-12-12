<?php
declare(strict_types=1);
namespace Brebo\Office\Inzet;

use DomainException;
use PDO;

require_once dirname(__DIR__).'/WorkingBudget/OfficeProjectMaterialPreparation.php';

/**
 * Human technical attestation on an exact existing project document.
 * The canonical document source registry records provenance; the existing
 * immutable OnSite release is the allocation and publication record.
 *
 * One complete accepted material row, one work package. Partial allocation,
 * reallocation and machine validation of the attachment's cuts are not implied.
 * This is not a purchase or a modification of the accepted financial baseline.
 */
final class OnSiteTechnicalDocumentReview
{
    private const SOURCE='office_cutting_review_v1';
    public const MIMES=['application/pdf','text/plain','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];

    public function __construct(private readonly PDO $db){}

    /** Called under the same project/WBS/document locks as the package release. */
    public function record(int $actor,int $project,int $node,int $wbsRevision,int $releaseRevision,
        array $recipients,array $documents,array $originals,?array $review):void
    {
        if(!$this->db->inTransaction())throw new \LogicException('technical_review_requires_transaction');
        if($recipients===[]){
            if($review!==null)throw new DomainException('technical_review_requires_recipients');
            return; // A withdrawal must remain possible.
        }
        $tagged=[];
        foreach($documents as $id=>$kind){
            $records=$this->tags((int)$id);
            if($records!==[])$tagged[(int)$id]=$records;
        }
        if($review===null){
            if($tagged!==[])throw new DomainException('technical_review_must_be_repeated');
            return;
        }
        $rowId=$review['source_row_id']??null;$baselineId=$review['baseline_id']??null;
        $documentId=$review['document_id']??null;$sourceHash=$review['source_sha256']??null;
        $documentHash=$review['document_sha256']??null;
        if(($review['confirmed']??null)!==true||!self::id($rowId)||!is_int($baselineId)||$baselineId<1
            ||!is_int($documentId)||$documentId<1||!self::hash($sourceHash)||!self::hash($documentHash)
            ||($documents[$documentId]??null)!=='instruction'||!isset($originals[$documentId])
            ||array_diff(array_keys($tagged),[$documentId])!==[])
            throw new DomainException('technical_review_invalid');
        $prep=(new \Brebo\Office\WorkingBudget\OfficeProjectMaterialPreparation($this->db))
            ->forWorkPackage($actor,$project,$node,$wbsRevision);
        if($prep===null||$prep['baseline_id']!==$baselineId||!hash_equals($prep['source_sha256'],$sourceHash))
            throw new DomainException('technical_review_stale_baseline');
        $material=null;
        foreach($prep['materials'] as $candidate)if($candidate['source_row_id']===$rowId)$material=$candidate;
        if($material===null||$material['physical_quantity']===null||$material['unit']===null
            ||bccomp($material['physical_quantity'],'0',4)<=0)
            throw new DomainException('technical_review_material_missing');
        $original=$originals[$documentId];
        if(!is_array($original)||!hash_equals($documentHash,(string)$original['sha256'])
            ||!in_array($original['mime_type'],self::MIMES,true))
            throw new DomainException('technical_review_document_changed');
        // Do not retrospectively turn an already published ordinary attachment
        // into a technical allocation. A dedicated document must be selected.
        $tags=$tagged[$documentId]??[];
        if($tags===[]){
            $q=$this->db->prepare('SELECT 1 FROM office_onsite_package_documents WHERE document_id=? LIMIT 1');
            $q->execute([$documentId]);
            if($q->fetchColumn()!==false)throw new DomainException('technical_review_requires_dedicated_document');
        }
        foreach($tags as $tag){
            $old=self::parse($tag);
            if($old===null||$old['project']!==$project||$old['baseline']!==$baselineId
                ||$old['row']!==$rowId||$old['node']!==$node||$old['original']!==(int)$original['original_id'])
                throw new DomainException('technical_review_document_already_bound');
        }
        // Every release takes the canonical project lock before the WBS lock.
        // Therefore competing allocations of the same accepted row serialize.
        $prefix='v1:'.$project.':'.$baselineId.':'.$rowId.':';
        $q=$this->db->prepare('SELECT source_external_id FROM office_document_sources
            WHERE source_system=? AND source_external_id LIKE ?');
        $q->execute([self::SOURCE,$prefix.'%']);
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $tag){
            $old=self::parse($tag);
            if($old===null||$old['node']!==$node)throw new DomainException('technical_review_already_allocated');
        }
        $binding=['project'=>$project,'baseline'=>$baselineId,'row'=>$rowId,'node'=>$node,
            'wbs'=>$wbsRevision,'release'=>$releaseRevision,'original'=>(int)$original['original_id'],'actor'=>$actor];
        $tag='v1:'.implode(':',$binding).':'.self::proof($binding,$sourceHash,$documentHash);
        if(strlen($tag)>255)throw new DomainException('technical_review_identity_too_long');
        $q=$this->db->prepare('INSERT INTO office_document_sources(document_id,source_system,source_external_id) VALUES(?,?,?)');
        $q->execute([$documentId,self::SOURCE,$tag]);
    }

    /**
     * Old/ordinary packages need no Calc dependency. Technical releases are
     * hidden in their entirety if the accepted basis or reviewed file changes.
     * The same check applies to list, download and acknowledgement.
     */
    public function current(int $project,int $node,int $revision):bool
    {
        try{
            $q=$this->db->prepare("SELECT link.document_id,link.original_id,link.category,r.wbs_revision,r.released_by,
                s.source_external_id,d.original_id AS current_original,d.lifecycle_status,o.sha256,o.storage_provider
                FROM office_onsite_package_documents link
                JOIN office_onsite_package_releases r ON r.project_id=link.project_id AND r.wbs_node_id=link.wbs_node_id AND r.release_revision=link.release_revision
                JOIN office_document_sources s ON s.document_id=link.document_id AND s.source_system=?
                LEFT JOIN office_documents d ON d.id=link.document_id
                LEFT JOIN office_document_originals o ON o.id=d.original_id
                WHERE link.project_id=? AND link.wbs_node_id=? AND link.release_revision=?");
            $q->execute([self::SOURCE,$project,$node,$revision]);
            $records=$q->fetchAll(PDO::FETCH_ASSOC);
            if($records===[])return true;
            $byDocument=[];
            foreach($records as $record)$byDocument[(int)$record['document_id']][]=$record;
            if(count($byDocument)!==1)return false;
            $baseline=(new \Brebo\Office\WorkingBudget\LockedBaselineLines($this->db))->forProject($project);
            if($baseline===null||!is_array($baseline['execution_snapshot']))return false;
            $snapshot=$baseline['execution_snapshot'];
            $sourceRows=\Brebo\Office\Calculation\OfficeCalcExecutionSnapshot::rowsById($snapshot);
            foreach($byDocument as $doc=>$history){
                $matches=0;
                foreach($history as $record){
                    $binding=self::parse($record['source_external_id']);
                    if($binding===null)return false;
                    if($binding['project']!==$project||$binding['node']!==$node||$binding['release']!==$revision)continue;
                    $matches++;
                    $source=$sourceRows[$binding['row']]??null;
                    if($binding['baseline']!==$baseline['baseline_id']||$binding['wbs']!==(int)$record['wbs_revision']
                        ||$binding['actor']!==(int)$record['released_by']
                        ||$record['category']!=='instruction'||$binding['original']!==(int)$record['original_id']
                        ||$binding['original']!==(int)$record['current_original']||$record['lifecycle_status']!=='active'
                        ||$record['storage_provider']!=='office_private'||!self::hash($record['sha256'])
                        ||!is_array($source)||!$source['included']||!in_array('material',$source['cost_types'],true)
                        ||$source['physical_quantity']===null||bccomp($source['physical_quantity'],'0',4)<=0
                        ||!hash_equals($binding['proof'],self::proof(array_diff_key($binding,['proof'=>true]),$snapshot['source_hash'],$record['sha256'])))
                        return false;
                    $context=$this->db->prepare("SELECT 1 FROM office_document_contexts c
                        WHERE c.document_id=? AND c.context_type='project' AND c.context_id=?
                        AND NOT EXISTS(SELECT 1 FROM office_document_contexts x WHERE x.document_id=c.document_id
                            AND NOT(x.context_type='project' AND x.context_id=?))");
                    $context->execute([$doc,(string)$project,(string)$project]);
                    if($context->fetchColumn()===false)return false;
                }
                if($matches!==1)return false;
            }
            return true;
        }catch(\Throwable){return false;}
    }

    private function tags(int $document):array
    {
        $q=$this->db->prepare('SELECT source_external_id FROM office_document_sources WHERE document_id=? AND source_system=?');
        $q->execute([$document,self::SOURCE]);return $q->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function proof(array $binding,string $sourceHash,string $documentHash):string
    {
        return hash('sha256',json_encode([$binding,$sourceHash,$documentHash],JSON_THROW_ON_ERROR));
    }

    private static function parse(mixed $value):?array
    {
        if(!is_string($value)||!preg_match('/^v1:([1-9][0-9]{0,18}):([1-9][0-9]{0,18}):([1-9][0-9]{0,18}):([1-9][0-9]{0,18}):([1-9][0-9]{0,18}):([1-9][0-9]{0,18}):([1-9][0-9]{0,18}):([1-9][0-9]{0,18}):([a-f0-9]{64})$/D',$value,$m))return null;
        foreach([1,2,4,5,6,7,8] as $i)if((string)(int)$m[$i]!==$m[$i])return null;
        return ['project'=>(int)$m[1],'baseline'=>(int)$m[2],'row'=>$m[3],'node'=>(int)$m[4],
            'wbs'=>(int)$m[5],'release'=>(int)$m[6],'original'=>(int)$m[7],'actor'=>(int)$m[8],'proof'=>$m[9]];
    }

    private static function id(mixed $value):bool{return is_string($value)&&preg_match('/^[1-9][0-9]{0,18}$/D',$value)===1;}
    private static function hash(mixed $value):bool{return is_string($value)&&preg_match('/^[a-f0-9]{64}$/D',$value)===1;}
}
