<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingTwelveBuildRelationCandidates.php';

use Brebo\Office\Marketing\OfficeMarketingTwelveBuildRelationCandidates;

$expect=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$db=new class('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]) extends PDO {
    public bool $readOnly=false;
    public int $reads=0;
    public function prepare(string $query,array $options=[]):PDOStatement|false{
        if($this->readOnly){
            if(!preg_match('/^\s*SELECT\b/i',$query))throw new RuntimeException('Candidate lookup attempted a write.');
            $this->reads++;
        }
        return parent::prepare($query,$options);
    }
};
$groups=['recent'=>[
    ['external_id'=>'1','contractor_coc'=>'00123456'],
    ['external_id'=>'2','contractor_coc'=>'12345678'],
    ['external_id'=>'3','contractor_coc'=>'87654321'],
    ['external_id'=>'4','contractor_coc'=>'01234567'],
    ['external_id'=>'5','contractor_coc'=>'00123456 '],
    ['external_id'=>'6','contractor_coc'=>null],
    ['external_id'=>'7','contractor_coc'=>'12340000'],
    ['external_id'=>'8','contractor_coc'=>'00123456'],
], 'archive'=>[['external_id'=>'9','contractor_coc'=>'22222222']], 'history'=>[]];
$lookup=new OfficeMarketingTwelveBuildRelationCandidates($db);
$db->readOnly=true;
$expect($lookup->forGroups($groups,false)['12build:1']['state']==='unavailable'&&$db->reads===0,'Disabled lookup read CRM.');
$expect($lookup->forGroups($groups,true)['12build:1']['state']==='unavailable','Missing schema masquerades as no match.');
$db->readOnly=false;
$db->exec('CREATE TABLE office_crm_relations(id INTEGER PRIMARY KEY,chamber_of_commerce TEXT,display_name TEXT,status TEXT,relation_kind TEXT)');
$insert=$db->prepare('INSERT INTO office_crm_relations VALUES(?,?,?,?,?)');
foreach([
    [1,'00123456','Fictief <script>bedrijf</script>','active','company'],
    [2,'12345678','Fictief A','active','organization'],
    [3,'12345678','Fictief B','archived','company'],
    [4,'87654321','Fictief inactief','inactive','company'],
    [5,'12340000','Fictief persoon','active','person'],
    [6,'22222222 ','Fictief whitespace','active','company'],
    [7,'123456','Fictief ander nummer','active','company'],
] as $row)$insert->execute($row);
$db->readOnly=true;
$db->reads=0;
$result=$lookup->forGroups($groups,true);
$expect($result['12build:1']===['state'=>'candidate','relation_id'=>1,'display_name'=>'Fictief <script>bedrijf</script>'],'Exact leading-zero identity lost.');
$expect($result['12build:8']===$result['12build:1'],'Same KvK produced different candidates.');
$expect($result['12build:2']===['state'=>'ambiguous'],'Archived duplicate was ignored.');
foreach([3,7] as $id)$expect($result['12build:'.$id]===['state'=>'inactive_or_noncompany'],'Inactive or personal record suggested.');
foreach([5,6] as $id)$expect($result['12build:'.$id]===['state'=>'invalid_or_missing'],'Invalid source number normalized.');
foreach([4,9] as $id)$expect($result['12build:'.$id]===['state'=>'not_found'],'No exact match not distinguished.');
$expect($db->reads===1,'Lookup performed per-invitation queries.');
echo "12Build exact KvK review candidates fixtures passed\n";
