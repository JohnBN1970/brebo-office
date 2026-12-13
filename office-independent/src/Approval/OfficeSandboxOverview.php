<?php
declare(strict_types=1);

namespace Brebo\Office\Approval;

/** Read projection of the existing acceptance ledger, never a deployment authority. */
final class OfficeSandboxOverview
{
    public const LIVE_URL='https://office.brebobv.nl/';

    public static function release(string $root): ?string
    {
        clearstatcache(true);
        $resolved=realpath($root);
        if ($resolved===false||realpath('/srv/brebo/office-test/current')!==$resolved) return null;
        if ($resolved===false||!preg_match('~\A/srv/brebo/office-test/releases/([a-f0-9]{40})\z~D',$resolved,$m)) return null;
        $marker=$resolved.'/.office-source-sha';
        if (!is_file($marker)||is_link($marker)) return null;
        $raw=file_get_contents($marker,false,null,0,81);
        clearstatcache(true);
        return is_string($raw)&&trim($raw)===$m[1]&&realpath('/srv/brebo/office-test/current')===$resolved?$m[1]:null;
    }

    /** The caller supplies authorized, release-bound acceptance reads. Missing evidence is pending. */
    public static function summarize(array $catalog, callable $latest): array
    {
        $modules=[];
        $totals=['passed'=>0,'pending'=>0,'failed'=>0,'retest'=>0];
        foreach ($catalog as $module=>$tests) {
            $counts=array_fill_keys(array_keys($totals),0);
            foreach ($tests as $test=>$label) {
                $row=$latest($module,$test);
                $state=$row['status']??'pending';
                if (!is_string($state)||!array_key_exists($state,$counts)) throw new \RuntimeException('Acceptance status invalid');
                $counts[$state]++;$totals[$state]++;
            }
            $total=array_sum($counts);
            $status=$counts['failed']>0?'Aandacht vereist':($counts['retest']>0?'Opnieuw beoordelen':
                ($total>0&&$counts['passed']===$total?'Functioneel beoordeeld':($counts['passed']>0?'Beoordeling gestart':'Nog te beoordelen')));
            $modules[$module]=['counts'=>$counts,'total'=>$total,'status'=>$status];
        }
        return ['modules'=>$modules,'totals'=>$totals,'total'=>array_sum($totals)];
    }
}
