<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;
final class OfficeDealMutationHistory
{
    public function __construct(private \PDO $db) {}
    public static function differences(array $before, array $after): array
    {
        if (array_keys($before)!==array_keys($after)) throw new \InvalidArgumentException('Snapshot fields differ.');
        $changes=[];
        foreach ($before as $field=>$old) {
            if ($old!==$after[$field]) $changes[$field]=[$old,$after[$field]];
        }
        return $changes;
    }
    public function record(int $deal,int $actor,int $version,array $before,array $after,string $source): void
    {
        if (!$this->db->inTransaction() || $deal<1 || $actor<1 || $version<1 || !in_array($source,['manual','autosave'],true)) throw new \LogicException('Invalid mutation context.');
        $changes=self::differences($before,$after);
        if (!$changes) return;
        $q=$this->db->prepare('INSERT INTO office_crm_deal_mutation_history (opportunity_id,actor_id,data_version,field_code,old_value,new_value,source) VALUES (?,?,?,?,?,?,?)');
        foreach ($changes as $field=>[$old,$new]) {
            $q->execute([$deal,$actor,$version,$field,json_encode($old,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),json_encode($new,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$source]);
        }
    }
}
