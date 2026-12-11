<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Documents/OfficeAiKnowledgeReview.php';
use Brebo\Office\Documents\{OfficeAiKnowledgeStore,OfficeAiKnowledgeReview,OfficeAiKnowledgeView};

$dsn=getenv('OFFICE_AI_KNOWLEDGE_CI_DSN');
if (!is_string($dsn)||!preg_match('/^mysql:host=127\.0\.0\.1;port=(?:3306|33306);dbname=calc_ai_knowledge_ci(?:;charset=utf8mb4)?$/D',$dsn)) throw new RuntimeException('Disposable local knowledge CI database required.');
$db=new PDO($dsn,getenv('OFFICE_AI_KNOWLEDGE_CI_USER')?:'root',getenv('OFFICE_AI_KNOWLEDGE_CI_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='calc_ai_knowledge_ci')throw new RuntimeException('Unsafe database');
$allowReview=true;
$access=static function(string $actor,string $type,string $scope,string $action)use(&$allowReview):bool{
    return $type==='project'&&$scope==='31'&&(($actor==='7'&&in_array($action,['create','read','review'],true))||($actor==='8'&&($action==='read'||($allowReview&&$action==='review'))));
};
$store=new OfficeAiKnowledgeStore($db,$access);$review=new OfficeAiKnowledgeReview($store);
$n=0;$check=static function(bool $ok,string $label)use(&$n):void{++$n;if(!$ok)throw new RuntimeException($label);};
$deny=static function(callable $fn,string $message)use($check):void{
    try{$fn();}catch(RuntimeException|InvalidArgumentException $e){$check($e->getMessage()===$message,$message.' not enforced: '.$e->getMessage());return;}
    throw new RuntimeException('Expected rejection: '.$message);
};
$session=str_repeat('a',64);$secret=str_repeat('b',64);$domain='inspection';
$content=json_encode(['schema'=>'mjop_advice_v1','classification'=>'CI-1','material'=>'CI hout','description'=>'Fictieve maatregel <script>','kind'=>'preventief','defect_code'=>null,'cycle_years'=>6,'cycle_basis'=>'maintenance','building_year_fallback'=>false,'unit'=>'m2','unit_cost_cents'=>12345,'price_year'=>2026],JSON_THROW_ON_ERROR);
$id=$store->create('7','project','31',$domain,'CI onderhoud <script>',$content,'Fictieve bron <img>');
try{
    $hash=hash('sha256',$content);
    $post=['action'=>'approve','knowledge_id'=>$id,'revision'=>'1','content_hash'=>$hash,'form_complete'=>'1','csrf'=>OfficeAiKnowledgeReview::token($session,$secret,'31',$domain,$id,'1',$hash)];
    $history=$store->history('7','project','31',$id);
    $check(!str_contains(OfficeAiKnowledgeView::reviewPanel($history,'7',$post['csrf'],true),'name="action" value="approve"'),'Author must not see approval button');
    $html=OfficeAiKnowledgeView::reviewPanel($history,'8',$post['csrf'],true);
    $check(str_contains($html,'Deze revisie goedkeuren')&&str_contains($html,'123,45')&&str_contains($html,'&lt;script&gt;')&&!str_contains($html,'<script>')&&str_contains($html,$hash),'Readable exact escaped review');
    $deny(fn()=>$review->approve('7',$session,$secret,'31',$domain,$id,$post),'knowledge_approval_denied');
    $deny(fn()=>$review->approve('8',str_repeat('c',64),$secret,'31',$domain,$id,$post),'knowledge_csrf_denied');
    $deny(fn()=>$review->approve('8',$session,$secret,'31','construction',$id,$post),'knowledge_csrf_denied');
    $deny(fn()=>$review->approve('8',$session,$secret,'31',$domain,$id,array_replace($post,['content_hash'=>str_repeat('0',64)])),'knowledge_csrf_denied');
    $deny(fn()=>$review->approve('8',$session,$secret,'31',$domain,$id,array_replace($post,['form_complete'=>'0'])),'knowledge_invalid_input');
    $deny(fn()=>$review->approve('9',$session,$secret,'31',$domain,$id,$post),'knowledge_access_denied');
    $allowReview=false;$deny(fn()=>$review->approve('8',$session,$secret,'31',$domain,$id,$post),'knowledge_access_denied');$allowReview=true;
    $check($store->approved('7','project','31',$domain)===[],'Rejected requests leave source a draft');
    $store->revise('7','project','31',$id,1,'CI revisie',$content,'CI nieuwe bron');
    $deny(fn()=>$review->approve('8',$session,$secret,'31',$domain,$id,$post),'knowledge_approval_denied');
    $wrongHash=str_repeat('0',64);$wrong=array_replace($post,['revision'=>'2','content_hash'=>$wrongHash,'csrf'=>OfficeAiKnowledgeReview::token($session,$secret,'31',$domain,$id,'2',$wrongHash)]);
    $deny(fn()=>$review->approve('8',$session,$secret,'31',$domain,$id,$wrong),'knowledge_approval_denied');
    $wrongDomain=array_replace($post,['revision'=>'2','csrf'=>OfficeAiKnowledgeReview::token($session,$secret,'31','construction',$id,'2',$hash)]);
    $deny(fn()=>$review->approve('8',$session,$secret,'31','construction',$id,$wrongDomain),'knowledge_approval_denied');
    $post['revision']='2';$post['csrf']=OfficeAiKnowledgeReview::token($session,$secret,'31',$domain,$id,'2',$hash);
    $review->approve('8',$session,$secret,'31',$domain,$id,$post);
    $approved=$store->approved('7','project','31',$domain);
    $check(count($approved)===1&&(int)$approved[0]['revision']===2&&$approved[0]['approved_by']==='8'&&hash_equals($hash,$approved[0]['content_sha256']),'Exact independently approved revision now available');
    $deny(fn()=>$review->approve('8',$session,$secret,'31',$domain,$id,$post),'knowledge_approval_denied');
    $check(!str_contains(OfficeAiKnowledgeView::reviewPanel($store->history('7','project','31',$id),'8',$post['csrf'],true),'name="action" value="approve"'),'Approved revision cannot be approved again');
    echo "OFFICE_KNOWLEDGE_REVIEW_PASS checks=$n\n";
} finally {
    $db->prepare('DELETE FROM office_ai_knowledge_withdrawals WHERE knowledge_id=?')->execute([$id]);
    $db->prepare('DELETE FROM office_ai_knowledge_revisions WHERE knowledge_id=?')->execute([$id]);
}
