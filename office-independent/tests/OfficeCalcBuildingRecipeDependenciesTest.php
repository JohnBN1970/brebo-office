<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Calculation/OfficeCalcBuildingRecipe.php';
use Brebo\Office\Calculation\OfficeCalcBuildingRecipe;

$expect=static function(bool $value,string $message):void { if (!$value) throw new RuntimeException($message); };
$reject=static function(callable $action,string $message):void { try {$action();} catch (DomainException) {return;} throw new RuntimeException($message); };
$source=['id'=>19,'building_id'=>4,'revision'=>2,'housing_type_id'=>null,'quantity'=>'16','unit'=>'st','description'=>'16 kozijnen'];
$input=['recipe_instance_id'=>'linked','recipe_name'=>'Kozijnmontage met gekoppelde regels','width_m'=>'1.2','height_m'=>'1.5','lines'=>[
    ['key'=>'labor','description'=>'Montage per benodigde meter','cost_type'=>'labor','unit'=>'uur','basis'=>'line','parent_line_key'=>'wood','factor'=>'0.15','unit_cost'=>'55'],
    ['key'=>'screws','description'=>'Bevestiging','cost_type'=>'material','unit'=>'st','basis'=>'line','parent_line_key'=>'wood','factor'=>'4','unit_cost'=>'15','package_size'=>'100','price_basis'=>'package'],
    ['key'=>'wood','description'=>'Stelhout','cost_type'=>'material','unit'=>'m','basis'=>'perimeter_m','factor'=>'1','unit_cost'=>'999','loss_pct'=>'10','package_size'=>'6'],
    ['key'=>'glue','description'=>'Lijm per bevestiging','cost_type'=>'material','unit'=>'l','basis'=>'line','parent_line_key'=>'screws','factor'=>'0.001','unit_cost'=>'10'],
]];
$price=['unit'=>'m','unit_price'=>'4.0000','source_reference'=>'catalogue:fixture:price-1'];
$prices=['wood'=>$price];
$result=OfficeCalcBuildingRecipe::calculate($input,$source,$prices);
$lines=array_column($result['lines'],null,'key');
$expect(array_column($result['lines'],'key')===['labor','screws','wood','glue'],'Presentation order is retained');
$expect($result['dependency_order']===['wood','labor','screws','glue'],'Later parent is calculated before its dependents');
$expect($lines['wood']['required_quantity']==='95.0400' && $lines['wood']['purchase_quantity']==='96.0000','Parent loss and packaging remain separate');
$expect($lines['screws']['source_quantity']==='95.0400' && $lines['screws']['required_quantity']==='380.1600'
    && $lines['screws']['canonical_quantity']==='4.0000','Child uses consumption, not rounded parent purchase');
$expect($lines['glue']['source_quantity']==='380.1600' && $lines['glue']['required_quantity']==='0.3801','Grandchild follows consumption, not parent package count');
$expect($lines['labor']['hours']==='14.2560' && $lines['labor']['cost_total']==='784.08000000','Labor follows the explicit dependent quantity');
$expect($result['direct_cost']==='1231.88100000','Dependent costs total once with unchanged price basis');
$expect($lines['wood']['unit_cost']==='4.0000' && $lines['wood']['price_source']===$price,'Server-resolved price snapshot remains authoritative');
$expect($result['input']['lines'][0]['parent_line_key']==='wood' && $result['input']['lines'][2]['parent_line_key']===null,'Dependency is persisted in the normal recipe snapshot');

