<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use PDO;
use RuntimeException;
use Closure;
use Throwable;

final class OfficeAiKnowledgeStore
{
    private readonly PDO $db;
    private readonly Closure $authorize;
    private readonly Closure $validateSource;

    public function __construct(PDO $db,Closure $authorize,?Closure $validateSource=null)
    {
        $this->db=$db;$this->authorize=$authorize;
        if($validateSource===null){
            require_once __DIR__.'/OfficeAiKnowledgeSourceValidator.php';
            $validateSource=Closure::fromCallable(new OfficeAiKnowledgeSourceValidator($db));
        }
        $this->validateSource=$validateSource;
    }

    private function access(string $actor, string $type, string $scope, string $action): void
    {
        if (!preg_match('/^[1-9][0-9]{0,30}$/D', $actor)
            || !in_array($type, ['company','deal','project'], true)
            || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $scope)
            || ($this->authorize)($actor, $type, $scope, $action) !== true) {
            throw new RuntimeException('knowledge_access_denied');
        }
    }

    /** Revalidate source-backed evidence at every shared knowledge read boundary. */
    private function sourceReadable(string $actor,string $type,string $scope,array $row):bool
    {
        return $this->validateSource===null
            || ($this->validateSource)($actor,$type,$scope,(string)($row['domain_code']??''),$row)===true;
    }

    public function create(string $actor, string $type, string $scope, string $domain,
        string $title, string $content, string $source): string
    {
        $this->access($actor, $type, $scope, 'create');
        if (!preg_match('/^[a-z0-9_-]{1,64}$/D', $domain)
            || trim($title) === '' || strlen($title) > 255
            || trim($content) === '' || strlen($content) > 100000
            || trim($source) === '' || strlen($source) > 1000) {
            throw new RuntimeException('knowledge_invalid_input');
        }
        $id = bin2hex(random_bytes(16));
        $q = $this->db->prepare('INSERT INTO office_ai_knowledge_revisions
            (knowledge_id,revision,scope_type,scope_id,domain_code,title,content,source_reference,content_sha256,authored_by)
            VALUES (?,1,?,?,?,?,?,?,?,?)');
        $q->execute([$id,$type,$scope,$domain,$title,$content,$source,hash('sha256',$content),$actor]);
        return $id;
    }

    public function approve(string $actor, string $type, string $scope, string $id, int $revision,
        ?string $expectedHash = null, ?string $expectedDomain = null, bool $own = false): void
    {
        if ($own && ($type !== 'project' || $expectedHash === null || $expectedDomain === null)) {
            throw new RuntimeException('knowledge_approval_denied');
        }
        $this->access($actor, $type, $scope, $own ? 'approve_own' : 'review');
        if (!preg_match('/^[a-f0-9]{32}$/D',$id) || $revision<1 || $revision>4294967295
            || ($expectedHash===null)!==($expectedDomain===null)
            || ($expectedHash!==null && (!preg_match('/^[a-f0-9]{64}$/D',$expectedHash)
                || !preg_match('/^[a-z0-9_-]{1,64}$/D',$expectedDomain)))) {
            throw new RuntimeException('knowledge_invalid_input');
        }
        if ($this->db->inTransaction()) {
            throw new RuntimeException('knowledge_outer_transaction_denied');
        }
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT * FROM office_ai_knowledge_revisions
                WHERE knowledge_id=? AND scope_type=? AND scope_id=? ORDER BY revision DESC LIMIT 1 FOR UPDATE');
            $q->execute([$id,$type,$scope]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row || (int)$row['revision'] !== $revision || $row['status'] !== 'draft'
                || ((string)$row['authored_by'] === $actor) !== $own
                || !hash_equals($row['content_sha256'],hash('sha256',$row['content']))
                || ($expectedHash!==null && (!hash_equals($row['content_sha256'],$expectedHash)
                    || $row['domain_code']!==$expectedDomain))) {
                throw new RuntimeException('knowledge_approval_denied');
            }
            if(!$this->sourceReadable($actor,$type,$scope,$row))throw new RuntimeException('knowledge_source_unavailable');
            // Recheck the live review permission inside the same transaction.
            $this->access($actor, $type, $scope, $own ? 'approve_own' : 'review');
            $marker = $own ? 'self_approved=1,' : '';
            $q = $this->db->prepare("UPDATE office_ai_knowledge_revisions SET status='approved',$marker
                approved_by=?, approved_at=CURRENT_TIMESTAMP(6)
                WHERE knowledge_id=? AND revision=? AND status='draft'");
            $q->execute([$actor,$id,$revision]);
            if ($q->rowCount() !== 1) {
                throw new RuntimeException('knowledge_approval_conflict');
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function revise(string $actor, string $type, string $scope, string $id,
        int $expectedRevision, string $title, string $content, string $source,
        ?string $expectedHash = null, ?string $expectedDomain = null, ?string $expectedStatus = null): int
    {
        $this->access($actor, $type, $scope, 'create');
        if (trim($title) === '' || strlen($title) > 255 || trim($content) === ''
            || strlen($content) > 100000 || trim($source) === '' || strlen($source) > 1000
            || !preg_match('/^[a-f0-9]{32}$/D',$id) || $expectedRevision < 1 || $expectedRevision >= 4294967295
            || ($expectedHash===null)!==($expectedDomain===null) || ($expectedHash===null)!==($expectedStatus===null)
            || ($expectedHash!==null && (!preg_match('/^[a-f0-9]{64}$/D',$expectedHash)
                || !preg_match('/^[a-z0-9_-]{1,64}$/D',$expectedDomain) || !in_array($expectedStatus,['draft','approved','withdrawn'],true)))) {
            throw new RuntimeException('knowledge_invalid_input');
        }
        if ($this->db->inTransaction()) {
            throw new RuntimeException('knowledge_outer_transaction_denied');
        }
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT * FROM office_ai_knowledge_revisions
                WHERE knowledge_id=? AND scope_type=? AND scope_id=? ORDER BY revision DESC LIMIT 1 FOR UPDATE');
            $q->execute([$id,$type,$scope]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row || (int)$row['revision'] !== $expectedRevision
                || ($expectedHash!==null && (!hash_equals($row['content_sha256'],$expectedHash)
                    || !hash_equals($row['content_sha256'],hash('sha256',$row['content']))
                    || $row['domain_code']!==$expectedDomain || $row['status']!==$expectedStatus))) {
                throw new RuntimeException('knowledge_revision_conflict');
            }
            if(!$this->sourceReadable($actor,$type,$scope,$row))throw new RuntimeException('knowledge_source_unavailable');
            $this->access($actor,$type,$scope,'create');
            $next = $expectedRevision + 1;
            $q = $this->db->prepare('INSERT INTO office_ai_knowledge_revisions
                (knowledge_id,revision,scope_type,scope_id,domain_code,title,content,source_reference,content_sha256,authored_by)
                VALUES (?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$id,$next,$type,$scope,$row['domain_code'],$title,$content,$source,hash('sha256',$content),$actor]);
            $this->db->commit();
            return $next;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public function withdraw(string $actor, string $type, string $scope, string $id, int $revision, string $reason,
        ?string $expectedHash = null, ?string $expectedDomain = null, ?string $expectedStatus = null): void
    {
        $this->access($actor, $type, $scope, 'withdraw');
        if (!preg_match('/^[a-f0-9]{32}$/D',$id) || $revision<1 || $revision>4294967295
            || ($expectedHash===null)!==($expectedDomain===null) || ($expectedHash===null)!==($expectedStatus===null)
            || ($expectedHash!==null && (!preg_match('/^[a-f0-9]{64}$/D',$expectedHash)
                || !preg_match('/^[a-z0-9_-]{1,64}$/D',$expectedDomain) || !in_array($expectedStatus,['draft','approved'],true)))) {
            throw new RuntimeException('knowledge_invalid_input');
        }
        if (trim($reason) === '' || strlen($reason) > 1000) {
            throw new RuntimeException('knowledge_withdrawal_reason_required');
        }
        if ($this->db->inTransaction()) {
            throw new RuntimeException('knowledge_outer_transaction_denied');
        }
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT * FROM office_ai_knowledge_revisions
                WHERE knowledge_id=? AND scope_type=? AND scope_id=? ORDER BY revision DESC LIMIT 1 FOR UPDATE');
            $q->execute([$id,$type,$scope]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row || (int)$row['revision'] !== $revision || $row['status'] === 'withdrawn'
                || ($expectedHash!==null && (!hash_equals($row['content_sha256'],$expectedHash)
                    || !hash_equals($row['content_sha256'],hash('sha256',$row['content']))
                    || $row['domain_code']!==$expectedDomain || $row['status']!==$expectedStatus))) {
                throw new RuntimeException('knowledge_revision_conflict');
            }
            $this->access($actor,$type,$scope,'withdraw');
            $q = $this->db->prepare("UPDATE office_ai_knowledge_revisions SET status='withdrawn'
                WHERE knowledge_id=? AND revision=?");
            $q->execute([$id,$revision]);
            if ($q->rowCount() !== 1) {
                throw new RuntimeException('knowledge_withdrawal_conflict');
            }
            $q = $this->db->prepare('INSERT INTO office_ai_knowledge_withdrawals
                (knowledge_id,revision,withdrawn_by,reason) VALUES (?,?,?,?)');
            $q->execute([$id,$revision,$actor,$reason]);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Locate an existing source revision within an authorized scope. */
    public function findSource(string $actor,string $type,string $scope,string $domain,string $source):?string
    {
        $this->access($actor,$type,$scope,'read');
        if(!preg_match('/^[a-z0-9_-]{1,64}$/D',$domain)||trim($source)===''||strlen($source)>1000)
            throw new RuntimeException('knowledge_invalid_input');
        $q=$this->db->prepare('SELECT knowledge_id FROM office_ai_knowledge_revisions WHERE scope_type=? AND scope_id=? AND domain_code=? AND source_reference=? ORDER BY knowledge_id LIMIT 1');
        $q->execute([$type,$scope,$domain,$source]);$id=$q->fetchColumn();
        return is_string($id)?$id:null;
    }

    /** Idempotent publication of a fixed, immutable reference into an authorized knowledge scope.
     * The deterministic ID prevents repeated/concurrent imports from creating parallel drafts.
     */
    public function createReferenceOnce(string $actor,string $type,string $scope,string $domain,
        string $title,string $content,string $source):string
    {
        $this->access($actor,$type,$scope,'create');
        $this->access($actor,$type,$scope,'read');
        if(!preg_match('/^[a-z0-9_-]{1,64}$/D',$domain)||trim($title)===''||strlen($title)>255
            ||trim($content)===''||strlen($content)>100000||trim($source)===''||strlen($source)>1000)
            throw new RuntimeException('knowledge_invalid_input');
        $existing=$this->findSource($actor,$type,$scope,$domain,$source);
        if($existing!==null)return $existing;
        $id=substr(hash('sha256',json_encode(['office-fixed-reference-v1',$type,$scope,$domain,$source],JSON_THROW_ON_ERROR)),0,32);
        try{
            $q=$this->db->prepare('INSERT INTO office_ai_knowledge_revisions
                (knowledge_id,revision,scope_type,scope_id,domain_code,title,content,source_reference,content_sha256,authored_by)
                VALUES (?,1,?,?,?,?,?,?,?,?)');
            $q->execute([$id,$type,$scope,$domain,$title,$content,$source,hash('sha256',$content),$actor]);
        }catch(\PDOException $e){
            // Only reuse an actual matching reference, never suppress an unrelated storage error.
            if($this->findSource($actor,$type,$scope,$domain,$source)!==$id)throw $e;
        }
        return $id;
    }

    public function catalogue(string $actor, string $type, string $scope, string $domain,
        int $offset = 0): array
    {
        return $this->cataloguePage($actor,$type,$scope,$domain,$offset)['rows'];
    }

    /** Preserve raw-page navigation without exposing filtered source rows or content. */
    public function cataloguePage(string $actor,string $type,string $scope,string $domain,int $offset=0):array
    {
        $this->access($actor, $type, $scope, 'read');
        if (!preg_match('/^[a-z0-9_-]{1,64}$/D', $domain) || $offset < 0 || $offset > 100000) {
            throw new RuntimeException('knowledge_invalid_input');
        }
        $q = $this->db->prepare("SELECT k.knowledge_id,k.revision,k.domain_code,k.title,k.content,k.content_sha256,
            k.status,k.source_reference,k.authored_by,k.authored_at,k.approved_by,k.approved_at
            FROM office_ai_knowledge_revisions k
            WHERE k.scope_type=? AND k.scope_id=? AND k.domain_code=?
            AND NOT EXISTS (SELECT 1 FROM office_ai_knowledge_revisions n
                WHERE n.knowledge_id=k.knowledge_id AND n.revision>k.revision)
            ORDER BY k.knowledge_id LIMIT 101 OFFSET ".$offset);
        $q->execute([$type,$scope,$domain]);$raw=$q->fetchAll(PDO::FETCH_ASSOC);$rows=[];
        $hasMore=count($raw)>100&&$offset<=99900;
        foreach(array_slice($raw,0,100) as $row){
            if(!$this->sourceReadable($actor,$type,$scope,$row))continue;
            unset($row['content'],$row['content_sha256']);$rows[]=$row;
        }
        return ['rows'=>$rows,'has_more'=>$hasMore];
    }

    public function history(string $actor, string $type, string $scope, string $id): array
    {
        $this->access($actor, $type, $scope, 'read');
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
            throw new RuntimeException('knowledge_invalid_input');
        }
        $q = $this->db->prepare('SELECT k.*,w.withdrawn_by,w.withdrawn_at,w.reason AS withdrawal_reason
            FROM office_ai_knowledge_revisions k
            LEFT JOIN office_ai_knowledge_withdrawals w
                ON w.knowledge_id=k.knowledge_id AND w.revision=k.revision
            WHERE k.knowledge_id=? AND k.scope_type=? AND k.scope_id=?
            ORDER BY k.revision DESC LIMIT 100');
        $q->execute([$id,$type,$scope]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as $row)if(!$this->sourceReadable($actor,$type,$scope,$row))return [];
        return $rows;
    }


    /**
     * Resolve precisely the explicitly requested approved sources.
     * Never paginate the AI input set: an approved item beyond the catalogue's
     * first 100 rows must not silently disappear from the proposal context.
     */
    public function approvedSelected(string $actor, string $type, string $scope, string $domain, array $ids, bool $lockCurrent = false): array
    {
        $this->access($actor, $type, $scope, 'read');
        if (!preg_match('/^[a-z0-9_-]{1,64}$/D', $domain) || count($ids) > 20) {
            throw new RuntimeException('knowledge_invalid_input');
        }
        foreach ($ids as $id) {
            if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
                throw new RuntimeException('knowledge_invalid_input');
            }
        }
        if (count(array_unique($ids)) !== count($ids)) {
            throw new RuntimeException('knowledge_invalid_input');
        }
        if ($ids === []) {
            return [];
        }
        $selected=[];
        if ($lockCurrent) {
            if (!$this->db->inTransaction()) throw new RuntimeException('knowledge_transaction_required');
            $ordered=$ids;sort($ordered,SORT_STRING);
            foreach ($ordered as $id) {
                // Use the returned locking read itself. A subsequent plain SELECT
                // could still see an older REPEATABLE READ transaction snapshot.
                $q=$this->db->prepare('SELECT k.* FROM office_ai_knowledge_revisions k
                    WHERE k.knowledge_id=? AND k.scope_type=? AND k.scope_id=? ORDER BY k.revision DESC LIMIT 1'.
                    ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
                try { $q->execute([$id,$type,$scope]);$row=$q->fetch(PDO::FETCH_ASSOC); }
                catch (\PDOException $error) {
                    // MariaDB may abort the locking read after an intervening
                    // revision instead of returning the changed row. Never fall
                    // back to the old consistent-read snapshot in that case.
                    if (in_array((int)($error->errorInfo[1]??0),[1020,1213],true)) throw new RuntimeException('knowledge_revision_conflict',0,$error);
                    throw $error;
                }
                if ($row && $row['domain_code']===$domain && $row['status']==='approved') $selected[]=$row;
            }
        } else {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $q = $this->db->prepare("SELECT k.* FROM office_ai_knowledge_revisions k
                WHERE k.scope_type=? AND k.scope_id=? AND k.domain_code=? AND k.status='approved'
                AND k.knowledge_id IN (".$placeholders.")
                AND NOT EXISTS (SELECT 1 FROM office_ai_knowledge_revisions n
                    WHERE n.knowledge_id=k.knowledge_id AND n.revision>k.revision)");
            $q->execute(array_merge([$type, $scope, $domain], $ids));$selected=$q->fetchAll(PDO::FETCH_ASSOC);
        }
        $rows = array_values(array_filter($selected,
            static fn(array $r): bool => !empty($r['approved_by']) && !empty($r['approved_at'])
                && (($r['approved_by'] === $r['authored_by']) === ((int)($r['self_approved'] ?? 0) === 1))
                && hash_equals($r['content_sha256'], hash('sha256', $r['content']))));
        $rows=array_values(array_filter($rows,fn(array $row):bool=>$this->sourceReadable($actor,$type,$scope,$row)));
        if (count($rows) !== count($ids)) {
            throw new RuntimeException('knowledge_selection_unavailable');
        }
        $byId = [];
        foreach ($rows as $row) {
            $byId[$row['knowledge_id']] = $row;
        }
        return array_map(static fn(string $id): array => $byId[$id], $ids);
    }

    public function approved(string $actor, string $type, string $scope, string $domain): array
    {
        $this->access($actor, $type, $scope, 'read');
        $q = $this->db->prepare("SELECT k.* FROM office_ai_knowledge_revisions k
            WHERE k.scope_type=? AND k.scope_id=? AND k.domain_code=? AND k.status='approved'
            AND NOT EXISTS (SELECT 1 FROM office_ai_knowledge_revisions n
                WHERE n.knowledge_id=k.knowledge_id AND n.revision>k.revision)
            ORDER BY k.knowledge_id LIMIT 100");
        $q->execute([$type,$scope,$domain]);
        $rows=array_values(array_filter($q->fetchAll(PDO::FETCH_ASSOC),
            static fn(array $r): bool => !empty($r['approved_by']) && !empty($r['approved_at'])
                && (($r['approved_by'] === $r['authored_by']) === ((int)($r['self_approved'] ?? 0) === 1))
                && hash_equals($r['content_sha256'],hash('sha256',$r['content']))));
        return array_values(array_filter($rows,fn(array $row):bool=>$this->sourceReadable($actor,$type,$scope,$row)));
    }
}
