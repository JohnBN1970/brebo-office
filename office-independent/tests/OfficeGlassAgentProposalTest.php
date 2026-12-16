<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Building/OfficeGlassAgentProposal.php';

use Brebo\Office\Building\OfficeGlassAgentProposal;

$base = ['lines' => [['building_part_id'=>'G-01','recipe_code'=>'glass_supply','quantity'=>null,'status'=>'requires_review']], 'questions'=>[]];
$missing = OfficeGlassAgentProposal::enrich($base, []);
assert(count($missing['lines'][0]['glass_agent_proposal']['questions']) >= 7);
assert($missing['lines'][0]['quantity'] === null);
assert($missing['lines'][0]['status'] === 'requires_review');

$verified = static fn ($value) => ['value'=>$value,'verified'=>true,'source_ref'=>'drawing:revision-2'];
$positions = [['building_part_id'=>'G-01','building_height_m'=>$verified(21.4),
 'installation_height_m'=>$verified(17.2),'fire_separation_requirement'=>$verified(['required'=>true,'classification'=>'EI30']),
 'wind_assessment'=>$verified(['state'=>'passed']),'glass_product_ref'=>$verified('PRODUCT-01'),
 'ventilation_assessment'=>$verified(['grille_required'=>true,'required_capacity_dm3_s'=>12]),
 'ventilation_grille_ref'=>$verified('ROOSTER-01'),'verified_dimensions'=>$verified(['width_mm'=>1000,'height_mm'=>1500])]];
$proposed = OfficeGlassAgentProposal::enrich($base,$positions);
assert(in_array('Brandwerende complete glas-/kozijnconstructie moet worden aangetoond', $proposed['lines'][0]['glass_agent_proposal']['questions'],true));
assert($proposed['lines'][0]['glass_agent_proposal']['technical_status']==='requires_expert_review');
assert($proposed['lines'][0]['quantity']===null);
echo "Glass agent proposal contracts PASS\n";
