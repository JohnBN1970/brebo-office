<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;

use DomainException;
use PDO;

require_once __DIR__.'/LockedBaselineLines.php';
require_once dirname(__DIR__).'/Calculation/OfficeCalcAcceptedCuttingBasis.php';

/**
 * Project manager's read-only material/technical preparation projection.
 * Reads only the accepted immutable execution snapshot, never current Calc.
 * Does not assign project totals to a WBS node, order, approve or release.
 */
final class OfficeProjectMaterialPreparation
{
    public function __construct(private readonly PDO $db){}

    public function forWorkPackage(int $actor,int $project,int $node,int $revision):?array
    {
        if(min($actor,$project,$node,$revision)<1)throw new DomainException('Ongeldige werkpakketbron.');
        $q=$this->db->prepare("SELECT n.id FROM office_project_wbs_nodes n
            JOIN office_project_memberships m ON m.project_id=n.project_id AND m.permission='manage'
            JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
            WHERE n.project_id=? AND n.id=? AND n.revision=? AND m.operator_id=?");
        $q->execute([$project,$node,$revision,$actor]);
        if($q->fetchColumn()===false)throw new DomainException('Geen toegang of gewijzigde werkpakketrevisie.');
        $baseline=(new LockedBaselineLines($this->db))->forProject($project);
        if($baseline===null||$baseline['execution_snapshot']===null)return null;
        $snapshot=$baseline['execution_snapshot'];$rows=[];$total=0;
        foreach($snapshot['rows'] as $row){
            if($row['included']!==true||!in_array('material',$row['cost_types'],true)
                ||bccomp($row['effective_quantity'],'0',4)===0)continue;
            $total++;
            if(count($rows)>=200)continue;
            $recipe=$row['recipe']??null;
            \Brebo\Office\Calculation\OfficeCalcAcceptedCuttingBasis::validate($row);
            // Deliberate allowlist: no price, margin, labour, notes or arbitrary metadata.
            $rows[]=['source_row_id'=>$row['source_row_id'],'description'=>$row['description'],
                'physical_quantity'=>$row['physical_quantity'],'unit'=>$row['unit'],
                'article_code'=>$row['price_source']['article_code']??null,
                'article_id'=>$row['price_source']['supplier_article_id']??null,
                'price_revision_id'=>$row['price_source']['price_id']??null,
                'recipe_base_quantity'=>is_array($recipe)&&($recipe['formula_matches']??false)===true?($recipe['base_quantity']??null):null,
                'recipe_required_quantity'=>is_array($recipe)&&($recipe['formula_matches']??false)===true?($recipe['required_quantity']??null):null,
                'cutting_basis'=>$row['cutting_basis']??null];
        }
        return ['project_id'=>$project,'wbs_node_id'=>$node,'wbs_revision'=>$revision,
            'baseline_id'=>$baseline['baseline_id'],'baseline_version'=>$baseline['version_number'],
            'source_sha256'=>$snapshot['source_hash'],'scope'=>'whole_project_not_allocated_to_work_package',
            'material_count'=>$total,'display_limit'=>200,'materials'=>$rows,'approved_for_execution'=>false];
    }
}