$manual=$input;
$manual['lines'][2]['manual_quantity']='100';
$manualResult=OfficeCalcBuildingRecipe::calculate($manual,$source,$prices);
$manualLines=array_column($manualResult['lines'],null,'key');
$expect($manualLines['wood']['purchase_quantity']==='102.0000' && $manualLines['labor']['hours']==='15.0000','Parent manual consumption propagates without purchase overstatement');
$expect($manualResult['direct_cost']==='1297.00000000','Manual parent gives reproducible exact total');
$frozenChild=$manual;
$frozenChild['lines'][1]['manual_quantity']='200';
$frozen=OfficeCalcBuildingRecipe::calculate($frozenChild,$source,$prices);
$frozenLines=array_column($frozen['lines'],null,'key');
$expect($frozenLines['screws']['required_quantity']==='200.0000' && $frozenLines['glue']['required_quantity']==='0.2000','Explicit child override drives its own descendants');
$legacyEditor=$frozen['input'];
unset($legacyEditor['lines'][0]['parent_line_key'],$legacyEditor['lines'][1]['manual_quantity']);
$roundtrip=OfficeCalcBuildingRecipe::calculate($legacyEditor,$source,$prices,$frozen['input']);
$expect($roundtrip['lines']===$frozen['lines'],'Omitted fields preserve dependency and manual override');
$reset=$frozen['input'];
$reset['lines'][2]['manual_quantity']='';
$reset['lines'][1]['manual_quantity']='';
$resetResult=OfficeCalcBuildingRecipe::calculate($reset,$source,$prices,$frozen['input']);
$expect($resetResult['lines']===$result['lines'],'Explicit empty overrides restore dependent formulas');
$resetDependency=$input;
$resetDependency['lines'][0]['basis']='item';
$resetDependency['lines'][0]['parent_line_key']='';
$resetDependency['lines'][0]['factor']='1.5';
$resetLines=array_column(OfficeCalcBuildingRecipe::calculate($resetDependency,$source,$prices)['lines'],null,'key');
$expect($resetLines['labor']['hours']==='24.0000' && $resetLines['labor']['parent_line_key']===null,'Direct building basis explicitly resets a dependency');

$shuffled=$input;
$shuffled['lines']=array_reverse($shuffled['lines']);
$shuffleResult=OfficeCalcBuildingRecipe::calculate($shuffled,$source,$prices);
$expect($shuffleResult['direct_cost']===$result['direct_cost'],'Calculation is independent of entered row order');
foreach ([
    static function(array $v):array {$v['lines'][0]['parent_line_key']='missing';return $v;},
    static function(array $v):array {$v['lines'][0]['parent_line_key']='labor';return $v;},
    static function(array $v):array {$v['lines'][2]['basis']='line';$v['lines'][2]['parent_line_key']='labor';return $v;},
    static function(array $v):array {$v['lines'][2]['basis']='line';$v['lines'][2]['parent_line_key']='glue';return $v;},
    static function(array $v):array {$v['lines'][2]['basis']='line';$v['lines'][2]['parent_line_key']='labor';$v['lines'][0]['manual_quantity']='2';$v['lines'][2]['manual_quantity']='3';return $v;},
    static function(array $v):array {unset($v['lines'][0]['parent_line_key']);return $v;},
    static function(array $v):array {$v['lines'][0]['parent_line_key']=['wood'];return $v;},
    static function(array $v):array {$v['lines'][0]['basis']='item';return $v;},
    static function(array $v):array {$v['lines'][3]['key']='wood';return $v;},
] as $change) {
    $bad=$change($input);
    $reject(fn()=>OfficeCalcBuildingRecipe::calculate($bad,$source,$prices),'Invalid, ambiguous or cyclic dependency must fail before persistence');
}

