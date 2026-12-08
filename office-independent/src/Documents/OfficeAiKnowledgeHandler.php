<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeAiKnowledgeHandler
{
    public function __construct(private readonly OfficeAiKnowledgeStore $store) {}

    public function handle(string $actor, string $project, array $post, string $csrf): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $csrf)
            || !is_string($post['csrf'] ?? null)
            || !hash_equals($csrf, $post['csrf'])) {
            return [403, ['error'=>'knowledge_csrf_denied']];
        }
        foreach ($post as $value) {
            if (!is_string($value)) return [400, ['error'=>'knowledge_invalid_input']];
        }
        $action = $post['action'] ?? '';
        $id = $post['knowledge_id'] ?? '';
        $revision = filter_var($post['revision'] ?? '', FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1,'max_range'=>4294967295]]);
        if (!in_array($action,['create','revise','approve','withdraw'],true)
            || ($action !== 'create' && (!preg_match('/^[a-f0-9]{32}$/D',$id) || $revision === false))) {
            return [400,['error'=>'knowledge_invalid_input']];
        }
        try {
            switch ($action) {
                case 'create':
                    $domain = $post['domain'] ?? '';
                    if (!isset(OfficeAiKnowledgeView::DOMAINS[$domain])) {
                        return [400,['error'=>'knowledge_invalid_domain']];
                    }
                    $id = $this->store->create($actor,'project',$project,$domain,
                        $post['title'] ?? '',$post['content'] ?? '',$post['source'] ?? '');
                    $revision = 1;
                    break;
                case 'revise':
                    $revision = $this->store->revise($actor,'project',$project,$id,$revision,
                        $post['title'] ?? '',$post['content'] ?? '',$post['source'] ?? '');
                    break;
                case 'approve':
                    $this->store->approve($actor,'project',$project,$id,$revision);
                    break;
                case 'withdraw':
                    $this->store->withdraw($actor,'project',$project,$id,$revision,$post['reason'] ?? '');
                    break;
            }
            return [200,['knowledge_id'=>$id,'revision'=>$revision]];
        } catch (\RuntimeException $e) {
            $code = $e->getMessage();
            $status = match ($code) {
                'knowledge_access_denied','knowledge_approval_denied'=>403,
                'knowledge_invalid_input','knowledge_withdrawal_reason_required'=>400,
                'knowledge_revision_conflict','knowledge_approval_conflict','knowledge_withdrawal_conflict'=>409,
                default=>503
            };
            return [$status,['error'=>$status===503?'knowledge_unavailable':$code]];
        }
    }
}
