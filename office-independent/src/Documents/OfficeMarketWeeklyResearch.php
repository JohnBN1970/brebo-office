<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

use DateTimeImmutable;
use DomainException;

/** Validate provider data again at Office's trust boundary. No domain writer or external fetch. */
final class OfficeMarketWeeklyResearch
{
    private const DOMAINS=['cbs.nl','iplo.nl','rvo.nl','overheid.nl','officielebekendmakingen.nl','rijksoverheid.nl','eib.nl','bouwendnederland.nl','onderhoudnl.nl','tno.nl','cao-bouw-infra.nl'];
    private const OFFICIAL=['wetten.overheid.nl','zoek.officielebekendmakingen.nl','officielebekendmakingen.nl','www.officielebekendmakingen.nl','lokaleregelgeving.overheid.nl'];
    public const CATEGORIES=['regelgeving','techniek','materiaal','arbeid'];
    public const CLASSES=['voorstel','regel','meting','prognose','techniek','informatie','onzeker'];
    public const FIELDS=['summary'=>'Wat is veranderd','relevance'=>'Waarom relevant','reserve'=>'MJOP-reserveringen','lifespan'=>'Levensduur','quality'=>'Kwaliteit','execution'=>'Uitvoerbaarheid','action'=>'Vervolgactie','uncertainty'=>'Onzekerheid'];
    public static function enabled():bool{
        return getenv('OFFICE_TEST_AI_PROPOSALS_ENABLED')==='enabled'
            &&getenv('OFFICE_TEST_AI_MARKET_WEEK_ENABLED')==='enabled'
            &&getenv('OFFICE_TEST_AI_MARKET_WEEK_PUBLIC_VERIFIED')==='enabled';
    }
    private static function keys(array $v,array $keys):bool{
        $actual=array_keys($v);sort($actual);sort($keys);return $actual===$keys;
    }
    private static function text(mixed $v,int $limit):bool{
        return is_string($v)&&trim($v)!==''&&strlen($v)<=$limit&&preg_match('//u',$v)===1&&!preg_match('/[\x00-\x1f\x7f]/',$v);
    }
    private static function sourceHost(array $source):string{
        if(!self::keys($source,['url','title'])||!self::text($source['url'],1000)||!self::text($source['title'],300)
            ||preg_match('/[\x00-\x20\x7f\\\\]/',$source['url']))throw new DomainException('MARKET_RESEARCH_SOURCE');
        $url=parse_url($source['url']);
        if(!is_array($url)||($url['scheme']??'')!=='https'||isset($url['user'])||isset($url['pass'])||isset($url['port'])
            ||!is_string($url['host']??null)||empty($url['path'])||$url['path']==='/')throw new DomainException('MARKET_RESEARCH_SOURCE');
        $host=strtolower($url['host']);
        foreach(self::DOMAINS as $allowed)if($host===$allowed||str_ends_with($host,'.'.$allowed))return $host;
        throw new DomainException('MARKET_RESEARCH_SOURCE');
    }
    public static function validate(array $research,DateTimeImmutable $week):array{
        if(!self::keys($research,['status','human_review_required','search_calls','items','response_sha256'])
            ||!in_array($research['status'],['sources_found','no_sources'],true)||$research['human_review_required']!==true
            ||!is_int($research['search_calls'])||$research['search_calls']<1||$research['search_calls']>4
            ||!is_string($research['response_sha256'])||!preg_match('/^[a-f0-9]{64}$/D',$research['response_sha256'])
            ||!is_array($research['items'])||!array_is_list($research['items'])||count($research['items'])>5
            ||($research['status']==='sources_found')!==($research['items']!==[]))throw new DomainException('MARKET_RESEARCH_RESPONSE');
        $start=$week->modify('-7 days')->format('Y-m-d');$end=$week->format('Y-m-d');$seen=[];
        foreach($research['items'] as $item){
            if(!is_array($item)||!self::keys($item,['category','classification','publication_date','sources',...array_keys(self::FIELDS)])
                ||!in_array($item['category'],self::CATEGORIES,true)||!in_array($item['classification'],self::CLASSES,true)
                ||!is_string($item['publication_date'])||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$item['publication_date']))
                throw new DomainException('MARKET_RESEARCH_ITEM');
            $date=DateTimeImmutable::createFromFormat('!Y-m-d',$item['publication_date']);
            if(!$date||$date->format('Y-m-d')!==$item['publication_date']||$item['publication_date']<$start||$item['publication_date']>=$end)
                throw new DomainException('MARKET_RESEARCH_DATE');
            foreach(array_keys(self::FIELDS) as $key)if(!self::text($item[$key],350)||preg_match('~https?://|www\.~i',$item[$key]))
                throw new DomainException('MARKET_RESEARCH_TEXT');
            $identity=strtolower($item['summary']);if(isset($seen[$identity]))throw new DomainException('MARKET_RESEARCH_DUPLICATE');$seen[$identity]=true;
            if(!is_array($item['sources'])||!array_is_list($item['sources'])||count($item['sources'])<1||count($item['sources'])>3)
                throw new DomainException('MARKET_RESEARCH_SOURCE');
            $urls=[];$official=false;
            foreach($item['sources'] as $source){
                if(!is_array($source))throw new DomainException('MARKET_RESEARCH_SOURCE');
                $host=self::sourceHost($source);if(isset($urls[$source['url']]))throw new DomainException('MARKET_RESEARCH_SOURCE');
                $urls[$source['url']]=true;$official=$official||in_array($host,self::OFFICIAL,true);
            }
            if($item['classification']==='regel'&&!$official)throw new DomainException('MARKET_RESEARCH_OFFICIAL_REQUIRED');
        }
        return $research;
    }
}
