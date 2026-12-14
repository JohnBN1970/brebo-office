<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

final class OfficeAiProposalClient {
  public function __construct(private readonly OfficeAiKnowledgeContext $knowledge) {}
  public function propose(string $actor,string $project,string $domain,string $task,array $ids): array {
    if (getenv('OFFICE_BASE_PATH') !== '/office-test' || !preg_match('/^[1-9][0-9]{0,18}$/D',$actor) || !preg_match('/^[1-9][0-9]{0,18}$/D',$project) || trim($task)==='' || strlen($task)>12000) throw new \RuntimeException('AI request denied.');
    $payload=['actorId'=>$actor,'projectId'=>$project,'task'=>$task,'knowledge'=>$this->knowledge->select($actor,$project,$domain,$ids)];

    return self::send($payload);
  }

  /** Knowledge is selected through its existing project policy, never inherited from draft access. */
  public function proposeCalculation(string $actor,string $draft,string $task,array $selection=[]): array {
    if (getenv('OFFICE_BASE_PATH')!=='/office-test' || getenv('OFFICE_TEST_AI_CALCULATION_ENABLED')!=='enabled'
        || !preg_match('/^[1-9][0-9]{0,18}$/D',$actor) || !preg_match('/^[1-9][0-9]{0,18}$/D',$draft)
        || trim($task)==='' || strlen($task)>12000) throw new \RuntimeException('AI calculation request denied.');
    $payload=['actorId'=>$actor,'calculationDraftId'=>$draft,'task'=>$task,'knowledge'=>[]];
    if ($selection!==[]) {
      $project=(string)($selection['project_id']??'');
      if (!preg_match('/^[1-9][0-9]{0,18}$/D',$project) || !is_array($selection['ids']??null)) throw new \RuntimeException('knowledge_invalid_input');
      $payload['knowledgeProjectId']=$project;
      $payload['knowledge']=$this->knowledge->select($actor,$project,(string)($selection['domain']??''),$selection['ids']);
    }
    return self::send($payload);
  }

  /** Caller has already verified the building ACL, document source and explicit review request. */
  public static function proposeMaintenancePhoto(array $payload): array {
    if (getenv('OFFICE_BASE_PATH')!=='/office-test' || getenv('OFFICE_TEST_AI_MAINTENANCE_PHOTO_ENABLED')!=='enabled'
        || ($payload['kind']??null)!=='maintenance_photo') throw new \RuntimeException('AI photo request denied.');
    return self::send($payload);
  }

  public static function proposeMaintenanceText(array $payload): array {
    if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_TEST_AI_MAINTENANCE_TEXT_ENABLED')!=='enabled'||($payload['kind']??null)!=='maintenance_text')throw new \RuntimeException('AI text request denied.');
    return self::send($payload);
  }

