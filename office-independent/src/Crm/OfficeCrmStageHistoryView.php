<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;
use PDO;
final class OfficeCrmStageHistoryView {
    public static function render(PDO $db,int $id,bool $lead): string {
        $sql=$lead
            ? 'SELECT e.old_stage,e.new_stage,e.created_at,e.actor_operator_id,a.username FROM office_crm_lead_events e LEFT JOIN office_operator_accounts a ON a.id=e.actor_operator_id WHERE e.lead_id=? AND e.new_stage IS NOT NULL ORDER BY e.id DESC'
            : 'SELECT e.old_stage,e.new_stage,e.created_at,e.actor_operator_id,a.username FROM office_crm_opportunity_stage_events e LEFT JOIN office_operator_accounts a ON a.id=e.actor_operator_id WHERE e.opportunity_id=? ORDER BY e.id DESC';
        $q=$db->prepare($sql);$q->execute([$id]);
        $h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $labels=['new'=>'Nieuw','contacted'=>'In behandeling','onhold'=>'Onhold','qualified'=>'Gekwalificeerd','rejected'=>'Afgewezen','junk'=>'Junk','accepted'=>'Geaccepteerd (historisch)','converted'=>'Omgezet naar Deal'];
        $label=static fn($v)=>$v===null?'—':($lead?($labels[$v]??$v):OfficeCrmFunnel::label($v));
        $html='<details><summary>Fasehistorie</summary><table><thead><tr><th>Datum en tijd</th><th>Medewerker</th><th>Van</th><th>Naar</th></tr></thead><tbody>';
        $count=0;
        while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
            ++$count;
            $html.='<tr><td>'.$h($r['created_at']).'</td><td>'.$h($r['username']??($r['actor_operator_id']!==null?'Account #'.$r['actor_operator_id']:'Onbekend')).'</td><td>'.$h($label($r['old_stage'])).'</td><td>'.$h($label($r['new_stage'])).'</td></tr>';
        }
        return $html.($count?'':'<tr><td colspan="4">Geen geregistreerde fasehistorie.</td></tr>').'</tbody></table></details>';
    }
}
