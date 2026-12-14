<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

final class OfficeAiKnowledgeContext
{
    public function __construct(private readonly OfficeAiKnowledgeStore $store) {}

    /** Actor and project must come from the authenticated Office context. */
    public function select(string $actor,string $project,string $domain,array $ids,bool $lockCurrent=false): array
    {
        if (!isset(OfficeAiKnowledgeView::DOMAINS[$domain]) || count($ids)>20) {
            throw new \RuntimeException('knowledge_invalid_input');
        }
        foreach ($ids as $id) {
            if (!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)) {
                throw new \RuntimeException('knowledge_invalid_input');
            }
        }
        $result=[];
        $bytes=0;
        foreach ($this->store->approvedSelected($actor,'project',$project,$domain,$ids,$lockCurrent) as $row) {
            if (!in_array($row['knowledge_id'],$ids,true)) continue;
            $bytes+=strlen($row['content'])+strlen($row['title'])+strlen($row['source_reference']);
            if ($bytes>40000) throw new \RuntimeException('knowledge_context_too_large');
            $result[]=[
                'id'=>$row['knowledge_id'],
                'revision'=>(int)$row['revision'],
                'title'=>$row['title'],
                'content'=>$row['content'],
                'source'=>$row['source_reference'],
                'status'=>'approved',
                'approvedBy'=>$row['approved_by'],
                'approvedAt'=>$row['approved_at'],
            ];
        }
        // Every selected source must still be approved within this dossier and domain.
        if (count($result) !== count($ids)) {
            throw new \RuntimeException('knowledge_selection_unavailable');
        }
        return $result;
    }
}
