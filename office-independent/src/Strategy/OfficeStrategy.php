<?php
declare(strict_types=1);

namespace Brebo\Office\Strategy;

use PDO;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Brebo\Office\Finance\OfficeFinanceAccess;
use Brebo\Office\Finance\Center\InvestmentPreview;
use Brebo\Office\Finance\Center\InvestmentVariance;
use Brebo\Office\Marketing\OfficeMarketingAccess;
use Brebo\Office\Marketing\OfficeMarketingAvailability;
use Brebo\Office\Marketing\OfficeMarketingContentStore;

require_once dirname(__DIR__).'/Finance/OfficeFinanceAccess.php';
require_once dirname(__DIR__).'/Finance/Center/InvestmentPreview.php';
require_once dirname(__DIR__).'/Marketing/OfficeMarketingAccess.php';
require_once dirname(__DIR__).'/Marketing/OfficeMarketingAvailability.php';
require_once dirname(__DIR__).'/Marketing/OfficeMarketingContentDraft.php';
require_once dirname(__DIR__).'/Marketing/OfficeMarketingContentStore.php';

/** Private decisions and planning metadata; marketing and financial transactions remain in their own ledgers. */
final class OfficeStrategy
{
    public const KINDS=[
        'business'=>'Ondernemingsplan','annual'=>'Bedrijfsjaarplan',
        'marketing'=>'Marketingjaarplan (bronverwijzing)','investment_year'=>'Investeringsjaarplan',
        'investment'=>'Investeringsdossier','personnel'=>'Personeelsjaarplan','finance'=>'Financieel jaarplan',
    ];
    public const STATES=['draft'=>'Concept','review'=>'Ter beoordeling','approved'=>'Goedgekeurd','rejected'=>'Afgewezen','deferred'=>'Uitgesteld'];
    public const COLUMNS=['dossier_id','revision','kind','plan_year','actor_id','author_id','state','action','payload_json','payload_hash','marketing_id','marketing_revision','marketing_hash','publication_json','publication_hash','decision_note','created_at'];
    public function __construct(private readonly PDO $db) {}