  /** Caller has checked mailbox ACL, source identity and explicit business confirmation. */
  public static function proposeMailRead(array $payload): array {
    if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_TEST_AI_MAIL_ENABLED')!=='enabled'
        ||getenv('OFFICE_TEST_AI_MAIL_PRIVACY_VERIFIED')!=='enabled'||($payload['kind']??null)!=='mail_read'
        ||($payload['business_review_confirmed']??null)!==true)throw new \RuntimeException('AI mail request denied.');
    return self::send($payload);
  }

  /** Signed proposal-only transport for a separately cleared general research question. */
  public static function proposeInnovationFeasibility(array $payload): array {
    if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_TEST_INNOVATION_IDEAS_ENABLED')!=='enabled'
        ||getenv('OFFICE_TEST_AI_INNOVATION_ENABLED')!=='enabled'||getenv('OFFICE_TEST_AI_INNOVATION_PRIVACY_VERIFIED')!=='enabled'
        ||($payload['kind']??null)!=='innovation_feasibility'||($payload['public_scope_confirmed']??null)!==true
        ||count($payload)!==5||!is_string($payload['category']??null)||!is_string($payload['question']??null)
        ||strlen($payload['question'])>300||($payload['questionSha256']??null)!==hash('sha256',$payload['question'])) {
      throw new \RuntimeException('AI innovation request denied.');
    }
    return self::send($payload);
  }

  /** Explicit web-search opt-in, separate from ordinary AI concept processing. */
  public static function researchInnovationWeb(array $payload): array {
    if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_TEST_INNOVATION_IDEAS_ENABLED')!=='enabled'
        ||getenv('OFFICE_TEST_AI_INNOVATION_ENABLED')!=='enabled'||getenv('OFFICE_TEST_AI_INNOVATION_PRIVACY_VERIFIED')!=='enabled'
        ||getenv('OFFICE_TEST_AI_INNOVATION_WEB_ENABLED')!=='enabled'||getenv('OFFICE_TEST_AI_INNOVATION_WEB_PRIVACY_VERIFIED')!=='enabled'
        ||($payload['kind']??null)!=='innovation_web_research'||($payload['public_scope_confirmed']??null)!==true
        ||count($payload)!==6||!is_string($payload['category']??null)||!is_string($payload['criterion']??null)
        ||!is_string($payload['question']??null)||strlen($payload['question'])>300
        ||($payload['questionSha256']??null)!==hash('sha256',$payload['question'])){
      throw new \RuntimeException('AI web research request denied.');
    }
    return self::send($payload);
  }

  /** Market impact transport; caller must verify actual record ACL and explicit projection consent. */
  public static function proposeMarketImpact(array $payload): array {
    if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_TEST_MARKET_MONITOR_ENABLED')!=='enabled'
        ||getenv('OFFICE_TEST_MARKET_MONITOR_SCHEMA_VERIFIED')!=='enabled'
        ||getenv('OFFICE_TEST_AI_MARKET_IMPACT_ENABLED')!=='enabled'||getenv('OFFICE_TEST_AI_MARKET_IMPACT_PRIVACY_VERIFIED')!=='enabled'
        ||($payload['kind']??null)!=='market_impact'||($payload['context_share_confirmed']??null)!==true) {
      throw new \RuntimeException('AI market impact request denied.');
    }
    $result=self::send($payload);
    $source=$result['source']??null;
    if(!is_array($source)||($source['source_sha256']??null)!==($payload['source_sha256']??null)
        ||($source['context_sha256']??null)!==($payload['context_sha256']??null)
        ||($result['marketImpact']['human_review_required']??null)!==true) throw new \RuntimeException('AI market impact revision not confirmed.');
    return $result;
  }

  /** CLI-only fixed public week scan; no internal records or arbitrary search input. */
  public static function researchMarketWeek(string $week): array {
    require_once __DIR__.'/OfficeMarketMonitor.php';
    require_once __DIR__.'/OfficeMarketWeeklyResearch.php';
    if(PHP_SAPI!=='cli'||!OfficeMarketMonitor::enabled()||getenv('OFFICE_TEST_MARKET_MONITOR_JOB_ENABLED')!=='enabled'
        ||!OfficeMarketWeeklyResearch::enabled())throw new \RuntimeException('AI market week request denied.');
    $date=OfficeMarketMonitor::selectedWeek($week,new \DateTimeImmutable('now'));
    if($date->format('Y-m-d')!==$week)throw new \RuntimeException('Market week denied.');
    $result=self::send(['kind'=>'market_week_research','week_end'=>$week,'public_scope_confirmed'=>true]);
    if(($result['source']['week_end']??null)!==$week||!is_array($result['marketWeekResearch']??null))
        throw new \RuntimeException('Market research week not confirmed.');
    return OfficeMarketWeeklyResearch::validate($result['marketWeekResearch'],$date);
  }

  /** Signed intentionally incomplete request. Known validation rejection proves route/flags,
   * not provider compatibility. No search, budget reservation, or public/operational write.
   */
  public static function checkMarketWeekRoute():string {
    require_once __DIR__.'/OfficeMarketMonitor.php';
    require_once __DIR__.'/OfficeMarketWeeklyResearch.php';
    if(PHP_SAPI!=='cli'||!OfficeMarketMonitor::enabled()||getenv('OFFICE_TEST_MARKET_MONITOR_JOB_ENABLED')!=='enabled'
        ||!OfficeMarketWeeklyResearch::enabled())return 'LOCAL_DISABLED';
    try{
      $result=self::send(['kind'=>'market_week_research'],true);
      return $result['market_route_status'];
    }catch(\Throwable){return 'UNAVAILABLE';}
  }

  private static function send(array $payload,bool $marketProbe=false): array {
    if (!function_exists('curl_init')) throw new \RuntimeException('AI is nog niet geconfigureerd.');
    if (getenv('OFFICE_TEST_AI_PROPOSALS_ENABLED')!=='enabled' || (isset($payload['projectId']) && (getenv('OFFICE_TEST_AI_KNOWLEDGE_ENABLED')!=='enabled' || getenv('OFFICE_TEST_AI_KNOWLEDGE_SCHEMA_VERIFIED')!=='enabled'))) throw new \RuntimeException('AI disabled.');
    $secret=getenv('OFFICE_INTEGRATION_SHARED_SECRET');
    if (!is_string($secret) || strlen($secret)<24) throw new \RuntimeException('AI-koppeling ontbreekt.');
    $path='/v1/agent/propose'; $body=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    if (strlen($body)>32768) throw new \RuntimeException('AI request too large.');
    $bytes=random_bytes(16); $bytes[6]=chr((ord($bytes[6])&15)|64); $bytes[8]=chr((ord($bytes[8])&63)|128);
    $uuid=vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($bytes),4)); $timestamp=(string)time();
    $signature=hash_hmac('sha256',implode("\n",['POST',$path,hash('sha256',$body),$timestamp,$uuid]),$secret);
    $curl=curl_init('https://brebo-integration-api.john-boon.workers.dev'.$path);
    $response='';
    curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>30,CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json','X-BREBO-Request-Id: '.$uuid,'X-BREBO-Timestamp: '.$timestamp,'X-BREBO-Signature: v1='.$signature],CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use (&$response): int { if (strlen($response)+strlen($chunk)>65536) return 0; $response.=$chunk; return strlen($chunk); }]);
    $ok=curl_exec($curl); $code=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE); curl_close($curl);
    if($marketProbe){
      if($ok===false)return ['market_route_status'=>'UNAVAILABLE'];
      $probe=json_decode($response,true,32);
      if(!is_array($probe)||($probe['request_id']??null)!==$uuid||($probe['status']??null)!=='error')
        return ['market_route_status'=>'UNCONFIRMED'];
      $error=$probe['error']??null;
      if($code===400&&is_array($error)&&($error['code']??null)==='invalid_request'
          &&($error['message']??null)==='Invalid weekly market research request.')
        return ['market_route_status'=>'READY'];
      if($code===404)return ['market_route_status'=>'DISABLED_OR_MISSING'];
      if($code===401||$code===403)return ['market_route_status'=>'AUTH_REJECTED'];
      return ['market_route_status'=>'UNCONFIRMED'];
    }
    if ($ok===false || $code!==200) throw new \RuntimeException('AI-verzoek niet bevestigd.');
    $result=json_decode($response,true,32,JSON_THROW_ON_ERROR);
    if (!is_array($result) || ($result['status']??'')!=='ok') throw new \RuntimeException('Ongeldig AI-antwoord.');
    if (($result['request_id']??null)!==$uuid || ($result['proposal']['humanReviewRequired']??null)!==true || !is_string($result['proposal']['text']??null) || ($result['proposal']['suggestedTools']??null)!==[]) throw new \RuntimeException('Invalid AI proposal.');
    return $result['proposal'];
  }
}
