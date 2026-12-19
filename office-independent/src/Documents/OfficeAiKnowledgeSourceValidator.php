<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use PDO;
use Throwable;

/** Revalidates source-backed knowledge before any shared history, catalogue or AI-context read. */
final class OfficeAiKnowledgeSourceValidator
{
    private ?\Brebo\Office\Maintenance\OfficeMaintenanceKnowledge $maintenance = null;

    public function __construct(private readonly PDO $db) {}

    public function __invoke(string $actor,string $type,string $scope,string $domain,array $row):bool
    {
        if($type!=='project'||!preg_match('/^[1-9][0-9]{0,18}$/D',$scope))return false;
        try{$content=json_decode((string)($row['content']??''),true,64,JSON_THROW_ON_ERROR);}
        catch(\JsonException){return true;}
        if(!is_array($content)||!in_array(($content['schema']??null),[
            'mjop_price_evidence_v1','mjop_calc_recipe_evidence_v1'
        ],true))return true;
        try{
            if($this->maintenance===null){
                require_once dirname(__DIR__).'/Maintenance/OfficeMaintenanceKnowledge.php';
                $this->maintenance=new \Brebo\Office\Maintenance\OfficeMaintenanceKnowledge($this->db);
            }
            return $this->maintenance->isKnowledgeEvidenceReadable($actor,$type,$scope,$domain,$row);
        }catch(Throwable){return false;}
    }
}