// The same recipe kernel works across disciplines, without a dwelling type or rectangular dimensions.
$scenarios=[
    ['description'=>'Schilderwerk gevel','quantity'=>'120','unit'=>'m²','recipe'=>'paint','factor'=>'0.25','basis'=>'area_m2','cost_type'=>'labor','line_unit'=>'uur','unit_cost'=>'40','expected'=>'1200.00000000'],
    ['description'=>'Dakbedekking','quantity'=>'60','unit'=>'m2','recipe'=>'roof','factor'=>'1.05','basis'=>'source','cost_type'=>'material','line_unit'=>'m2','unit_cost'=>'12','expected'=>'756.00000000'],
    ['description'=>'Installatie leiding','quantity'=>'25','unit'=>'m','recipe'=>'pipe','factor'=>'0.4','basis'=>'source','cost_type'=>'labor','line_unit'=>'uur','unit_cost'=>'50','expected'=>'500.00000000'],
    ['description'=>'Fundering beton','quantity'=>'8','unit'=>'m3','recipe'=>'foundation','factor'=>'1','basis'=>'source','cost_type'=>'material','line_unit'=>'m3','unit_cost'=>'110','expected'=>'880.00000000'],
    ['description'=>'Staalconstructie','quantity'=>'400','unit'=>'kg','recipe'=>'steel','factor'=>'1','basis'=>'source','cost_type'=>'subcontract','line_unit'=>'kg','unit_cost'=>'3.5','expected'=>'1400.00000000'],
    ['description'=>'Materieelinzet','quantity'=>'3','unit'=>'dag','recipe'=>'equipment','factor'=>'1','basis'=>'source','cost_type'=>'equipment','line_unit'=>'dag','unit_cost'=>'150','expected'=>'450.00000000'],
    ['description'=>'Bouwplaatsvoorziening','quantity'=>'1','unit'=>'post','recipe'=>'site','factor'=>'1','basis'=>'source','cost_type'=>'other','line_unit'=>'post','unit_cost'=>'250','expected'=>'250.00000000']
];
foreach($scenarios as $case){
    $native=array_replace($source,['quantity'=>$case['quantity'],'unit'=>$case['unit'],'description'=>$case['description']]);
    $general=['recipe_instance_id'=>$case['recipe'],'recipe_name'=>$case['description'],'lines'=>[
        ['key'=>'work','description'=>$case['description'],'cost_type'=>$case['cost_type'],'unit'=>$case['line_unit'],'basis'=>$case['basis'],
            'factor'=>$case['factor'],'unit_cost'=>$case['unit_cost']]
    ]];
    $projection=OfficeCalcBuildingRecipe::calculate($general,$native);
    $expect($projection['geometry']===null&&$projection['direct_cost']===$case['expected'],'Native quantity without window geometry: '.$case['description']);
}
$panels=array_replace($source,['quantity'=>'10','unit'=>'st','description'=>'Plafondpanelen']);
$panelRecipe=['recipe_instance_id'=>'ceiling','recipe_name'=>'Plafondpanelen','width_m'=>'0.6','height_m'=>'1.2','lines'=>[
    ['key'=>'surface','description'=>'Afwerken plafondpanelen','cost_type'=>'material','unit'=>'m2','basis'=>'area_m2','factor'=>'1','unit_cost'=>'10'],
    ['key'=>'edge','description'=>'Randafwerking','cost_type'=>'labor','unit'=>'uur','basis'=>'perimeter_m','factor'=>'0.1','unit_cost'=>'50']
]];
$panelResult=OfficeCalcBuildingRecipe::calculate($panelRecipe,$panels);
$expect($panelResult['geometry']['area_total_m2']==='7.2000'&&$panelResult['geometry']['perimeter_total_m']==='36.0000'
    &&!isset($panelResult['geometry']['discipline'],$panelResult['geometry']['housing_types'])
    &&$panelResult['direct_cost']==='252.00000000','Generic rectangular panels require no fabricated window or housing identity');
$linear=array_replace($source,['quantity'=>'25','unit'=>'m','description'=>'Leiding']);
$invalid=$panelRecipe;$invalid['width_m']='';$invalid['height_m']='';
$reject(fn()=>OfficeCalcBuildingRecipe::calculate($invalid,$linear),'A linear source must never imply area or perimeter');
echo "OFFICE_CALC_GENERIC_RECIPE_DISCIPLINES=PASS\n";

echo "OFFICE_CALC_BUILDING_RECIPE_DEPENDENCIES=PASS\n";

