<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

/** Company-wide public-source evidence, not an instruction or an approved knowledge rule. */
final class OfficeMarketMonitor
{
    public const ROUTE = '/office-test/beheer/marktmonitor';
    public const MIGRATION = 'market-monitor-evidence-20261214-v1';

    /** Exact, reviewed source URLs. Do not fetch arbitrary URLs from a publication or user input. */
    public const SOURCES = [
        'cbs-bouw' => ['CBS', 'Bouwen en wonen', 'https://www.cbs.nl/nl-nl/rss-feeds/bouwen-en-wonen', 'https://www.cbs.nl/nl-nl/rss-feeds', 'www.cbs.nl'],
        'cbs-prijzen' => ['CBS', 'Prijzen', 'https://www.cbs.nl/nl-nl/rss-feeds/prijzen', 'https://www.cbs.nl/nl-nl/rss-feeds', 'www.cbs.nl'],
        'cbs-arbeid' => ['CBS', 'Arbeid en inkomen', 'https://www.cbs.nl/nl-nl/rss-feeds/arbeid-en-inkomen', 'https://www.cbs.nl/nl-nl/rss-feeds', 'www.cbs.nl'],
        'iplo' => ['IPLO', 'Regelgeving en leefomgeving', 'https://iplo.nl/nieuws/?rss=true', 'https://iplo.nl/actueel/abonneren/', 'iplo.nl'],
        'rvo' => ['RVO', 'Subsidies en verduurzaming', 'https://www.rvo.nl/api/v1/opendata/articles', 'https://data.overheid.nl/dataset/nieuwsberichten-rvo-nl', 'www.rvo.nl'],
        'koop' => ['KOOP', 'Officiële bekendmakingen', null, 'https://data.overheid.nl/dataset/officiele-bekendmakingen', 'www.officielebekendmakingen.nl'],
        'eib' => ['EIB', 'Bouwmarkt en onderzoek', null, 'https://www.eib.nl/', 'www.eib.nl'],
        'branche' => ['Bouwend Nederland', 'Brancheontwikkelingen', null, 'https://www.bouwendnederland.nl/', 'www.bouwendnederland.nl'],
    ];

    public function __construct(private readonly PDO $db) {}

    public static function enabled(): bool
    {
        return getenv('OFFICE_BASE_PATH') === '/office-test'
            && getenv('OFFICE_TEST_MARKET_MONITOR_ENABLED') === 'enabled'
            && getenv('OFFICE_TEST_MARKET_MONITOR_SCHEMA_VERIFIED') === 'enabled';
    }

