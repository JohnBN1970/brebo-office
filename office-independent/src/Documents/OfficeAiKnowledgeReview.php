<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

require_once __DIR__.'/OfficeAiKnowledgeView.php';
require_once __DIR__.'/OfficeAiKnowledgeStore.php';

/** Bind a human approval to the displayed project, domain, revision and content. */
final class OfficeAiKnowledgeReview
{
    public function __construct(private readonly OfficeAiKnowledgeStore $store) {}

    public static function token(string $session,string $secret,string $project,string $domain,string $id,string $revision,string $hash,bool $own=false): string
    {
        if (strlen($secret)<32 || !preg_match('/^[a-f0-9]{64}$/D',$session)
            || !preg_match('/^[1-9][0-9]{0,18}$/D',$project) || (string)(int)$project!==$project
            || !isset(OfficeAiKnowledgeView::DOMAINS[$domain])
            || !preg_match('/^[a-f0-9]{32}$/D',$id)
            || !preg_match('/^[1-9][0-9]{0,9}$/D',$revision) || (int)$revision>4294967295
            || !preg_match('/^[a-f0-9]{64}$/D',$hash)) {
            throw new \InvalidArgumentException('knowledge_invalid_review_context');
        }
        return hash_hmac('sha256',implode(':',[$own?'office-knowledge-own-v1':'office-knowledge-review-v1',$session,$project,$domain,$id,$revision,$hash]),$secret);
    }

    /** Separate action and status binding prevents an approval or obsolete draft form being reused for withdrawal. */
    public static function withdrawalToken(string $session,string $secret,string $project,string $domain,string $id,string $revision,string $hash,string $status): string
    {
        if (!in_array($status,['draft','approved'],true)) throw new \InvalidArgumentException('knowledge_invalid_review_context');
        $identity=self::token($session,$secret,$project,$domain,$id,$revision,$hash);
        return hash_hmac('sha256','office-knowledge-withdraw-v1:'.$identity.':'.$status,$secret);
    }

    public function withdraw(string $actor,string $session,string $secret,string $project,string $domain,string $id,array $post): void
    {
        if (($post['action']??null)!=='withdraw' || ($post['form_complete']??null)!=='1'
            || ($post['knowledge_id']??null)!==$id
            || !is_string($post['revision']??null) || !is_string($post['content_hash']??null)
            || !is_string($post['expected_status']??null) || !is_string($post['csrf']??null)) {
            throw new \InvalidArgumentException('knowledge_invalid_input');
        }
        $revision=$post['revision'];$hash=$post['content_hash'];$status=$post['expected_status'];
        if (!hash_equals(self::withdrawalToken($session,$secret,$project,$domain,$id,$revision,$hash,$status),$post['csrf'])) {
            throw new \RuntimeException('knowledge_csrf_denied');
        }
        $reason=$post['reason']??null;
        if(!is_string($reason)||trim($reason)===''||strlen($reason)>1000||preg_match('//u',$reason)!==1
            ||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$reason))throw new \RuntimeException('knowledge_withdrawal_reason_required');
        $this->store->withdraw($actor,'project',$project,$id,(int)$revision,trim($reason),$hash,$domain,$status);
    }

    /** Separate revision action, bound to the exact current source and state. */
    public static function revisionToken(string $session,string $secret,string $project,string $domain,string $id,string $revision,string $hash,string $status):string
    {
        if(!in_array($domain,['inspection','construction'],true)||!in_array($status,['draft','approved','withdrawn'],true)||(int)$revision>=4294967295)
            throw new \InvalidArgumentException('knowledge_invalid_review_context');
        return hash_hmac('sha256','office-knowledge-revise-v1:'.self::token($session,$secret,$project,$domain,$id,$revision,$hash).':'.$status,$secret);
    }

    public static function revisionFields(array $row):?array
    {
        require_once dirname(__DIR__).'/Maintenance/OfficeMaintenanceRuleInput.php';
        return \Brebo\Office\Maintenance\OfficeMaintenanceRuleInput::fromRevision($row);
    }

    public function revise(string $actor,string $session,string $secret,string $project,string $domain,string $id,array $post):int
    {
        if(($post['action']??null)!=='revise'||($post['form_complete']??null)!=='1'||($post['knowledge_id']??null)!==$id
            ||!is_string($post['revision']??null)||!is_string($post['content_hash']??null)||!is_string($post['expected_status']??null)
            ||!is_string($post['csrf']??null)||!is_array($post['knowledge_rule']??null))throw new \InvalidArgumentException('knowledge_invalid_input');
        $revision=$post['revision'];$hash=$post['content_hash'];$status=$post['expected_status'];
        if(!hash_equals(self::revisionToken($session,$secret,$project,$domain,$id,$revision,$hash,$status),$post['csrf']))
            throw new \RuntimeException('knowledge_csrf_denied');
        $row=$this->store->history($actor,'project',$project,$id)[0]??null;
        if(!$row||(string)$row['revision']!==$revision||$row['status']!==$status||$row['domain_code']!==$domain
            ||!hash_equals($row['content_sha256'],$hash)||!hash_equals($hash,hash('sha256',$row['content']))
            ||self::revisionFields($row)===null)throw new \RuntimeException('knowledge_revision_conflict');
        try {$rule=\Brebo\Office\Maintenance\OfficeMaintenanceRuleInput::encode($post['knowledge_rule']);}
        catch(\InvalidArgumentException|\DomainException|\JsonException $e){throw new \RuntimeException('knowledge_revision_input_invalid',0,$e);}
        return $this->store->revise($actor,'project',$project,$id,(int)$revision,$rule['title'],$rule['content'],$rule['source'],$hash,$domain,$status);
    }

    public function approve(string $actor,string $session,string $secret,string $project,string $domain,string $id,array $post): void
    {
        $own=($post['action']??null)==='approve_own';
        if ((!$own && ($post['action']??null)!=='approve') || ($post['form_complete']??null)!=='1'
            || !is_string($post['knowledge_id']??null) || $post['knowledge_id']!==$id
            || !is_string($post['revision']??null) || !is_string($post['content_hash']??null)
            || !is_string($post['csrf']??null)) {
            throw new \InvalidArgumentException('knowledge_invalid_input');
        }
        $revision=$post['revision'];$hash=$post['content_hash'];
        if (!hash_equals(self::token($session,$secret,$project,$domain,$id,$revision,$hash,$own),$post['csrf'])) {
            throw new \RuntimeException('knowledge_csrf_denied');
        }
        $this->store->approve($actor,'project',$project,$id,(int)$revision,$hash,$domain,$own);
    }
}