/* The exact audited knowledge revision is verified inside the existing recipe write transaction. */
require_once __DIR__.'/../src/Calculation/OfficeCalcKnowledgeNorm.php';
require_once __DIR__.'/../src/Documents/OfficeAiKnowledgeStore.php';
$normClass=\Brebo\Office\Calculation\OfficeCalcKnowledgeNorm::class;
$normDb=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$normDb->exec("CREATE TABLE office_ai_knowledge_revisions(
    knowledge_id TEXT, revision INTEGER, scope_type TEXT, scope_id TEXT, domain_code TEXT,
    title TEXT, content TEXT, source_reference TEXT, content_sha256 TEXT, authored_by TEXT,
    status TEXT DEFAULT 'draft', approved_by TEXT, approved_at TEXT, self_approved INTEGER DEFAULT 0,
    PRIMARY KEY (knowledge_id,revision))");
$grant=true;
$normStore=new \Brebo\Office\Documents\OfficeAiKnowledgeStore($normDb,
    static function(string $actor,string $type,string $scope,string $action)use(&$grant):bool{
        return $grant&&$actor==='7'&&$type==='project'&&$scope==='31'&&in_array($action,['read','create'],true);
    });
$normContent=$normClass::content(['cost_type'=>'labor','basis_unit'=>'m2','unit'=>'uur','factor'=>'0,1250']);
$expect($normClass::parse($normContent)['factor']==='0.1250','Exact reviewed four-decimal norm');
$normId=$normStore->create('7','project','31','calculation','Fictieve arbeidsnorm',$normContent,'Fictief onafhankelijk bronbewijs rev. 1');
$row=$normDb->query('SELECT * FROM office_ai_knowledge_revisions')->fetch(PDO::FETCH_ASSOC);
$expect($row['status']==='draft','New structured norm is not automatically approved');
$reject(static fn()=>$normClass::reference('31',$row),'Draft cannot issue a usable reference');
$normDb->exec("UPDATE office_ai_knowledge_revisions SET status='approved',approved_by='8',approved_at='2026-01-02'");
$row=$normDb->query('SELECT * FROM office_ai_knowledge_revisions')->fetch(PDO::FETCH_ASSOC);
$token=$normClass::reference('31',$row);
$normLine=['norm_source'=>$token,'basis'=>'source','cost_type'=>'labor','unit'=>'uur','factor'=>'0,1250','manual_quantity'=>'','parent_line_key'=>'','rate_code'=>'MONT'];
$verify=static fn(array $line,array $source=['unit'=>'m2'])=>$normClass::verify($normStore,7,$source,$line);
$reject(static fn()=>$verify($normLine),'Verification outside write transaction is refused');
$normDb->beginTransaction();
$expect($verify($normLine)['reference']===$token,'Approved revision is resolved in transaction');
$expect($verify(['norm_source'=>'manual'])===null,'Free-text assumptions remain separate');
foreach([
    ['factor'=>'0.1251'],['unit'=>'dag'],['cost_type'=>'material'],['basis'=>'area_m2'],['manual_quantity'=>'5'],
    ['parent_line_key'=>'parent'],['rate_code'=>''],['norm_source'=>substr($token,0,-1).($token[-1]==='a'?'b':'a')],
    ['norm_source'=>'knorm:invalid'],
] as $change)$reject(static fn()=>$verify(array_replace($normLine,$change)),'Tampered knowledge binding must be refused');
$reject(static fn()=>$verify($normLine,['unit'=>'st']),'Wrong building measure unit must be refused');
$omitted=$normLine;unset($omitted['manual_quantity']);
$reject(static fn()=>$verify($omitted),'Existing manual quantity must not silently survive omitted form field');
$grant=false;$reject(static fn()=>$verify($normLine),'Independent knowledge ACL must be checked');$grant=true;
$normDb->rollBack();
$normDb->exec("INSERT INTO office_ai_knowledge_revisions (knowledge_id,revision,scope_type,scope_id,domain_code,title,content,source_reference,content_sha256,authored_by)
    SELECT knowledge_id,2,scope_type,scope_id,domain_code,title,content,source_reference,content_sha256,authored_by FROM office_ai_knowledge_revisions WHERE revision=1");
$normDb->beginTransaction();
$reject(static fn()=>$verify($normLine),'Earlier approved revision is stale as soon as a new draft exists');
$normDb->rollBack();
$reject(static fn()=>$normClass::parse('{"schema":"nacalculatie_observation_v1","actual_hours":"5"}'),'Observation is not an approved norm');
$reject(static fn()=>$normClass::content(['cost_type'=>'labor','basis_unit'=>'m2','unit'=>'uur','factor'=>'0']),'Zero norm must not be manufactured');
$reject(static fn()=>$normClass::content(['cost_type'=>'labor','basis_unit'=>'m2','unit'=>'dag','factor'=>'1']),'Labor consumption must use hours');
$reject(static fn()=>$normClass::parse(substr($normContent,0,-1).',"price":"5"}'),'Norm cannot carry an old price');
$materialContent=$normClass::content(['cost_type'=>'material','basis_unit'=>'m2','unit'=>'kg','factor'=>'2.1250']);
$materialId=$normStore->create('7','project','31','calculation','Fictief materiaal',$materialContent,'Fictieve bron rev. 1');
$q=$normDb->prepare("UPDATE office_ai_knowledge_revisions SET status='approved',approved_by='8',approved_at='2026-01-02' WHERE knowledge_id=?");$q->execute([$materialId]);
$q=$normDb->prepare('SELECT * FROM office_ai_knowledge_revisions WHERE knowledge_id=?');$q->execute([$materialId]);
$materialToken=$normClass::reference('31',$q->fetch(PDO::FETCH_ASSOC));
$materialLine=['norm_source'=>$materialToken,'basis'=>'source','unit'=>'kg','cost_type'=>'material','factor'=>'2.1250','manual_quantity'=>'','supplier_article_id'=>'123','price_id'=>'456','price_basis'=>'consumption_unit'];
$normDb->beginTransaction();
$expect($verify($materialLine)['factor']==='2.1250','Approved material consumption norm');
foreach([['supplier_article_id'=>''],['price_id'=>''],['price_basis'=>'package']] as $change)
    $reject(static fn()=>$verify(array_replace($materialLine,$change)),'Material norm requires exact current catalogue selection');
$normDb->rollBack();
$repository=file_get_contents(__DIR__.'/../src/Calculation/OfficeCalcCrmDraftLineRepository.php');
$expect(substr_count($repository,'$verifiedNorm === null && !$refreshPrices')===2
    &&str_contains($repository,'$metadata[\'norm_snapshots\'] = $normSnapshots')
    &&str_contains($repository,'OfficeCalcKnowledgeNorm::verify($normStore,$actor,$source,$line)')
    &&str_contains($repository,'$normalizedLine[\'cost_components\']!==null'),
    'Knowledge norm requires re-resolution of rates and material price and exact source snapshot');
echo "CALC_APPROVED_KNOWLEDGE_NORM=PASS\n";

// Exercise the real metadata writer on an ordinary grid edit, including all
// sibling rows sharing the same recipe snapshot. No production data is used.
require_once __DIR__.'/../src/Calculation/OfficeCalcCrmDraftLineRepository.php';
$overrideDb=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$overrideDb->exec('CREATE TABLE calculation_lines (id INTEGER PRIMARY KEY, version_id INTEGER, line_type TEXT, sort_order INTEGER, code TEXT, unit TEXT, quantity TEXT, labour_unit_cost TEXT, material_unit_cost TEXT, equipment_unit_cost TEXT, subcontracting_unit_cost TEXT, other_unit_cost TEXT, source_details TEXT)');
$overrideSource=['unit'=>'m2','quantity'=>'16','id'=>19,'building_id'=>4,'revision'=>2,'housing_type_id'=>null,'description'=>'Fictieve meetbron'];
$overrideInput=['recipe_instance_id'=>'verified','recipe_name'=>'Fictief kennisrecept','lines'=>[
    array_replace($normLine,['key'=>'labor','description'=>'Fictieve arbeid','unit_cost'=>'40']),
    array_replace($materialLine,['key'=>'material','description'=>'Fictief materiaal','unit_cost'=>'5'])
]];
$initial=OfficeCalcBuildingRecipe::calculate($overrideInput,$overrideSource);
$overrideMetadata=['instance_id'=>'verified','name'=>'Fictief kennisrecept','source'=>$overrideSource,'input'=>$initial['input'],
    'norm_snapshots'=>['labor'=>['reference'=>$token],'material'=>['reference'=>$materialToken]],'rate_snapshots'=>['labor'=>['code'=>'MONT']]];
$initialJson=json_encode(['_office_recipe_v1'=>$overrideMetadata],JSON_THROW_ON_ERROR);
$insert=$overrideDb->prepare("INSERT INTO calculation_lines VALUES(?,1,'item',?,?,?,?,?,?,?,?,?,?)");
$insert->execute([1,1,'L:rcp-verified-labor','uur','2.0000','40.0000','0.0000','0.0000','0.0000','0.0000',$initialJson]);
$insert->execute([2,2,'M:rcp-verified-material','kg','34.0000','0.0000','5.0000','0.0000','0.0000','0.0000',$initialJson]);
$repo=new \Brebo\Office\Calculation\OfficeCalcCrmDraftLineRepository($overrideDb);
$edit=new ReflectionMethod($repo,'preserveRecipeOverride');
$readRow=static fn(int $id)=>$overrideDb->query('SELECT * FROM calculation_lines WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);
$readMetadata=static fn(int $id)=>json_decode($readRow($id)['source_details'],true,512,JSON_THROW_ON_ERROR)['_office_recipe_v1'];
$overrideCosts=['labour_unit_cost'=>'40.0000','material_unit_cost'=>'0.0000','equipment_unit_cost'=>'0.0000','subcontracting_unit_cost'=>'0.0000','other_unit_cost'=>'0.0000'];
$edit->invoke($repo,1,$readRow(1),1,'labor','Verbeterde fictieve tekst','2.0000','uur','40.0000',null,$overrideCosts,7);
$textEdit=$readMetadata(1);
$expect($textEdit===$readMetadata(2)&&$textEdit['input']['lines'][0]['description']==='Verbeterde fictieve tekst'
    &&$textEdit['input']['lines'][0]['norm_source']===$token&&$textEdit['input']['lines'][0]['manual_quantity']===''
    &&$textEdit['input']['lines'][0]['cost_components']===null&&$textEdit['norm_snapshots']===$overrideMetadata['norm_snapshots'],
    'Text-only ordinary edit retains the verified norm, formula and sibling metadata');
$edit->invoke($repo,1,$readRow(1),1,'labor','Fictieve afwijking','3.0000','uur','40.0000',null,$overrideCosts,7);
$manualEdit=$readMetadata(1);
$expect($manualEdit===$readMetadata(2)&&$manualEdit['input']['lines'][0]['norm_source']===''
    &&$manualEdit['input']['lines'][0]['manual_quantity']==='3.0000'&&!isset($manualEdit['norm_snapshots']['labor'])
    &&$manualEdit['norm_snapshots']['material']['reference']===$materialToken
    &&$manualEdit['input']['lines'][1]['norm_source']===$materialToken,
    'A manual quantity edit clears only its own verified norm throughout the recipe');
$reopened=OfficeCalcBuildingRecipe::calculate($manualEdit['input'],$overrideSource,[],$manualEdit['input']);
$expect($reopened['lines'][0]['hours']==='3.0000'&&$reopened['input']['lines'][0]['norm_source']==='',
    'Recipe with a detached manual override remains editable and reproducible');
$probeHash=$manualEdit['snapshot_hash'];unset($manualEdit['snapshot_hash']);
$expect(hash_equals($probeHash,hash('sha256',json_encode($manualEdit,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))),
    'Ordinary edit recomputes the complete recipe snapshot hash');
echo "CALC_KNOWLEDGE_NORM_GRID_OVERRIDE=PASS\n";
