<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

use PDO;
use DomainException;
require_once __DIR__.'/OfficeDealCustomerQuestionPolicy.php';

/** Office-owned invitation and customer proposal lifecycle.
 * Operator methods require an authorized Office controller;
 * external methods are called only by the authenticated, replay-protected gateway.
 * Submitted answers are never written to the canonical Deal intake automatically.
 */
final class OfficeDealCustomerIntake
{
    private const TABLE='office_crm_deal_customer_intake';
    private const TTL=7*86400;
    public function __construct(private readonly PDO $db) {}

    /** Return a one-time invitation secret for explicit operator delivery. Store hashes only. */
    public function issue(int $dealId,int $contactId,int $actor,int $now): array
    {
        if (min($dealId,$contactId,$actor,$now)<1) throw new DomainException('invalid_invitation');
        return $this->transaction(function() use ($dealId,$contactId,$actor,$now):array {
            $deal=$this->lockDeal($dealId);
            $this->assertOperator($actor);
            $email=$this->contactEmail((int)$deal['relation_id'],$contactId);
            $current=$this->lockScope($dealId);
            $snapshot=OfficeDealCustomerQuestionPolicy::snapshot($current['categories'],$current['data']);
            if ($snapshot['base']===[]) throw new DomainException('no_customer_questions');
            // Preserve submitted proposals. Reissuing only replaces unsubmitted invitations.
            $q=$this->db->prepare('UPDATE '.self::TABLE.' SET revoked_at=?,revoked_by=? WHERE opportunity_id=? AND revoked_at IS NULL AND submitted_at IS NULL');
            $q->execute([$now,$actor,$dealId]);
            $token=bin2hex(random_bytes(32));
            $q=$this->db->prepare('INSERT INTO '.self::TABLE.' (opportunity_id,relation_id,contact_id,email_hash,invitation_hash,scope_revision,deal_revision,categories_json,questions_json,draft_json,draft_revision,issued_by,issued_at,expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,0,?,?,?)');
            $q->execute([$dealId,(int)$deal['relation_id'],$contactId,self::emailHash($email),self::hashToken($token),$current['revision'],(int)$deal['revision'],self::json($current['categories']),self::json($snapshot),'{}',$actor,$now,$now+self::TTL]);
            return ['invitation_id'=>(int)$this->db->lastInsertId(),'recipient'=>$email,'token'=>$token,'expires_at'=>$now+self::TTL];
        });
    }

    /** Preflight before sending a mailbox verification code. No secret is consumed or returned. */
    public function checkRecipient(string $token,string $email,int $now): array
    {
        $emailHash=self::emailHash($email);
        return $this->withToken('invitation_hash',$token,$now,static function(array $row) use ($emailHash):array {
            if ($row['token_used_at']!==null||!hash_equals($row['email_hash'],$emailHash)) throw self::unavailable();
            return ['eligible'=>true];
        });
    }

    /** Caller MUST be the signed Platform gateway after actual recipient verification. */
    public function exchangeVerifiedRecipient(string $token,string $verifiedEmail,int $now): array
    {
        $emailHash=self::emailHash($verifiedEmail);
        return $this->withToken('invitation_hash',$token,$now,function(array $row) use ($emailHash,$now):array {
            if ($row['token_used_at']!==null||!hash_equals($row['email_hash'],$emailHash)) throw self::unavailable();
            $session=bin2hex(random_bytes(32));
            $q=$this->db->prepare('UPDATE '.self::TABLE.' SET token_used_at=?,session_hash=? WHERE id=? AND token_used_at IS NULL');
            $q->execute([$now,self::hashToken($session),(int)$row['id']]);
            if ($q->rowCount()!==1) throw self::unavailable();
            return ['session'=>$session,'intake'=>$this->projection($row)];
        });
    }

    public function view(string $session,int $now): array
    {
        return $this->withToken('session_hash',$session,$now,fn(array $row):array=>$this->projection($row));
    }

