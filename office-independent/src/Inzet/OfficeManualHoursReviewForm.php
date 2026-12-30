<?php
declare(strict_types=1);
namespace Brebo\Office\Inzet;

final class OfficeManualHoursReviewForm
{
    public static function render(int $id,int $revision,string $week,string $csrf,bool $approvalEnabled): string
    {
        if ($id<1 || $revision<1 || !preg_match('/^\d{4}-W(?:0[1-9]|[1-4]\d|5[0-3])$/D',$week)
            || !preg_match('/^[a-f0-9]{64}$/D',$csrf)) throw new \InvalidArgumentException('Ongeldige beoordelingscontext');
        $e=static fn(string $v): string=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        return '<details><summary>Beoordelen</summary>'
            .'<form method="post" action="/office-test/inzet/uren/beoordelen">'
            .'<input type="hidden" name="csrf_token" value="'.$e($csrf).'">'
            .'<input type="hidden" name="registration_id" value="'.$id.'">'
            .'<input type="hidden" name="revision" value="'.$revision.'">'
            .'<input type="hidden" name="week" value="'.$e($week).'">'
            .'<label for="manual-review-'.$id.'">Motivatie</label>'
            .'<textarea id="manual-review-'.$id.'" name="reason" maxlength="1000" required></textarea>'
            .($approvalEnabled?'<button type="submit" name="decision" value="approve">Goedkeuren en kosten boeken</button>':'<p>Financiële goedkeuring nog niet vrijgegeven.</p>')
            .'<button type="submit" name="decision" value="reject">Afkeuren</button></form></details>';
    }
}