    public static function enabled(): bool
    {
        return getenv('OFFICE_BASE_PATH')==='/office-test' && getenv('OFFICE_TEST_STRATEGY_ENABLED')==='enabled'
            && getenv('OFFICE_TEST_STRATEGY_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_CRM_SESSION_MODE')==='enabled';
    }
    public static function ready(PDO $db): bool
    {
        try {$db->query('SELECT '.implode(',',self::COLUMNS).' FROM office_strategy_revisions WHERE 1=0');return true;}
        catch(\Throwable){return false;}
    }
    public function allows(string $actor,string $action='read'): bool
    {
        if(!preg_match('/^[1-9][0-9]{0,18}$/D',$actor)||!in_array($action,['read','edit','review','publish'],true))return false;
        try{
            $q=$this->db->prepare("SELECT COUNT(DISTINCT p.permission) FROM office_module_permissions p JOIN office_operator_accounts a ON a.id=p.operator_id AND a.active=1 WHERE p.operator_id=? AND p.module='strategy' AND p.permission IN ('read',?)");
            $q->execute([$actor,$action]);return (int)$q->fetchColumn()===($action==='read'?1:2);
        }catch(\Throwable){return false;}
    }
    private function requireAccess(string $actor,string $action,string $kind): void
    {
        if(!$this->allows($actor,$action))throw new DomainException('Geen Directie & Strategie-recht.');
        if(in_array($kind,['investment','investment_year','finance'],true)){
            $a=new OfficeFinanceAccess($this->db,$actor);
            if(!$a->allows('read')||($action!=='read'&&!$a->allows('draft_edit')))throw new DomainException('Finance-recht vereist voor dit dossier.');
        }
    }
    public function can(string $actor,string $action,string $kind): bool
    {
        try{$this->requireAccess($actor,$action,$kind);return true;}catch(\Throwable){return false;}
    }
    private static function validId(string $id): bool{return preg_match('/^[a-f0-9]{32}$/D',$id)===1;}
    private static function text(mixed $v,int $limit,bool $required=false): string
    {
        if(!is_string($v)||!preg_match('//u',$v)||strlen($v)>$limit||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$v)||($required&&trim($v)===''))throw new InvalidArgumentException('Ongeldige of te lange tekst.');
        return trim($v);
    }
    public static function day(string $v): string
    {
        if(!preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$v))throw new InvalidArgumentException('Gebruik een echte kalenderdatum (JJJJ-MM-DD).');
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v,new \DateTimeZone('Europe/Amsterdam'));
        if(!$d||$d->format('Y-m-d')!==$v)throw new InvalidArgumentException('Ongeldige kalenderdatum.');
        return $v;
    }
    public static function today(): string{return (new \DateTimeImmutable('now',new \DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');}
    private static function json(array $v): string{return json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
    private static function label(string $label): string
    {
        // Deliberately separate staff copy; no numbers, currency signs, percentages,
        // URLs or HTML. Semantic confidentiality still needs the explicit publisher.
        if(strlen($label)>160||!preg_match('/^[\p{L}][\p{L}\p{M} \-’]{1,119}$/uD',$label))throw new InvalidArgumentException('Medewerkerstekst: alleen letters, spaties en koppeltekens; geen cijfers of financiële informatie.');
        return $label;
    }
    public static function milestones(string $text,int $year,string $today): array
    {
        self::day($today);$rows=[];
        if(trim($text)==='')return [];
        foreach(preg_split('/\R/',trim($text))?:[] as $line){
            $parts=array_map('trim',explode('|',$line));
            if(count($parts)!==8||count($rows)>=60)throw new InvalidArgumentException('Gebruik maximaal zestig mijlpalen: tekst | start | deadline | gestart | verwacht | gereed | bewijs | vrijgave ja/nee.');
            [$label,$start,$end,$actualStart,$expected,$done,$evidence,$release]=$parts;
            self::label($label);self::day($start);self::day($end);
            if(substr($start,0,4)!==(string)$year||$end<$start||substr($end,0,4)!==(string)$year)throw new InvalidArgumentException('Geplande mijlpaal ligt niet binnen het planjaar.');
            foreach([$actualStart,$expected,$done] as $d)if($d!=='')self::day($d);
            if(($actualStart!==''&&$actualStart>$today)||($done!==''&&($actualStart===''||$done<$actualStart||$done>$today))
                ||($expected!==''&&$actualStart!==''&&$expected<$actualStart))throw new InvalidArgumentException('Controleer werkelijke en verwachte datums.');
            if(($actualStart!==''||$expected!==''||$done!=='')&&trim($evidence)==='')throw new InvalidArgumentException('Werkelijke en verwachte datums vereisen een private bronverwijzing.');
            self::text($evidence,500);
            if(!in_array($release,['ja','nee'],true))throw new InvalidArgumentException('Kies ja of nee voor vrijgave.');
            $rows[]=['label'=>$label,'start'=>$start,'end'=>$end,'actual_start'=>$actualStart,'expected'=>$expected,'done'=>$done,'evidence'=>$evidence,'release'=>$release==='ja'];
        }
        return $rows;
    }
    public static function normalize(array $input,string $today): array
    {
        $kind=$input['kind']??null;$year=$input['year']??null;
        if(!is_string($kind)||!isset(self::KINDS[$kind])||!is_scalar($year)||!preg_match('/^20[0-9]{2}$/D',(string)$year))throw new InvalidArgumentException('Kies soort plan en jaar.');
        $p=['kind'=>$kind,'year'=>(int)$year,'title'=>self::text($input['title']??'',160,true),
            'owner'=>self::text($input['owner']??'',160,true),'goal'=>self::text($input['goal']??'',12000,true),
            'assumptions'=>self::text($input['assumptions']??'',4000),'milestone_text'=>self::text($input['milestone_text']??'',48000),
            'marketing_id'=>self::text($input['marketing_id']??'',32),'parent_id'=>self::text($input['parent_id']??'',32),
            'start_month'=>'','cash_flows'=>''];
        foreach(['marketing_id','parent_id'] as $k)if($p[$k]!==''&&!self::validId($p[$k]))throw new InvalidArgumentException('Ongeldige dossierverwijzing.');
        if($kind==='marketing'&&$p['marketing_id']==='')throw new InvalidArgumentException('Koppel het bestaande Marketingjaarplan.');
        if($kind==='investment'){
            $p['start_month']=self::text($input['start_month']??'',7,true);
            $p['cash_flows']=self::text($input['cash_flows']??'',24000,true);
            if(substr($p['start_month'],0,4)!==(string)$p['year'])throw new InvalidArgumentException('De prognose begint in het gekozen planjaar.');
            InvestmentPreview::calculate($p['start_month'],$p['cash_flows']);
        }elseif($p['parent_id']!=='')throw new InvalidArgumentException('Alleen investeringsdossiers krijgen een investeringsjaarplan als ouder.');
        self::milestones($p['milestone_text'],$p['year'],$today);
        return $p;
    }
    private function raw(string $id): ?array
    {
        if(!self::validId($id))throw new InvalidArgumentException('Ongeldig dossier.');
        $q=$this->db->prepare('SELECT * FROM office_strategy_revisions WHERE dossier_id=? ORDER BY revision DESC LIMIT 1');$q->execute([$id]);$r=$q->fetch(PDO::FETCH_ASSOC);
        return $r?:null;
    }
    private function decode(array $r): array
    {
        if(!hash_equals($r['payload_hash'],hash('sha256',$r['payload_json'])))throw new RuntimeException('Strategiedossier-integriteit.');
        $r['payload']=json_decode($r['payload_json'],true,32,JSON_THROW_ON_ERROR);$r['revision']=(int)$r['revision'];$r['plan_year']=(int)$r['plan_year'];$r['released']=($r['publication_json']??null)!==null;
        unset($r['payload_json'],$r['publication_json'],$r['publication_hash']);return $r;
    }
    public function get(string $actor,string $id): ?array
    {
        $this->requireAccess($actor,'read','business');$r=$this->raw($id);
        if($r===null)return null;$this->requireAccess($actor,'read',$r['kind']);return $this->decode($r);
    }
    public function catalogue(string $actor,int $year): array
    {
        $this->requireAccess($actor,'read','business');$finance=(new OfficeFinanceAccess($this->db,$actor))->allows('read');
        $q=$this->db->prepare("SELECT r.dossier_id,r.revision,r.kind,r.plan_year,r.state,r.payload_json,r.payload_hash FROM office_strategy_revisions r WHERE r.plan_year=? AND NOT EXISTS (SELECT 1 FROM office_strategy_revisions n WHERE n.dossier_id=r.dossier_id AND n.revision>r.revision)".($finance?'':" AND r.kind NOT IN ('investment','investment_year','finance')")." ORDER BY r.kind,r.created_at DESC LIMIT 200");
        $q->execute([$year]);return array_map(fn($r)=>$this->decode($r),$q->fetchAll(PDO::FETCH_ASSOC));
    }
    public function history(string $actor,string $id): array
    {
        if(!$this->get($actor,$id))return [];
        $q=$this->db->prepare('SELECT revision,actor_id,state,action,decision_note,created_at FROM office_strategy_revisions WHERE dossier_id=? ORDER BY revision DESC LIMIT 100');$q->execute([$id]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public function baseline(string $actor,string $id): ?array
    {
        if(!$this->get($actor,$id))return null;
        $q=$this->db->prepare("SELECT * FROM office_strategy_revisions WHERE dossier_id=? AND action='approve' ORDER BY revision LIMIT 1");$q->execute([$id]);$r=$q->fetch(PDO::FETCH_ASSOC);return $r?$this->decode($r):null;
    }
    public function marketingPlans(string $actor): array
    {
        if(!OfficeMarketingAvailability::contentStorageReady($this->db))return [];
        $access=new OfficeMarketingAccess($this->db);if(!$access->allows($actor,'read'))return [];
        return (new OfficeMarketingContentStore($this->db,$access->allows(...)))->catalogue($actor,'plan')['items'];
    }
    private function marketing(string $actor,string $id,int $year): array
    {
        if($id==='')return [null,null,null];
        $a=new OfficeMarketingAccess($this->db);
        if(!OfficeMarketingAvailability::contentStorageReady($this->db))throw new DomainException('Marketingopslag niet beschikbaar.');
        $r=(new OfficeMarketingContentStore($this->db,$a->allows(...)))->read($actor,$id);
        if(!$r||$r['draft']['content_type']!=='annual_plan'||(int)$r['draft']['plan_year']!==$year||$r['state']==='archived')throw new DomainException('Kies een toegankelijk jaarplan uit hetzelfde jaar.');
        return [$id,$r['revision'],$r['content_hash']];
    }
    private function sourceCurrent(array $r,bool $approved=false): bool
    {
        if($r['marketing_id']===null)return true;
        try{
            $q=$this->db->prepare('SELECT revision,content_hash,state FROM office_marketing_content_revisions WHERE content_id=? ORDER BY revision DESC LIMIT 1');$q->execute([$r['marketing_id']]);$m=$q->fetch(PDO::FETCH_ASSOC);
            return $m&&(int)$m['revision']===(int)$r['marketing_revision']&&hash_equals($m['content_hash'],$r['marketing_hash'])&&$m['state']!=='archived'&&(!$approved||$m['state']==='approved');
        }catch(\Throwable){return false;}
    }
    public function sourceIsCurrent(array $r): bool{return $this->sourceCurrent($r);}
    public function save(string $actor,string $id,int $expected,array $input,string $today): array
    {
        $p=self::normalize($input,$today);
        return $this->write($actor,$id,$expected,'save',$p,'',$today);
    }
    public function transition(string $actor,string $id,int $expected,string $action,string $reason,string $today): array
    {
        if(!in_array($action,['submit','approve','return','reject','defer','release','withdraw'],true))throw new InvalidArgumentException('Onbekende actie.');
        return $this->write($actor,$id,$expected,$action,null,self::text($reason,1000,in_array($action,['approve','return','reject','defer','release','withdraw'],true)),$today);
    }
    private function write(string $actor,string $id,int $expected,string $action,?array $p,string $note,string $today): array
    {
        if(!self::validId($id)||$expected<0||$expected>=4294967295)throw new InvalidArgumentException('Ongeldige revisie.');
        $this->requireAccess($actor,'read','business');
        $this->db->beginTransaction();
        try{
            $raw=$this->raw($id);$old=$raw?$this->decode($raw):null;
            if(($old['revision']??0)!==$expected)throw new DomainException('Dossier gewijzigd; open de laatste revisie opnieuw.');
            if(!$old&&$action!=='save')throw new DomainException('Dossier ontbreekt.');
            $kind=$old['kind']??$p['kind'];
            $permission=match($action){'approve','return','reject','defer'=>'review','release','withdraw'=>'publish',default=>'edit'};
            $this->requireAccess($actor,$permission,$kind);
            $state=$old['state']??'draft';$author=$old['author_id']??$actor;$public=null;
            if($action==='save'){
                if($state==='review'||($old&&($p['kind']!==$kind||$p['year']!==$old['plan_year'])))throw new DomainException('Soort en jaar zijn vast; dossier in beoordeling is geblokkeerd.');
                if($p['parent_id']!==''){
                    $parent=$this->get($actor,$p['parent_id']);
                    if(!$parent||$parent['kind']!=='investment_year'||$parent['plan_year']!==$p['year']||$parent['dossier_id']===$id)throw new DomainException('Kies een bestaand investeringsjaarplan uit hetzelfde jaar.');
                }
                [$mid,$mr,$mh]=$this->marketing($actor,$p['marketing_id'],$p['year']);
                $state='draft';$author=$actor;
            }else{
                $p=$old['payload'];[$mid,$mr,$mh]=[$old['marketing_id'],$old['marketing_revision'],$old['marketing_hash']];
                if(in_array($action,['submit','approve','release'],true)){
                    if(!$this->sourceCurrent($old,$action==='release'))throw new DomainException('De gekoppelde marketingrevisie is gewijzigd of nog niet goedgekeurd.');
                    if($mid!==null)$this->marketing($actor,$mid,$p['year']);
                }
                if(in_array($action,['approve','return','reject','defer'],true)&&hash_equals($author,$actor))throw new DomainException('Vierogen: eigen dossier niet beoordelen.');
                $state=match($action){
                    'submit'=>$state==='draft'?'review':null,
                    'approve'=>$state==='review'?'approved':null,
                    'return'=>$state==='review'?'draft':null,
                    'reject'=>$state==='review'?'rejected':null,
                    'defer'=>$state==='review'?'deferred':null,
                    'release','withdraw'=>$state==='approved'?'approved':null,
                };
                if($state===null)throw new DomainException('Ongeldige statusovergang.');
                if($action==='release'){
                    if($raw['publication_json']!==null)throw new DomainException('Deze revisie is al vrijgegeven.');
                    $public=[];
                    foreach(self::milestones($p['milestone_text'],$p['year'],$today) as $m)if($m['release']){
                        $public[]=array_intersect_key($m,array_flip(['label','start','end','actual_start','expected','done']));
                    }
                    if(!$public)throw new DomainException('Geen expliciet vrij te geven mijlpalen.');
                }
                if($action==='withdraw'&&$raw['publication_json']===null)throw new DomainException('Geen actieve vrijgave.');
            }
            $json=self::json($p);$pub=$public===null?null:self::json($public);
            $q=$this->db->prepare('INSERT INTO office_strategy_revisions (dossier_id,revision,kind,plan_year,actor_id,author_id,state,action,payload_json,payload_hash,marketing_id,marketing_revision,marketing_hash,publication_json,publication_hash,decision_note) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$id,$expected+1,$kind,$p['year'],$actor,$author,$state,$action,$json,hash('sha256',$json),$mid,$mr,$mh,$pub,$pub===null?null:hash('sha256',$pub),$note]);
            $result=$this->get($actor,$id);$this->db->commit();return $result;
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    /** The wallboard never reads private dossier payload, names, notes or finance. */
    public function publicTimeline(string $actor,int $year,string $today): array
    {
        self::day($today);
        $q=$this->db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1');$q->execute([$actor]);
        if(!$q->fetchColumn())throw new DomainException('Aanmelden vereist.');
        if(!self::enabled()||!self::ready($this->db))return ['available'=>false,'year'=>$year,'today'=>$today,'rows'=>[]];
        $q=$this->db->prepare("SELECT r.marketing_id,r.marketing_revision,r.marketing_hash,r.publication_json,r.publication_hash FROM office_strategy_revisions r WHERE r.plan_year=? AND r.state='approved' AND r.action='release' AND r.publication_json IS NOT NULL AND NOT EXISTS (SELECT 1 FROM office_strategy_revisions n WHERE n.dossier_id=r.dossier_id AND n.revision>r.revision) ORDER BY r.dossier_id LIMIT 201");
        $q->execute([$year]);$rows=[];$records=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach(array_slice($records,0,200) as $r){
            if(!$this->sourceCurrent($r,true))continue;
            if(!hash_equals($r['publication_hash'],hash('sha256',$r['publication_json'])))continue;
            try{
                $items=json_decode($r['publication_json'],true,12,JSON_THROW_ON_ERROR);
                foreach($items as $item){
                    $m=self::publicRow($item,$year,$today);if($m!==null)$rows[]=$m;
                }
            }catch(\Throwable){continue;}
        }
        usort($rows,static fn($a,$b)=>[$a['start'],$a['label']]<=>[$b['start'],$b['label']]);
        return ['available'=>true,'year'=>$year,'today'=>$today,'rows'=>array_slice($rows,0,120),'limited'=>count($records)>200||count($rows)>120];
    }
    private static function publicRow(array $m,int $year,string $today): ?array
    {
        $keys=['label','start','end','actual_start','expected','done'];
        if(array_keys($m)!==$keys)return null;
        foreach($keys as $k)if(!is_string($m[$k]))return null;
        self::label($m['label']);
        // Re-use date validation; dummy evidence is never read or emitted.
        self::milestones(implode('|',array_values($m)).'|Vrijgegeven|ja',$year,$today);
        $status=$m['done']!==''?'afgerond':(($today>$m['end']||($m['expected']!==''&&$m['expected']>$m['end']))?'vertraagd':($m['actual_start']!==''?($m['expected']!==''?($m['expected']>=$today?'op schema':'aandacht nodig'):'in uitvoering'):($today>$m['start']?'aandacht nodig':'gepland')));
        $months=[];
        for($i=1;$i<=12;$i++){
            $first=sprintf('%04d-%02d-01',$year,$i);$last=(new \DateTimeImmutable($first))->format('Y-m-t');
            $months[]=($m['start']<=$last&&$m['end']>=$first)?'planned':'empty';
        }
        return $m+['status'=>$status,'months'=>$months];
    }
}
