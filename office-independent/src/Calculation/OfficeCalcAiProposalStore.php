<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use Closure;
use DomainException;
use PDO;

/** Existing AI-proposal boundary: immutable review evidence, never financial line storage. */
final class OfficeCalcAiProposalStore
{
    public function __construct(private readonly PDO $db, private readonly Closure $authorize) {}

    private function access(int $actor,int $draft): void
    {
        if (($this->authorize)($actor,$draft)!==true) throw new DomainException('Geen toegang tot deze AI-voorstellen.');
    }

    public static function json(array $value): string
    {
        $json=json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if (strlen($json)>250000) throw new DomainException('Selecteer een kleiner deel van de calculatie.');
        return $json;
    }

    public function create(int $actor,int $draft,string $batch,array $context,array $proposal,string $text): string
    {
        $this->access($actor,$draft);
        if (!$this->db->inTransaction()) throw new DomainException('Voorstelopslag vereist de calculatietransactie.');
        $id=bin2hex(random_bytes(16));$payload=self::json($proposal);$source=self::json($context);
        $q=$this->db->prepare('INSERT INTO office_calc_ai_proposals(id,batch_id,draft_id,revision_token,proposal_kind,payload_json,payload_sha256,context_json,context_sha256,advice_text,requested_by,created_at,status) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $q->execute([$id,$batch,$draft,$context['revision_token'],$proposal['kind'],$payload,hash('sha256',$payload),$source,hash('sha256',$source),$text,$actor,gmdate('Y-m-d H:i:s'),'pending']);
        $this->event($id,'created',$actor,['context_sha256'=>hash('sha256',$source),'payload_sha256'=>hash('sha256',$payload)]);
        return $id;
    }

    public function list(int $actor,int $draft): array
    {
        $this->access($actor,$draft);
        $q=$this->db->prepare('SELECT * FROM office_calc_ai_proposals WHERE draft_id=? ORDER BY created_at DESC,id DESC LIMIT 100');$q->execute([$draft]);
        return array_map(self::decode(...),$q->fetchAll(PDO::FETCH_ASSOC));
    }

    public function read(int $actor,int $draft,string $id,bool $lock=false): array
    {
        $this->access($actor,$draft);
        if (!preg_match('/^[a-f0-9]{32}$/D',$id) || ($lock&&!$this->db->inTransaction())) throw new DomainException('Ongeldig voorstel.');
        $q=$this->db->prepare('SELECT * FROM office_calc_ai_proposals WHERE draft_id=? AND id=?'.($lock&&$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
        $q->execute([$draft,$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new DomainException('Dit voorstel is niet beschikbaar binnen deze calculatie.');
        return self::decode($row);
    }

    private static function decode(array $row): array
    {
        foreach (['payload','context'] as $field) {
            $json=(string)$row[$field.'_json'];
            if (strlen($json)>250000 || !hash_equals((string)$row[$field.'_sha256'],hash('sha256',$json))) throw new DomainException('De AI-momentopname kan niet worden gecontroleerd.');
            try { $value=json_decode($json,true,64,JSON_THROW_ON_ERROR); } catch (\JsonException) { throw new DomainException('De AI-momentopname is onleesbaar.'); }
            if (!is_array($value)) throw new DomainException('Ongeldige AI-momentopname.');
            $row[$field]=$value;unset($row[$field.'_json']);
        }
        return $row;
    }

    /** Called under the same draft lock/transaction as canonical save and audit. */
    public function finish(int $actor,int $draft,string $id,string $status,array $review,?string $appliedRevision): void
    {
        $row=$this->read($actor,$draft,$id,true);
        if ($row['status']!=='pending' || !in_array($status,['applied','rejected'],true)) throw new DomainException('Dit voorstel is al beoordeeld.');
        $now=gmdate('Y-m-d H:i:s');
        $q=$this->db->prepare("UPDATE office_calc_ai_proposals SET status=?,reviewed_json=?,reviewed_by=?,reviewed_at=?,review_reason=?,applied_at=?,applied_revision=? WHERE id=? AND draft_id=? AND status='pending'");
        $q->execute([$status,self::json($review),$actor,$now,$review['reason'],$status==='applied'?$now:null,$appliedRevision,$id,$draft]);
        if ($q->rowCount()!==1) throw new DomainException('Het voorstel is ondertussen beoordeeld.');
        if ($status==='applied') $this->event($id,$review['decision']==='adjust'?'adjusted':'accepted',$actor,$review);
        $this->event($id,$status,$actor,['review'=>$review,'applied_revision'=>$appliedRevision]);
    }

    private function event(string $id,string $event,int $actor,array $details): void
    {
        $q=$this->db->prepare('INSERT INTO office_calc_ai_proposal_events(proposal_id,event_type,actor_id,event_at,details) VALUES(?,?,?,?,?)');
        $q->execute([$id,$event,$actor,gmdate('Y-m-d H:i:s'),self::json($details)]);
    }
}
