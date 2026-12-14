<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportApprovalView
{
    public static function render(
        array $approval,
        array $permissions,
        string $url,
        string $csrf
    ):string {
        $e=static fn($value):string =>
            htmlspecialchars(
                (string)$value,
                ENT_QUOTES|ENT_SUBSTITUTE,
                'UTF-8'
            );

        $status=$approval['status']??'draft';
        $revision=(int)($approval['revision']??0);

        $label=match ($status) {
            'draft'=>'Concept',
            'submitted'=>'Ter beoordeling',
            'approved'=>'Goedgekeurd',
            'issued'=>'Uitgegeven',
            'rejected'=>'Afgekeurd',
            default=>'Onbekende status'
        };

        $html='<section class="report-approval">';
        $html.='<h2>Rapportagecontrole</h2>';
        $html.='<p>Status: <strong>'.$e($label).'</strong>';
        $html.=' | Revisie '.$revision.'</p>';

        if (!empty($approval['review_comment'])) {
            $html.='<p>'.$e($approval['review_comment']).'</p>';
        }

        if ($status==='issued') {
            $html.='<p>Rapportnummer: <strong>'
                .$e($approval['report_number']??'')
                .'</strong></p>';

            if (($permissions['download']??false)===true) {
                $html.='<a class="report-download" href="'
                    .$e($url.'&view=issued-pdf&revision='.$revision)
                    .'">Definitieve PDF downloaden</a>';
            }

            return $html.'</section>';
        }

        if ($revision<1 || $csrf==='') {
            return $html.'</section>';
        }

        $expected=$approval['expected_snapshot_hash']??null;
        $form=static function(
            string $action,
            string $label,
            bool $comment=false
        ) use ($e,$url,$csrf,$revision,$expected):string {
            $out='<form method="post" action="'.$e($url).'">';
            $out.='<input type="hidden" name="csrf" value="'.$e($csrf).'">';
            $out.='<input type="hidden" name="approval_action" value="'.$e($action).'">';
            $out.='<input type="hidden" name="revision" value="'.$revision.'">';

            if(is_string($expected)&&preg_match('/^[a-f0-9]{64}$/D',$expected))
                $out.='<input type="hidden" name="snapshot_hash" value="'.$e($expected).'">';
            if ($comment) {
                $out.='<label>Motivatie<textarea name="comment" required maxlength="4000"></textarea></label>';
            }

            return $out.'<button type="submit">'.$e($label).'</button></form>';
        };

        if ($status==='draft'
            && ($permissions['submit']??false)===true) {
            $html.=$form('submit','Indienen ter beoordeling');
        }

        if ($status==='submitted'
            && ($permissions['review']??false)===true) {
            $html.=$form('approve','Goedkeuren');
            $html.=$form('reject','Afkeuren',true);
        }

        if ($status==='approved'
            && ($permissions['issue']??false)===true
            && ($permissions['issuance_enabled']??false)===true) {
            $html.=$form('issue','Definitief uitgeven');
        }

        return $html.'</section>';
    }
}
