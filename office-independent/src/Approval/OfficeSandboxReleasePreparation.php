<?php
declare(strict_types=1);

namespace Brebo\Office\Approval;

/** A read-only release evidence report, not a release manifest or deployment authority. */
final class OfficeSandboxReleasePreparation
{
    public static function report(string $release,array $catalog,array $rows): array
    {
        if (!preg_match('/\A[a-f0-9]{40}\z/D',$release)||$catalog===[]) {
            throw new \InvalidArgumentException('Release or acceptance catalog missing');
        }
        $items=[];
        foreach ($catalog as $module=>$tests) {
            if (!is_string($module)||$module===''||!is_array($tests)||$tests===[]) {
                throw new \InvalidArgumentException('Acceptance catalog incomplete');
            }
            foreach ($tests as $test=>$label) {
                if (!is_string($test)||!preg_match('/\A[a-z0-9_-]{1,100}\z/D',$test)||!is_string($label)) {
                    throw new \InvalidArgumentException('Acceptance test invalid');
                }
                $row=$rows[$module][$test]??null;
                $state='pending';$recordedRelease=null;$recordedAt=null;
                if ($row!==null) {
                    $recordedRelease=$row['release_sha']??null;
                    $state=$row['status']??null;
                    if (!is_string($recordedRelease)||!preg_match('/\A[a-f0-9]{40}\z/D',$recordedRelease)
                        ||!in_array($state,['pending','passed','failed','retest'],true)) {
                        throw new \RuntimeException('Acceptance evidence invalid');
                    }
                    $recordedAt=$row['recorded_at']??null;
                    if (!is_string($recordedAt)||!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/D',$recordedAt)) {
                        throw new \RuntimeException('Acceptance timestamp invalid');
                    }
                    if ($recordedRelease!==$release) $state='retest';
                }
                $items[$module][$test]=[
                    'status'=>$state,'recorded_release'=>$recordedRelease,'recorded_at'=>$recordedAt,
                ];
            }
        }
        $summary=OfficeSandboxOverview::summarize($catalog,static fn(string $module,string $test):array=>$items[$module][$test]);
        $complete=$summary['total']>0&&$summary['totals']['passed']===$summary['total'];
        $gates=[
            ['key'=>'functional','label'=>'Functionele acceptatie van deze sandboxversie','status'=>$complete?'confirmed':'blocked',
                'detail'=>$complete?'Alle punten in de huidige catalogus zijn als goedgekeurd geregistreerd. Dit bewijst geen volledige releaseacceptatie.':'Niet alle beoordelingspunten zijn goedgekeurd voor deze versie.'],
            ['key'=>'scope','label'=>'Afgebakende release-inhoud en afhankelijkheden','status'=>'unverified','detail'=>'Een gereviewd releasepakket met wijzigingsoverzicht en afhankelijkheden ontbreekt nog.'],
            ['key'=>'ci','label'=>'Technische controles en onafhankelijke review','status'=>'unverified','detail'=>'Exacte-head CI, integratie en review zijn nog niet aangesloten op dit overzicht.'],
            ['key'=>'production','label'=>'Actuele liveversie en compatibiliteit','status'=>'unverified','detail'=>'De huidige productieomgeving en de schema- en configuratieverschillen zijn nog niet bevestigd.'],
            ['key'=>'recovery','label'=>'Back-up, migratieplan en herstelplan','status'=>'unverified','detail'=>'Een beoordeeld productieplan en herstelbewijs ontbreken.'],
            ['key'=>'approval','label'=>'Onafhankelijke productievrijgave','status'=>'blocked','detail'=>'De beveiligde releaseaanvraag en onafhankelijke goedkeuring zijn nog niet aangesloten.'],
        ];
        $report=[
            'type'=>'companycontrol.sandbox.release-evidence.v1',
            'sandbox_release'=>$release,
            'catalog_sha256'=>hash('sha256',json_encode($catalog,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)),
            'acceptance'=>$summary,
            'items'=>$items,
            'gates'=>$gates,
            'publication_allowed'=>false,
            'purpose'=>'read_only_evidence_not_deployment_authorization',
        ];
        return $report+['evidence_sha256'=>hash('sha256',json_encode($report,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))];
    }
}