    public function saveDraft(string $session,int $expectedRevision,array $changes,int $now): array
    {
        return $this->withToken('session_hash',$session,$now,function(array $row) use ($expectedRevision,$changes):array {
            if ($row['submitted_at']!==null||$expectedRevision!==(int)$row['draft_revision']) throw new DomainException('customer_draft_conflict');
            $answers=OfficeDealCustomerQuestionPolicy::patch(self::decode($row['questions_json']),self::decode($row['draft_json']),$changes);
            $encoded=self::json((object)$answers);
            if (strlen($encoded)>65536) throw new DomainException('invalid_customer_answers');
            $q=$this->db->prepare('UPDATE '.self::TABLE.' SET draft_json=?,draft_revision=draft_revision+1 WHERE id=? AND draft_revision=?');
            $q->execute([$encoded,(int)$row['id'],$expectedRevision]);
            if ($q->rowCount()!==1) throw new DomainException('customer_draft_conflict');
            $row['draft_json']=$encoded;$row['draft_revision']=$expectedRevision+1;
            return $this->projection($row);
        });
    }

    /** Same submitted revision is idempotent. Submission remains a pending proposal. */
    public function submit(string $session,int $expectedRevision,int $now): array
    {
        return $this->withToken('session_hash',$session,$now,function(array $row) use ($expectedRevision,$now):array {
            if ($expectedRevision!==(int)$row['draft_revision']) throw new DomainException('customer_draft_conflict');
            if ($row['submitted_at']===null) {
                if (self::decode($row['draft_json'])===[]) throw new DomainException('customer_draft_empty');
                $q=$this->db->prepare('UPDATE '.self::TABLE.' SET submitted_at=? WHERE id=? AND submitted_at IS NULL');
                $q->execute([$now,(int)$row['id']]);
                if ($q->rowCount()!==1) throw new DomainException('customer_draft_conflict');
                $row['submitted_at']=$now;
            }
            return $this->projection($row);
        });
    }

    public function revoke(int $dealId,int $invitationId,int $actor,int $now): void
    {
        if (min($dealId,$invitationId,$actor,$now)<1) throw new DomainException('invalid_invitation');
        $this->transaction(function() use ($dealId,$invitationId,$actor,$now):void {
            // Permit revocation even after the Deal closes.
            $this->lockDeal($dealId,false);
            $this->assertOperator($actor);
            $q=$this->db->prepare('UPDATE '.self::TABLE.' SET revoked_at=?,revoked_by=? WHERE id=? AND opportunity_id=? AND revoked_at IS NULL');
            $q->execute([$now,$actor,$invitationId,$dealId]);
        });
    }

    /** Operator-only proposal list. Do not expose this through the external gateway. */
    public function proposals(int $dealId,int $actor): array
    {
        return $this->transaction(function() use ($dealId,$actor):array {
            $this->lockDeal($dealId,false);
            $this->assertOperator($actor);
            $q=$this->db->prepare('SELECT id,contact_id,scope_revision,deal_revision,categories_json,questions_json,draft_json,draft_revision,issued_at,submitted_at,revoked_at,reviewed_at,reviewed_by,review_decision,review_reason,accepted_keys_json,accepted_intake_revision FROM '.self::TABLE.' WHERE opportunity_id=? AND submitted_at IS NOT NULL ORDER BY submitted_at DESC,id DESC LIMIT 100');
            $q->execute([$dealId]);
            return $q->fetchAll(PDO::FETCH_ASSOC);
        });
    }

    /** Operator preview/list: never return secret hashes or customer session identifiers. */
    public function invitations(int $dealId,int $actor): array
    {
        return $this->transaction(function() use ($dealId,$actor):array {
            $this->lockDeal($dealId,false);$this->assertOperator($actor);
            $q=$this->db->prepare('SELECT id,contact_id,issued_at,expires_at,token_used_at,submitted_at,revoked_at,review_decision FROM '.self::TABLE.' WHERE opportunity_id=? ORDER BY id DESC LIMIT 50');
            $q->execute([$dealId]);return $q->fetchAll(PDO::FETCH_ASSOC);
        });
    }

    /** Recheck a preview against its original Deal, issuer and current revisions before dispatch. */
    public function invitationForDispatch(int $dealId,string $token,int $actor,int $now): array
    {
        return $this->withToken('invitation_hash',$token,$now,function(array $row) use ($dealId,$actor,$token):array {
            $this->assertOperator($actor);
            if ((int)$row['opportunity_id']!==$dealId||(int)$row['issued_by']!==$actor||$row['token_used_at']!==null) throw self::unavailable();
            return ['invitation_id'=>(int)$row['id'],'recipient'=>$this->contactEmail((int)$row['relation_id'],(int)$row['contact_id']),'token'=>$token,'expires_at'=>(int)$row['expires_at']];
        });
    }