    /** Explicit native module grants: read is required for every interactive operation.
     * Operational market apply is intentionally not an allowed permission, even for an old grant.
     */
    public function allows(string $actor, string $permission = 'read'): bool
    {
        if (!self::enabled() || !preg_match('/^[1-9][0-9]{0,18}$/D', $actor)
            || !in_array($permission, ['read', 'import', 'index_create', 'index_review', 'assessment_create', 'assessment_review', 'report_create', 'impact_create', 'impact_review', 'impact_finance_create', 'impact_finance_review', 'manual_source_create'], true)) return false;
        $q = $this->db->prepare("SELECT COUNT(DISTINCT p.permission) FROM office_module_permissions p
            JOIN office_operator_accounts a ON a.id=p.operator_id AND a.active=1
            WHERE p.operator_id=? AND p.module='market_monitor' AND p.permission IN ('read', ?)");
        $q->execute([$actor, $permission]);
        return (int)$q->fetchColumn() === ($permission === 'read' ? 1 : 2);
    }

    public static function csrf(string $session, string $secret): string
    {
        if (strlen($secret) < 32 || $session === '') throw new RuntimeException('MARKET_CSRF_UNAVAILABLE');
        return hash_hmac('sha256', 'office-market-import-v1:'.$session, $secret);
    }

    public function ready(): bool
    {
        try {
            if (!self::enabled() || !in_array($this->db->query('SELECT DATABASE()')->fetchColumn(),
                ['brebo_office_test', 'u213420663_office_test'], true)) return false;
            require_once __DIR__.'/OfficeMarketMonitorSchema.php';
            return OfficeMarketMonitorSchema::registered($this->db);
        } catch (\Throwable) { return false; }
    }

    /** Last completed Monday 08:00, Amsterdam wall time; supports DST. */
    public static function weekEnd(DateTimeImmutable $now): DateTimeImmutable
    {
        $local = $now->setTimezone(new DateTimeZone('Europe/Amsterdam'));
        $end = $local->modify('monday this week')->setTime(8, 0);
        return $end > $local ? $end->modify('-7 days') : $end;
    }

    public static function selectedWeek(string $date, DateTimeImmutable $now): DateTimeImmutable
    {
        $latest = self::weekEnd($now);
        if ($date === '') return $latest;
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Europe/Amsterdam'));
        if (!$end || $end->format('Y-m-d') !== $date || $end->format('N') !== '1') {
            throw new \InvalidArgumentException('Ongeldige week.');
        }
        $end = $end->setTime(8, 0);
        if ($end > $latest || $end < $latest->modify('-5 years')) throw new \InvalidArgumentException('Ongeldige week.');
        return $end;
    }

    private static function utc(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** No external URLs, redirects, cookies or credentials; bounded response and timeout. */
    public static function fetch(string $source): string
    {
        $url = self::SOURCES[$source][2] ?? null;
        if ($url === null || !function_exists('curl_init')) throw new RuntimeException('SOURCE_NOT_AVAILABLE');
        $body = '';
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8,
            CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => [$source==='rvo'?'Accept: application/json':'Accept: application/rss+xml, application/xml, text/xml'],
            CURLOPT_USERAGENT => 'CompanyControl-MarketMonitor/1.0',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body)+strlen($chunk) > 1048576) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        try {
            $ok = curl_exec($curl);
            if ($ok === false || (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200 || $body === '') {
                throw new RuntimeException('SOURCE_HTTP_FAILED');
            }
            return $body;
        } finally { curl_close($curl); }
    }

    /** Parsed feed data is untrusted. Persist only bounded headline/date/link evidence. */
    public static function parse(string $source, string $body, DateTimeImmutable $now): array
    {
        if (!isset(self::SOURCES[$source]) || self::SOURCES[$source][2] === null
            || strlen($body) > 1048576 || preg_match('/<!\s*(DOCTYPE|ENTITY)/i', $body)) {
            throw new RuntimeException('SOURCE_XML_REJECTED');
        }
        if ($source==='rvo') return self::parseRvo($body,$now);
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
            if ($xml === false || $xml->getName() !== 'rss' || count($xml->channel) !== 1) {
                throw new RuntimeException('SOURCE_XML_INVALID');
            }
            $rows = [];
            $invalid = 0;
            $items = $xml->channel->item;
            if (count($items) > 500) throw new RuntimeException('SOURCE_ITEM_LIMIT');
            foreach ($items as $item) {
                $title = trim((string)$item->title);
                $url = trim((string)$item->link);
                $rawDate = trim((string)$item->pubDate);
                $parts = parse_url($url);
                if ($title === '' || strlen($title) > 1000 || preg_match('//u', $title) !== 1
                    || preg_match('/[\x00-\x1f\x7f]/', $title)
                    || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
                    || !is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
                    || ($parts['host'] ?? '') !== self::SOURCES[$source][4]
                    || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
                    || empty($parts['path']) || $rawDate === '' || strlen($rawDate) > 100) {
                    $invalid++; continue;
                }
                // RSS dates must be explicit, not relative expressions such as "today".
                $date = DateTimeImmutable::createFromFormat(DATE_RSS, $rawDate);
                $errors = DateTimeImmutable::getLastErrors();
                if (!$date || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))
                    || $date > $now) { $invalid++; continue; }
                $url = explode('#', $url, 2)[0];
                $published = self::utc($date);
                $publisher = self::SOURCES[$source][0];
                $hash = hash('sha256', json_encode([$publisher, $url, $title, $published], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                $rows[$hash] = ['publisher'=>$publisher, 'url'=>$url, 'title'=>$title, 'published'=>$published, 'changed'=>null, 'hash'=>$hash];
            }
            if (count($items) > 0 && $rows === []) throw new RuntimeException('SOURCE_NO_VALID_ITEMS');
            return ['rows'=>array_values($rows), 'invalid'=>$invalid];
        } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
    }

