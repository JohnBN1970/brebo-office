<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

require_once __DIR__.'/OfficeAiKnowledgeView.php';
require_once __DIR__.'/OfficeAiKnowledgeStore.php';

/** Bind a human approval to the displayed project, domain, revision and content. */
final class OfficeAiKnowledgeReview
{
    public function __construct(private readonly OfficeAiKnowledgeStore $store) {}

    public static function token(string $session,string $secret,string $project,string $domain,string $id,string $revision,string $hash): string
    {
        if (strlen($secret)<32 || !preg_match('/^[a-f0-9]{64}$/D',$session)
            || !preg_match('/^[1-9][0-9]{0,18}$/D',$project) || (string)(int)$project!==$project
            || !isset(OfficeAiKnowledgeView::DOMAINS[$domain])
            || !preg_match('/^[a-f0-9]{32}$/D',$id)
            || !preg_match('/^[1-9][0-9]{0,9}$/D',$revision) || (int)$revision>4294967295
            || !preg_match('/^[a-f0-9]{64}$/D',$hash)) {
            throw new \InvalidArgumentException('knowledge_invalid_review_context');
        }
        return hash_hmac('sha256',implode(':',['office-knowledge-review-v1',$session,$project,$domain,$id,$revision,$hash]),$secret);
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

    public function approve(string $actor,string $session,string $secret,string $project,string $domain,string $id,array $post): void
    {
        if (($post['action']??null)!=='approve' || ($post['form_complete']??null)!=='1'
            || !is_string($post['knowledge_id']??null) || $post['knowledge_id']!==$id
            || !is_string($post['revision']??null) || !is_string($post['content_hash']??null)
            || !is_string($post['csrf']??null)) {
            throw new \InvalidArgumentException('knowledge_invalid_input');
        }
        $revision=$post['revision'];$hash=$post['content_hash'];
        if (!hash_equals(self::token($session,$secret,$project,$domain,$id,$revision,$hash),$post['csrf'])) {
            throw new \RuntimeException('knowledge_csrf_denied');
        }
        $this->store->approve($actor,'project',$project,$id,(int)$revision,$hash,$domain);
    }
}