    /** Explicit human review; accepted fields and original proposal remain auditable.
     * An outdated proposal may be rejected but never silently overwrite newer Deal facts.
     */
    public function review(int $dealId,int $proposalId,int $actor,int $now,string $decision,array $selected,string $reason): array
    {
        $reason=trim($reason);
        if (min($dealId,$proposalId,$actor,$now)<1||!in_array($decision,['accepted','rejected'],true)
            ||$reason===''||mb_strlen($reason)>400||count($selected)>64) throw new DomainException('invalid_customer_review');
        foreach ($selected as $key) if (!is_string($key)) throw new DomainException('invalid_customer_review');
        $selected=array_values(array_unique($selected));
        if (($decision==='accepted'&&$selected===[])||($decision==='rejected'&&$selected!==[])) throw new DomainException('invalid_customer_review');
        return $this->transaction(function() use ($dealId,$proposalId,$actor,$now,$decision,$selected,$reason):array {
            $deal=$this->lockDeal($dealId,$decision==='accepted');$this->assertOperator($actor);
            $q=$this->db->prepare('SELECT * FROM '.self::TABLE.' WHERE id=? AND opportunity_id=? AND submitted_at IS NOT NULL FOR UPDATE');
            $q->execute([$proposalId,$dealId]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if (!$row||$row['reviewed_at']!==null) throw new DomainException('customer_review_conflict');
            $revision=null;
            if ($decision==='accepted') {
                $current=$this->lockScope($dealId);
                if ((int)$deal['revision']!==(int)$row['deal_revision']||$current['revision']!==(int)$row['scope_revision']
                    ||$current['categories']!==self::decode($row['categories_json'])
                    ||(int)$deal['relation_id']!==(int)$row['relation_id']) throw new DomainException('customer_review_stale');
                $email=$this->contactEmail((int)$row['relation_id'],(int)$row['contact_id']);
                if (!hash_equals($row['email_hash'],self::emailHash($email))) throw new DomainException('customer_review_stale');
                $answers=self::decode($row['draft_json']);
                $visible=OfficeDealCustomerQuestionPolicy::visible(self::decode($row['questions_json']),$answers);
                $changes=[];
                foreach ($selected as $key) {
                    if (!isset($visible[$key])||!is_string($answers[$key]??null)||trim($answers[$key])===''||$answers[$key]==='unknown') throw new DomainException('invalid_customer_review');
                    $changes[$key]=$answers[$key];
                }
                // Validate again against current scope and existing canonical questionnaire.
                require_once __DIR__.'/OfficeCrmDealIntake.php';
                $revision=(new OfficeCrmDealIntake($this->db))->save($dealId,$actor,$current['revision'],$changes,'Klantvoorstel #'.$proposalId.': '.$reason);
            }
            $q=$this->db->prepare('UPDATE '.self::TABLE.' SET reviewed_at=?,reviewed_by=?,review_decision=?,review_reason=?,accepted_keys_json=?,accepted_intake_revision=? WHERE id=? AND opportunity_id=? AND reviewed_at IS NULL');
            $q->execute([$now,$actor,$decision,$reason,self::json($selected),$revision,$proposalId,$dealId]);
            if ($q->rowCount()!==1) throw new DomainException('customer_review_conflict');
            return ['decision'=>$decision,'accepted_intake_revision'=>$revision];
        });
    }

    private function withToken(string $column,string $token,int $now,callable $action): array
    {
        if (!in_array($column,['invitation_hash','session_hash'],true)||$now<1) throw self::unavailable();
        $hash=self::hashToken($token);
        // Resolve identity before locking; recheck every binding under the Deal lock.
        $q=$this->db->prepare('SELECT id,opportunity_id FROM '.self::TABLE.' WHERE '.$column.'=?');
        $q->execute([$hash]);$found=$q->fetch(PDO::FETCH_ASSOC);
        if (!$found) throw self::unavailable();
        return $this->transaction(function() use ($column,$hash,$found,$now,$action):array {
            $deal=$this->lockDeal((int)$found['opportunity_id']);
            $q=$this->db->prepare('SELECT * FROM '.self::TABLE.' WHERE id=? AND opportunity_id=? FOR UPDATE');
            $q->execute([(int)$found['id'],(int)$deal['id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if (!$row||!is_string($row[$column])||!hash_equals($row[$column],$hash)
                ||$row['revoked_at']!==null||(int)$row['expires_at']<=$now
                ||(int)$row['relation_id']!==(int)$deal['relation_id']
                ||($column==='session_hash'&&$row['token_used_at']===null)) throw self::unavailable();
            $email=$this->contactEmail((int)$row['relation_id'],(int)$row['contact_id']);
            if (!hash_equals($row['email_hash'],self::emailHash($email))) throw self::unavailable();
            $current=$this->lockScope((int)$deal['id']);
            if ((int)$deal['revision']!==(int)$row['deal_revision']||$current['revision']!==(int)$row['scope_revision']
                ||$current['categories']!==self::decode($row['categories_json'])) throw self::unavailable();
            return $action($row);
        });
    }

    private function lockDeal(int $id,bool $open=true): array
    {
        $q=$this->db->prepare('SELECT id,relation_id,status,stage,revision FROM office_crm_opportunities WHERE id=? FOR UPDATE');
        $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row||($open&&($row['status']!=='open'||in_array($row['stage'],['won','lost'],true)))) throw self::unavailable();
        return $row;
    }

    private function assertOperator(int $actor): void
    {
        if ($actor<1) throw new DomainException('crm_permission_required');
        $q=$this->db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1 FOR UPDATE');
        $q->execute([$actor]);
        if (!$q->fetchColumn()) throw new DomainException('crm_permission_required');
    }

    private function contactEmail(int $relationId,int $contactId): string
    {
        $q=$this->db->prepare("SELECT c.email FROM office_crm_relation_contacts rc JOIN office_crm_contact_people c ON c.id=rc.contact_id JOIN office_crm_relations r ON r.id=rc.relation_id WHERE rc.relation_id=? AND rc.contact_id=? AND c.status='active' AND r.status='active' FOR UPDATE");
        $q->execute([$relationId,$contactId]);$email=$q->fetchColumn();
        if (!is_string($email)||filter_var($email,FILTER_VALIDATE_EMAIL)===false||strlen($email)>254) throw self::unavailable();
        return $email;
    }

    private function lockScope(int $dealId): array
    {
        $q=$this->db->prepare('SELECT revision,data_json FROM office_crm_deal_intake WHERE opportunity_id=? FOR UPDATE');
        $q->execute([$dealId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        $q=$this->db->prepare('SELECT category_code FROM office_crm_deal_categories WHERE opportunity_id=? ORDER BY category_code FOR UPDATE');
        $q->execute([$dealId]);$categories=$q->fetchAll(PDO::FETCH_COLUMN);
        return ['revision'=>$row?(int)$row['revision']:0,'data'=>$row?self::decode($row['data_json']):[],'categories'=>$categories];
    }

    private function projection(array $row): array
    {
        return OfficeDealCustomerQuestionPolicy::projection(
            self::decode($row['questions_json']),self::decode($row['draft_json']),(int)$row['draft_revision'],
            $row['submitted_at']===null?null:(int)$row['submitted_at'],(int)$row['expires_at']
        );
    }

    private function transaction(callable $fn): mixed
    {
        if ($this->db->inTransaction()) throw new DomainException('customer_intake_transaction_required');
        $this->db->beginTransaction();
        try { $result=$fn();$this->db->commit();return $result; }
        catch (\Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack();throw $e; }
    }

    private static function hashToken(string $token): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D',$token)) throw self::unavailable();
        return hash('sha256',$token);
    }

    private static function emailHash(string $email): string
    {
        if (strlen($email)>254||filter_var($email,FILTER_VALIDATE_EMAIL)===false) throw self::unavailable();
        return hash('sha256',strtolower($email));
    }

    private static function unavailable(): DomainException
    {
        return new DomainException('customer_intake_not_available');
    }
    private static function json(mixed $value): string {return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
    private static function decode(string $value): array
    {
        $decoded=json_decode($value,true,64,JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) throw new DomainException('customer_intake_invalid_storage');
        return $decoded;
    }
}
