<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

use PDO;
use DomainException;
use Brebo\Office\Maintenance\{OfficeMaintenanceRepository,OfficeMaintenanceDmjop,OfficeMaintenanceInput,OfficeMaintenancePlan};

require_once __DIR__.'/OfficeMarketImpactFinance.php';
require_once dirname(__DIR__).'/Maintenance/OfficeMaintenanceRepository.php';

/** Reviewed investment-price evidence -> separate native DMJOP depreciation alternative. */
final class OfficeMarketDmjopTransfer
{
    private readonly OfficeMarketImpactFinance $finance;
    private readonly OfficeMarketImpact $impact;
    private readonly OfficeMaintenanceRepository $repo;
    public function __construct(private readonly PDO $db){
        $this->finance=new OfficeMarketImpactFinance($db);
        $this->impact=new OfficeMarketImpact($db);
        $this->repo=new OfficeMaintenanceRepository($db);
    }
    private function lock(callable $work):mixed{
        if($this->db->inTransaction())throw new DomainException('Een zelfstandige DMJOP-overdracht is vereist.');
        if((int)$this->db->query("SELECT GET_LOCK('office_market_monitor_import',0)")->fetchColumn()!==1)
            throw new DomainException('Bronregister wordt bijgewerkt.');
        try{
            if((int)$this->db->query("SELECT GET_LOCK('office_market_index_write',0)")->fetchColumn()!==1)
                throw new DomainException('Indexregister wordt bijgewerkt.');
            try{return $work();}finally{$this->db->query("SELECT RELEASE_LOCK('office_market_index_write')");}
        }finally{$this->db->query("SELECT RELEASE_LOCK('office_market_monitor_import')");}
    }
    private function prepare(string $actor,int $id,int $proposalId,string $expected):array{
        if(!$this->finance->can($actor,'impact_finance_apply'))throw new DomainException('Financieel toepasrecht ontbreekt.');
        $row=$this->finance->read($actor,$id,$proposalId);
        $data=$row['data'];$s=$data['scenario'];$item=$data['item'];
        $proposal=$this->impact->read($actor,$proposalId);
        if(!$row['current']||$row['status']!=='approved'||!hash_equals($row['content_sha256'],$expected)
            ||$proposal['scope_kind']!=='maintenance'||$item['kind']!=='dmjop_asset'
            ||$s['status']!=='reviewed_measurement_scenario')
            throw new DomainException('Actueel onafhankelijk beoordeeld gemeten investeringsscenario vereist.');
        $building=(int)$proposal['scope_id'];$state=$this->repo->load((int)$actor,$building);$d=$state['dossier'];
        if(!OfficeMaintenanceDmjop::isDmjop($d))throw new DomainException('Actief DMJOP-beleidsprofiel vereist.');
        if(!hash_equals($proposal['data']['context']['revision'],OfficeMarketImpactContext::hash(['revision'=>$state['revision'],'dossier'=>$d])))
            throw new DomainException('DMJOP-dossier is gewijzigd.');
        $year=(string)$d['settings']['price_year'];
        if(substr($s['from'],0,4)!==$year||substr($s['to'],0,4)!==$year)
            throw new DomainException('Beide perioden moeten binnen het bestaande prijspeiljaar liggen.');
        $parts=explode(':',(string)$item['record_id']);
        if(count($parts)!==2)throw new DomainException('Ongeldige investeringsidentiteit.');
        [$sourceScenario,$measureId]=$parts;
        $scenarios=array_column($d['scenarios'],null,'id');
        $origin=$scenarios[$sourceScenario]??null;
        $asset=$d['dmjop_assets'][$sourceScenario][$measureId]??null;
        $measure=array_column($d['measures'],null,'id')[$measureId]??null;
        if(!$origin||$sourceScenario==='basis'||!$asset||!$measure
            ||!hash_equals($asset['source_hash'],OfficeMaintenanceDmjop::sourceHash($d,$sourceScenario))
            ||!hash_equals($item['record_sha256'],OfficeMarketImpactContext::hash(['scenario'=>$sourceScenario,'measure'=>$measure,'asset'=>$asset])))
            throw new DomainException('Actuele native investeringsgrondslag ontbreekt.');
        $before=$s['before_cents'];$after=$s['after_cents'];
        if($asset['acquisition_cents']!==$before||!is_int($after)||$after<=0||$before===$after||$after<$asset['residual_cents'])
            throw new DomainException('Aanschafwaarde wijkt af, is niet gewijzigd of valt onder de bestaande restwaarde.');
        if(isset($origin['optimization']))throw new DomainException('Geoptimaliseerde planning vereist eigen inhoudelijke beoordeling.');
        foreach($d['cost_factors'] as $factor){
            if($factor['enabled']&&$factor['scope']==='scenario'&&$factor['target_id']===$sourceScenario)
                throw new DomainException('Scenariospecifieke kostenfactoren vereisen beoordeling in de DMJOP-werkbank.');
        }
        $altId='market-asset-'.$id.'-'.substr($expected,0,12);
        if(isset($scenarios[$altId]))throw new DomainException('Dit investeringsscenario is al verwerkt.');
        $old=OfficeMaintenancePlan::build($d,$sourceScenario);
        $candidate=$d;$alternative=$origin;
        $alternative['id']=$altId;$alternative['name']='Marktinvestering #'.$id;
        $alternative['description']='Afschrijvingsvergelijking voor één investering; bronalternatief '.$sourceScenario
            .'; maatregel '.$measureId.'; financieel bewijs '.$id.' SHA-256 '.$expected
            .'; bron '.$data['source_sha256'].'; periode '.$s['from'].' tot '.$s['to']
            .'. Uitvoeringsplan en reserve blijven gelijk. Geen overname van andere investeringen, energie- of subsidiebeoordelingen. '.$data['basis_note'];
        $candidate['scenarios'][]=$alternative;
        $candidate=OfficeMaintenanceInput::validate($candidate);
        $newAsset=$asset;
        $newAsset['scenario_id']=$altId;$newAsset['measure_id']=$measureId;
        $newAsset['source_hash']=OfficeMaintenanceDmjop::sourceHash($candidate,$altId);
        $newAsset['acquisition_cents']=$after;
        $newAsset['source']='Marktmonitor financieel bewijs #'.$id.' SHA-256 '.$expected.'; bron '.$data['source_sha256']
            .'; bestaande investering '.$sourceScenario.':'.$measureId.'.';
        // Native asset method checks policy, measure, planning year, residual and lives.
        $candidate=OfficeMaintenanceDmjop::saveAsset($candidate,$newAsset);
        $candidate=OfficeMaintenanceInput::validate($candidate);
        $new=OfficeMaintenancePlan::build($candidate,$altId);
        foreach(['occurrences','years','summary'] as $key){
            if($old[$key]!==$new[$key])throw new DomainException('Afschrijvingsalternatief zou de technische planning of reserve wijzigen.');
        }
        if(($candidate['dmjop_assets'][$sourceScenario]??null)!==($d['dmjop_assets'][$sourceScenario]??null)
            ||($candidate['dmjop_energy']??[])!==($d['dmjop_energy']??[])
            ||($candidate['dmjop_funding']??[])!==($d['dmjop_funding']??[]))
            throw new DomainException('Bestaand DMJOP-bewijs zou wijzigen.');
        $oldSchedule=OfficeMaintenanceDmjop::depreciation($asset);
        $newSchedule=OfficeMaintenanceDmjop::depreciation($candidate['dmjop_assets'][$altId][$measureId]);
        $preview=['id'=>$id,'proposal_id'=>$proposalId,'financial_sha256'=>$expected,'building_id'=>$building,'revision'=>$state['revision'],
            'scenario_id'=>$altId,'source_scenario'=>$sourceScenario,'measure_id'=>$measureId,'label'=>$measure['description'],
            'old_schedule'=>$oldSchedule,'new_schedule'=>$newSchedule,'plan_summary'=>$old['summary'],
            'other_asset_count'=>max(0,count($d['dmjop_assets'][$sourceScenario])-1),
            'energy_not_copied'=>isset($d['dmjop_energy'][$sourceScenario]),
            'funding_not_copied'=>isset($d['dmjop_funding'][$sourceScenario]),
            'dossier_sha256'=>OfficeMarketImpactContext::hash($candidate)];
        return ['preview'=>$preview,'dossier'=>$candidate];
    }
    public function preview(string $actor,int $id,int $proposalId,string $expected):array{
        return $this->lock(fn()=>$this->prepare($actor,$id,$proposalId,$expected)['preview']);
    }
    public function apply(string $actor,int $id,int $proposalId,string $expected,string $previewHash):array{
        return $this->lock(function()use($actor,$id,$proposalId,$expected,$previewHash):array{
            $result=$this->prepare($actor,$id,$proposalId,$expected);$p=$result['preview'];
            if(!hash_equals(OfficeMarketImpactFinance::previewHash($p),$previewHash))throw new DomainException('DMJOP-voorvertoning gewijzigd; reken opnieuw.');
            $revision=$this->repo->save((int)$actor,$p['building_id'],$result['dossier'],$p['revision'],'save_dmjop_asset');
            return ['building_id'=>$p['building_id'],'scenario_id'=>$p['scenario_id'],'revision'=>$revision];
        });
    }
}