    /** RVO's created and changed fields are source timestamps, not verified legal publication or commencement dates. */
    private static function parseRvo(string $body,DateTimeImmutable $now): array
    {
        $items=json_decode($body,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($items)||!array_is_list($items)||count($items)>500)throw new RuntimeException('SOURCE_JSON_INVALID');
        $date=static function(mixed $value)use($now):?DateTimeImmutable{
            if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D',$value))return null;
            $result=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP',$value);$errors=DateTimeImmutable::getLastErrors();
            return $result&&($errors===false||(!$errors['warning_count']&&!$errors['error_count']))&&$result<=$now?$result:null;
        };
        $rows=[];$invalid=0;
        foreach($items as $item){
            if(!is_array($item)||($item['type']??null)!=='article'||!is_string($item['title']??null)||!is_string($item['url']??null)){
                $invalid++;continue;
            }
            $title=trim($item['title']);$path=$item['url'];$created=$date($item['created']??null);$changed=$date($item['changed']??null);
            if($title===''||strlen($title)>1000||preg_match('//u',$title)!==1||preg_match('/[\x00-\x1f\x7f]/',$title)
                ||!str_starts_with($path,'/nieuws/')||strlen($path)>2000||preg_match('/[\x00-\x20\x7f\\\\]/',$path)||!$created||!$changed){
                $invalid++;continue;
            }
            $url=explode('#','https://www.rvo.nl'.$path,2)[0];$published=self::utc($created);$modified=self::utc($changed);
            $hash=hash('sha256',json_encode(['RVO',$url,$title,$published,$modified],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
            $rows[$hash]=['publisher'=>'RVO','url'=>$url,'title'=>$title,'published'=>$published,'changed'=>$modified,'hash'=>$hash];
        }
        if($items!==[]&&$rows===[])throw new RuntimeException('SOURCE_NO_VALID_ITEMS');
        // The observed public endpoint returns an array; complete weekly coverage/pagination has not been verified.
        return ['rows'=>array_values($rows),'invalid'=>$invalid,'coverage_unverified'=>true];
    }

    /** No scraper, arbitrary feed, or external fetch. Date-only publications are explicitly marked manual. */
    public const MANUAL_HOSTS=[
        'koop'=>['zoek.officielebekendmakingen.nl'],
        'eib'=>['www.eib.nl','eib.nl'],
        'branche'=>['www.bouwendnederland.nl','bouwendnederland.nl'],
    ];
    public static function manualEvidence(string $source,array $input,DateTimeImmutable $now):array
    {
        if(!isset(self::MANUAL_HOSTS[$source])||self::SOURCES[$source][2]!==null)throw new \InvalidArgumentException('Geen handmatige bron.');
        $title=$input['title']??null;$url=$input['url']??null;$date=$input['date']??null;
        if(!is_string($title)||trim($title)===''||strlen($title)>1000||preg_match('//u',$title)!==1||preg_match('/[\x00-\x1f\x7f]/',$title)
            ||!is_string($url)||strlen($url)>2048||preg_match('/[\x00-\x20\x7f\\\\]/',$url)
            ||!is_string($date)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date))throw new \InvalidArgumentException('Ongeldige brongegevens.');
        $parts=parse_url($url);
        if(!is_array($parts)||($parts['scheme']??'')!=='https'||!in_array($parts['host']??'',self::MANUAL_HOSTS[$source],true)
            ||isset($parts['user'])||isset($parts['pass'])||isset($parts['port'])||isset($parts['query'])||empty($parts['path'])||$parts['path']==='/')
            throw new \InvalidArgumentException('Gebruik de directe HTTPS-publicatielink van deze uitgever.');
        if($source==='koop'&&!preg_match('~^/(?:stb|stcrt|trb|gmb|prb|wsb|bgr)-[0-9]{4}-[0-9]+(?:\\.html)?$~D',$parts['path']))
            throw new \InvalidArgumentException('Gebruik een concrete officiële bekendmaking.');
        if($source==='branche'&&!str_starts_with($parts['path'],'/nieuws/'))
            throw new \InvalidArgumentException('Gebruik een concrete branchepublicatie.');
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('UTC'));
        $errors=DateTimeImmutable::getLastErrors();
        if(!$parsed||$parsed->format('Y-m-d')!==$date||($errors!==false&&($errors['warning_count']||$errors['error_count']))
            ||$date>$now->setTimezone(new DateTimeZone('Europe/Amsterdam'))->format('Y-m-d'))
            throw new \InvalidArgumentException('Ongeldige publicatiedatum.');
        $url='https://'.$parts['host'].$parts['path'];$title=trim($title);$publisher=self::SOURCES[$source][0];
        $hash=hash('sha256',json_encode(['manual-date-v1',$publisher,$url,$title,$date],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        // Midnight is a date-only storage representation, never displayed as a claimed publication time.
        return ['publisher'=>$publisher,'url'=>$url,'title'=>$title,'published'=>$date.' 00:00:00','changed'=>null,'hash'=>$hash];
    }
    public function registerManual(string $actor,string $source,array $input,DateTimeImmutable $now):array
    {
        if(!$this->ready()||!$this->allows($actor,'manual_source_create'))throw new \DomainException('MARKET_MANUAL_SOURCE_DENIED');
        $row=self::manualEvidence($source,$input,$now);
        if($this->db->inTransaction())throw new RuntimeException('MARKET_OUTER_TRANSACTION');
        if((int)$this->db->query("SELECT GET_LOCK('office_market_monitor_import',0)")->fetchColumn()!==1)throw new RuntimeException('MARKET_IMPORT_BUSY');
        try{
            if(!$this->allows($actor,'manual_source_create'))throw new \DomainException('MARKET_MANUAL_SOURCE_DENIED');
            $q=$this->db->prepare('SELECT id FROM office_market_publications WHERE content_sha256=?');$q->execute([$row['hash']]);$existing=$q->fetchColumn();
            if($existing!==false)return ['publication_id'=>(int)$existing,'inserted'=>0];
            $result=$this->persistImport($source,$actor,self::utc($now),null,[$row],0,'manual','Handmatige datumregistratie; niet automatisch opgehaald');
            $q->execute([$row['hash']]);$id=$q->fetchColumn();
            if($id===false)throw new RuntimeException('MARKET_MANUAL_SOURCE_NOT_SAVED');
            return ['publication_id'=>(int)$id,'inserted'=>$result['inserted']];
        }finally{$this->db->query("SELECT RELEASE_LOCK('office_market_monitor_import')");}
    }

    /** Manual import uses live grants; CLI may call only the explicit test job. */
    public function importForOperator(string $actor, string $source, DateTimeImmutable $now): array
    {
        if (!$this->allows($actor, 'import')) throw new \DomainException('MARKET_IMPORT_DENIED');
        return $this->import($source, $now, $actor, self::fetch(...));
    }

    public static function scheduledActor(DateTimeImmutable $now): string
    {
        return 'scheduled:'.self::weekEnd($now)->format('Y-m-d');
    }

    private function scheduledAccess(): void
    {
        if(PHP_SAPI!=='cli'||getenv('OFFICE_TEST_MARKET_MONITOR_JOB_ENABLED')!=='enabled'||!$this->ready())
            throw new \DomainException('MARKET_JOB_DENIED');
    }

    public function scheduledImport(string $source, DateTimeImmutable $now): array
    {
        $this->scheduledAccess();
        return $this->import($source,$now,self::scheduledActor($now),self::fetch(...));
    }

    /** One bounded batch for the latest completed week; never fabricate a missed historical fetch. */
    public function runWeekly(DateTimeImmutable $now): array
    {
        return $this->runWeeklyWithTransport($now,self::fetch(...));
    }

    /** Private transport seam for isolated CI fixtures only. */
    private function runWeeklyWithTransport(DateTimeImmutable $now, callable $fetch): array
    {
        $this->scheduledAccess();
        if($this->db->inTransaction())throw new RuntimeException('MARKET_JOB_OUTER_TRANSACTION');
        if((int)$this->db->query("SELECT GET_LOCK('office_market_weekly_job',0)")->fetchColumn()!==1)
            throw new RuntimeException('MARKET_WEEKLY_JOB_BUSY');
        try{
            $actor=self::scheduledActor($now);$results=[];$incomplete=false;$failed=false;
            $prior=$this->db->prepare("SELECT status,item_count,invalid_count FROM office_market_imports
                WHERE source_code=? AND actor_id=? ORDER BY id DESC LIMIT 1");
            foreach(self::SOURCES as $code=>$source){
                if($source[2]===null){$results[$code]=['status'=>'not_configured','skipped'=>true];$incomplete=true;continue;}
                $prior->execute([$code,$actor]);$previous=$prior->fetch(PDO::FETCH_ASSOC);
                // Failed transport can be retried by a subsequent explicit service start.
                // A captured partial result is retained; use authorized manual reimport for a source refresh.
                if($previous&&in_array($previous['status'],['ok','partial'],true)){
                    $result=['status'=>$previous['status'],'inserted'=>0,'items'=>(int)$previous['item_count'],
                        'invalid'=>(int)$previous['invalid_count'],'skipped'=>true];
                }else{
                    try{$result=$this->import($code,$now,$actor,$fetch)+['skipped'=>false];}
                    catch(\Throwable){$result=['status'=>'failed','skipped'=>false];}
                }
                $results[$code]=$result;
                if($result['status']==='failed')$failed=true;
                if($result['status']!=='ok')$incomplete=true;
            }
            return ['week_end'=>self::weekEnd($now)->format('Y-m-d'),
                'status'=>$failed?'failed':($incomplete?'partial':'ok'),'sources'=>$results];
        }finally{$this->db->query("SELECT RELEASE_LOCK('office_market_weekly_job')");}
    }

    /** One source per transaction; injected transport is used by isolated tests, not HTTP inputs. */
    private function import(string $source, DateTimeImmutable $now, string $actor, callable $fetch): array
    {
        if (!$this->ready() || !isset(self::SOURCES[$source]) || self::SOURCES[$source][2] === null) {
            throw new \DomainException('MARKET_SOURCE_NOT_READY');
        }
        if ($this->db->inTransaction()) throw new RuntimeException('MARKET_OUTER_TRANSACTION');
        $lock = $this->db->prepare('SELECT GET_LOCK(?,0)');
        $lockName = 'office_market_monitor_import';
        $lock->execute([$lockName]);
        if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('MARKET_IMPORT_BUSY');
        try {
            $start = self::utc($now);
            $payloadHash = null; $rows = []; $invalid = 0; $status = 'ok'; $error = null;
            try {
                $body = $fetch($source);
                if (!is_string($body)) throw new RuntimeException('SOURCE_RESPONSE_INVALID');
                $payloadHash = hash('sha256', $body);
                $result = self::parse($source, $body, $now);
                $rows = $result['rows']; $invalid = $result['invalid'];
                if ($invalid > 0 || ($result['coverage_unverified']??false)===true) $status = 'partial';
                if (($result['coverage_unverified']??false)===true) $error='Dekking/paginering niet geverifieerd';
            } catch (\Throwable) {
                $status = 'failed'; $error = 'Ophalen of valideren mislukt';
            }
            return $this->persistImport($source,$actor,$start,$payloadHash,$rows,$invalid,$status,$error);
        } finally {
            $release = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
    }

    private function persistImport(string $source,string $actor,string $start,?string $payloadHash,array $rows,int $invalid,string $status,?string $error):array
    {
        $this->db->beginTransaction();
        try {
            $run = $this->db->prepare('INSERT INTO office_market_imports
                (source_code,actor_id,retrieved_at,status,response_sha256,item_count,invalid_count,error_message)
                VALUES (?,?,?,?,?,?,?,?)');
            $run->execute([$source,$actor,$start,$status,$payloadHash,count($rows),$invalid,$error]);
            $runId = (int)$this->db->lastInsertId();
            // Under the exclusive import lock, repeated content keeps the original evidence.
            $exists = $this->db->prepare('SELECT id FROM office_market_publications WHERE content_sha256=?');
            $add = $this->db->prepare('INSERT INTO office_market_publications
                (import_id,publisher,url,url_sha256,title,published_at,source_changed_at,content_sha256)
                VALUES (?,?,?,?,?,?,?,?)');
            $inserted = 0;
            foreach ($rows as $row) {
                $exists->execute([$row['hash']]);
                if ($exists->fetchColumn() !== false) continue;
                $add->execute([$runId,$row['publisher'],$row['url'],hash('sha256',$row['url']),$row['title'],$row['published'],$row['changed'],$row['hash']]);
                $inserted++;
            }
            $this->db->commit();
            return ['status'=>$status,'inserted'=>$inserted,'items'=>count($rows),'invalid'=>$invalid];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public function sourceStatus(string $actor,?DateTimeImmutable $week=null): array
    {
        if (!$this->ready() || !$this->allows($actor)) throw new \DomainException('MARKET_READ_DENIED');
        return $this->sourceStatusData($week);
    }

    private function sourceStatusData(?DateTimeImmutable $week): array
    {
        $q = $this->db->prepare('SELECT status,retrieved_at,item_count,invalid_count,error_message,response_sha256
            FROM office_market_imports WHERE source_code=? ORDER BY id DESC LIMIT 1');
        $scheduled=$this->db->prepare("SELECT actor_id,status,retrieved_at FROM office_market_imports
            WHERE source_code=? AND ".($week===null?"actor_id LIKE 'scheduled:%'":"actor_id=?")." ORDER BY id DESC LIMIT 1");
        $result = [];
        foreach (self::SOURCES as $code=>$source) {
            $q->execute([$code]); $run = $q->fetch(PDO::FETCH_ASSOC);
            $scheduled->execute($week===null?[$code]:[$code,'scheduled:'.$week->format('Y-m-d')]);$job=$scheduled->fetch(PDO::FETCH_ASSOC);
            $result[$code] = ['publisher'=>$source[0], 'label'=>$source[1], 'feed'=>$source[2], 'documentation'=>$source[3],
                'status'=>$source[2]===null?'not_configured':($run['status']??'not_imported'), 'run'=>$run?:null,
                'scheduled'=>$job?['week_end'=>substr($job['actor_id'],10),'status'=>$job['status'],'retrieved_at'=>$job['retrieved_at']]:null];
        }
        return $result;
    }

    /** Rule-based screening, not verified legal status or financial/technical impact. */
    public static function relevance(string $title): ?string
    {
        foreach ([
            'Regelgeving' => '/omgevingswet|bouwbesluit|bouwregel|kwaliteitsborg|asbest|regelgeving|besluit bouwwerken/i',
            'Subsidies' => '/(subsid|isde|svve|svoh).*(bouw|woning|isolat|vastgoed|vve|warmte|verduurzam)|\b(isde|svve|svoh)\b/i',
            'Onderhoud en levensduur' => '/onderhoud|renovatie|levensduur|isolatie|kozijnen|beglazing|gevel|verduurzam|warmtepomp/i',
            'Materiaal en prijzen' => '/bouwkost|bouwmateria|bouwprijs|materiaalprijs|houtprijs|glasprijs|grondstof/i',
            'Arbeid' => '/bouw.*(loon|arbeid|personeel|werkgelegenheid)|(?:loon|arbeid|personeel|werkgelegenheid).*bouw/i',
            'Bouwmarkt' => '/woningbouw|bouwsector|bouwproductie|bouwmarkt/i',
        ] as $category=>$pattern) {
            if (preg_match($pattern, $title) === 1) return $category;
        }
        return null;
    }

    // RVO's explicit change timestamp wins over out-of-order imports. RSS revisions retain import order.
    private const CURRENT = "NOT EXISTS (SELECT 1 FROM office_market_publications newer
        WHERE newer.publisher=p.publisher AND newer.url_sha256=p.url_sha256
        AND ((newer.source_changed_at IS NOT NULL AND p.source_changed_at IS NOT NULL
            AND (newer.source_changed_at>p.source_changed_at OR (newer.source_changed_at=p.source_changed_at AND newer.id>p.id)))
            OR ((newer.source_changed_at IS NULL OR p.source_changed_at IS NULL) AND newer.id>p.id)))";

    public function publication(string $actor,int $id): ?array
    {
        if (!$this->ready()||!$this->allows($actor)||$id<1)throw new \DomainException('MARKET_READ_DENIED');
        $q=$this->db->prepare('SELECT p.*,i.source_code,i.retrieved_at,i.response_sha256,i.status AS import_status,i.actor_id AS import_actor FROM office_market_publications p
            JOIN office_market_imports i ON i.id=p.import_id WHERE p.id=? AND '.self::CURRENT);
        $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);return $row?:null;
    }

    public function week(string $actor, DateTimeImmutable $end): array
    {
        if (!$this->ready() || !$this->allows($actor)) throw new \DomainException('MARKET_READ_DENIED');
        return $this->weekData($end);
    }

    /** CLI-only public evidence projection; no impersonated operator, dossier or write access. */
    public function scheduledWeekEvidence(DateTimeImmutable $now): array
    {
        $this->scheduledAccess();
        $end=self::weekEnd($now);
        $sources=$this->sourceStatusData($end);
        if (!array_filter($sources,static fn(array $s):bool=>($s['scheduled']['week_end']??null)===$end->format('Y-m-d')))
            throw new \DomainException('MARKET_WEEK_IMPORT_REQUIRED');
        return ['week_end'=>$end->format('Y-m-d'),'sources'=>$sources,'rows'=>$this->weekData($end)];
    }

    private function weekData(DateTimeImmutable $end): array
    {
        // One latest known revision per URL, then date/relevance screening.
        // Old editions remain in storage; this is a live historical publication-date view, not an issued report.
        $q = $this->db->prepare('SELECT p.*, i.source_code,i.retrieved_at,i.response_sha256,i.status AS import_status,i.actor_id AS import_actor
            FROM office_market_publications p JOIN office_market_imports i ON i.id=p.import_id
            WHERE ((i.status<>\'manual\' AND GREATEST(p.published_at,COALESCE(p.source_changed_at,p.published_at))>=?
            AND GREATEST(p.published_at,COALESCE(p.source_changed_at,p.published_at))<?)
            OR (i.status=\'manual\' AND p.published_at>=? AND p.published_at<?))
            AND '.self::CURRENT.'
            ORDER BY GREATEST(p.published_at,COALESCE(p.source_changed_at,p.published_at)) DESC,p.id DESC LIMIT 500');
        // Date-only Monday entries go into the following week, avoiding a fictitious pre-08:00 publication time.
        $q->execute([self::utc($end->modify('-7 days')),self::utc($end),
            $end->modify('-7 days')->format('Y-m-d').' 00:00:00',$end->format('Y-m-d').' 00:00:00']);
        $rows = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $category = self::relevance((string)$row['title']);
            if ($category === null) continue;
            $row['category'] = $category;
            $rows[] = $row;
            if (count($rows) === 5) break;
        }
        return $rows;
    }
}
