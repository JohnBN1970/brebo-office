<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use PDO;
use Throwable;

/** Revalidates source-backed knowledge before any shared history, catalogue or AI-context read. */
final class OfficeAiKnowledgeSourceValidator
{
    private ?\Brebo\Office\Maintenance\OfficeMaintenanceKnowledge $maintenance = null;

    public function __construct(private readonly PDO $db,private readonly ?PDO $catalogDb=null) {}

    public function __invoke(string $actor,string $type,string $scope,string $domain,array $row):bool
    {
        $raw=(string)($row['content']??'');
        $reference=$row['source_reference']??$row['source']??'';
        $reservedSource=is_string($reference)&&(str_starts_with($reference,'office:material-price:')
            ||str_starts_with($reference,'office:calc-approved-recipe:'));
        try{$content=json_decode($raw,true,64,JSON_THROW_ON_ERROR);}
        catch(\JsonException){return !$reservedSource;}
        if(!is_array($content))return !$reservedSource;
        if(!in_array(($content['schema']??null),['mjop_price_evidence_v1','mjop_calc_recipe_evidence_v1'],true))
            return !$reservedSource;
        // Only reserved MJOP evidence requires project scope; generic company/deal knowledge retains its existing access rules.
        if($type!=='project'||!preg_match('/^[1-9][0-9]{0,18}$/D',$scope)||(string)(int)$scope!==$scope)return false;
        if(!is_string($row['content_sha256']??null)||!hash_equals($row['content_sha256'],hash('sha256',$raw)))return false;
        try{
            if($this->maintenance===null){
                require_once dirname(__DIR__).'/Maintenance/OfficeMaintenanceKnowledge.php';
                $this->maintenance=new \Brebo\Office\Maintenance\OfficeMaintenanceKnowledge($this->db,$this->catalogDb);
            }
            return $this->maintenance->isKnowledgeEvidenceReadable($actor,$type,$scope,$domain,$row);
        }catch(Throwable){return false;}
    }
}
