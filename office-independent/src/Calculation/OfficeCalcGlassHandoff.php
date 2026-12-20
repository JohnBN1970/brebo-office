<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;

/** A private, operator-reviewed export from the existing glass module. No Drupal runtime dependency. */
final class OfficeCalcGlassHandoff
{
    private const FILE='/var/lib/brebo/office-test-glass-handoff/positions.json';
    private const MAX_BYTES=1048576;

    public static function forDraft(int $actor,int $draft,?OfficeCalcDraftCollaboration $collaboration): ?array
    {
        if(getenv('OFFICE_BASE_PATH')!=='/office-test'||$collaboration===null)return null;
        $binding=(string)getenv('OFFICE_TEST_GLASS_HANDOFF_BATCH');
        if(!preg_match('/^([1-9][0-9]*):([1-9][0-9]*):([a-f0-9]{64})$/D',$binding,$m)
            ||$m[1]!== (string)$actor||$m[2]!== (string)$draft||!$collaboration->owns($actor,$draft))return null;
        clearstatcache(true,self::FILE);
        if(realpath(self::FILE)!==self::FILE||!is_readable(self::FILE))throw new DomainException('De gecontroleerde glasstaat is niet beschikbaar.');
        $stream=fopen(self::FILE,'rb');if($stream===false)throw new DomainException('De gecontroleerde glasstaat is niet beschikbaar.');
        try{
            $stat=fstat($stream);
            if($stat===false||$stat['uid']!==0||($stat['mode']&0170000)!==0100000||($stat['mode']&0037)!==0||$stat['size']>self::MAX_BYTES)
                throw new DomainException('De glasstaat heeft ongeldige bestandsrechten of grootte.');
            $raw=stream_get_contents($stream,self::MAX_BYTES+1);
        }finally{fclose($stream);}
        if($raw===false||strlen($raw)>self::MAX_BYTES||!hash_equals($m[3],hash('sha256',$raw)))
            throw new DomainException('De glasstaat is gewijzigd. Laat de overdracht opnieuw controleren.');
        return self::parse($raw,$actor,$draft,(new \DateTimeImmutable('now',new \DateTimeZone('Europe/Amsterdam')))->format('Y-m-d'));
    }

    /** Strict, bounded interchange format. Parsing does not grant authorization. */
    public static function parse(string $raw,int $actor,int $draft,string $date): array
    {
        if(strlen($raw)>self::MAX_BYTES)throw new DomainException('Glasstaat is te groot.');
        try{$batch=json_decode($raw,true,20,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new DomainException('Ongeldige glasstaat.');}
        if(!is_array($batch)||($batch['schema']??null)!=='brebo_glass_native_calc_v1'
            ||($batch['actor']??null)!==$actor||($batch['draft']??null)!==$draft||($batch['price_date']??null)!==$date
            ||!is_array($batch['positions']??null)||!array_is_list($batch['positions'])||count($batch['positions'])<1||count($batch['positions'])>200)
            throw new DomainException('Glasstaat hoort niet bij deze eigenaar, calculatie of actuele prijspeildatum.');
        $positions=[];
        foreach($batch['positions'] as $p){
            if(!is_array($p))throw new DomainException('Ongeldige glaspositie.');
            foreach(['position_id','legacy_project_id','legacy_building_id','target_building_id','target_element_id','target_element_revision','width_mm','height_mm','quantity','approved_at'] as $k)
                if(!is_int($p[$k]??null)||$p[$k]<1)throw new DomainException('Glaspositie heeft een ontbrekende bron-, doel- of maatidentiteit.');
            foreach(['position_code'=>120,'composition'=>160,'product_code'=>120,'approval_reference'=>255] as $k=>$max)
                if(!is_string($p[$k]??null)||trim($p[$k])===''||mb_strlen($p[$k])>$max)throw new DomainException('Onvolledige glasbron.');
            if(($p['technical_status']??null)!=='approved'||!is_string($p['approval_checksum']??null)||!preg_match('/^[a-f0-9]{64}$/D',$p['approval_checksum'])
                ||!in_array($p['scope']??null,['supply','install','supply_install'],true)||isset($positions[$p['position_id']])
                ||$p['width_mm']>100000||$p['height_mm']>100000||$p['quantity']>999999)
                throw new DomainException('Glaspositie niet vrijgegeven, dubbel of buiten het ondersteunde domein.');
            $p['width_m']=bcdiv((string)$p['width_mm'],'1000',4);$p['height_m']=bcdiv((string)$p['height_mm'],'1000',4);
            $each=bcmul($p['width_m'],$p['height_m'],8);$total=bcmul($each,(string)$p['quantity'],8);
            // Legacy opname records the rounded TOTAL, not an area per pane.
            if(bccomp(self::decimal($p['recorded_total_m2']??null),bcadd($total,'0.0005',3),4)!==0)
                throw new DomainException('Glasoppervlakte uit opname en afmetingen komen niet overeen.');
            $p['area_each_m2']=$each;$p['area_total_m2']=bcadd($total,'0',4);
            if(bccomp($p['area_total_m2'],'0',4)<=0||bccomp($p['area_total_m2'],'1000000',4)>=0)throw new DomainException('Glasoppervlakte buiten calculatiebereik.');
            $required=[];
            if($p['scope']!=='install')$required[]='material_waste_factor';
            if($p['scope']!=='supply')array_push($required,'installation_hours_per_m2','handling_hours_per_piece');
            if(!is_array($p['norms']??null))throw new DomainException('Glasnormen ontbreken.');
            foreach($required as $key){
                $n=$p['norms'][$key]??null;
                if(!is_array($n)||!is_int($n['id']??null)||$n['id']<1)throw new DomainException('Geen bevestigde glasnorm voor '.$key.'.');
                $p['norms'][$key]['value']=self::decimal($n['value']??null,true);
                if($key==='material_waste_factor'&&bccomp($p['norms'][$key]['value'],'1',4)<0)throw new DomainException('Ongeldige glasverliesfactor.');
            }
            if($p['scope']!=='install'){
                $price=$p['price']??null;
                if(!is_array($price)||!is_int($price['source_price_id']??null)||$price['source_price_id']<1
                    ||!is_int($price['source_import_id']??null)||$price['source_import_id']<1
                    ||($price['currency']??null)!=='EUR'||!in_array($price['unit']??null,['m2','m²'],true)
                    ||!is_string($price['article_code']??null)||$price['article_code']!==$p['product_code']
                    ||!is_string($price['supplier']??null)||trim($price['supplier'])===''||mb_strlen($price['supplier'])>255
                    ||!is_string($price['supplier_article_no']??null)||trim($price['supplier_article_no'])===''||mb_strlen($price['supplier_article_no'])>120)
                    throw new DomainException('Geen actuele passende glasprijs in de bronmodule.');
                $p['price']['net_price']=self::decimal($price['net_price']??null,true);
            }
            $p['instance']='gls-'.substr(hash('sha256','brebo_glass_position:'.$p['position_id']),0,28);
            $positions[$p['position_id']]=$p;
        }
        return ['sha256'=>hash('sha256',$raw),'positions'=>$positions,'price_date'=>$date];
    }

    private static function decimal(mixed $v,bool $positive=false): string
    {
        if(!is_string($v)||!preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\.[0-9]{1,4})?$/D',$v)||($positive&&bccomp($v,'0',4)<=0))
            throw new DomainException('Glasbron bevat een ongeldige vierdecimalige waarde.');
        return bcadd($v,'0',4);
    }

    public static function materialQuantity(array $position):string
    {
        return bcmul($position['area_total_m2'],$position['norms']['material_waste_factor']['value'],4);
    }

    /** Verify native price identity, not merely a coincidentally equal numeric ID. */
    public static function matchesPrice(array $p,array $selected): bool
    {
        $details=json_decode((string)($selected['source_details']??''),true);
        return is_array($details)&&($details['currency']??null)==='EUR'
            &&in_array($selected['unit']??null,['m2','m²'],true)
            &&($details['article_code']??null)===$p['price']['supplier_article_no']
            &&($details['supplier']??null)===$p['price']['supplier']
            &&bccomp((string)$selected['unit_price'],$p['price']['net_price'],4)===0;
    }

    /** Build the normal recipe input from the server-validated glass source. */
    public static function recipe(array $p,?array $price,string $rateCode): array
    {
        $name='Glas '.$p['position_code'].' · '.$p['composition'];$lines=[];
        if($p['scope']!=='install'){
            if($price===null||!self::matchesPrice($p,$price))throw new DomainException('De actuele native materiaalprijs is niet dezelfde glasprijs uit de bronmodule.');
            $detail=json_decode($price['source_details'],true,16,JSON_THROW_ON_ERROR);
            $lines[]=['key'=>'glass','description'=>mb_substr($name.' · leveren',0,500),'cost_type'=>'material','unit'=>$price['unit'],'basis'=>'area_m2','factor'=>$p['norms']['material_waste_factor']['value'],
                'unit_cost'=>$price['unit_price'],'supplier_article_id'=>(string)$detail['supplier_article_id'],'price_id'=>(string)$detail['price_id'],'norm_source'=>'glasmodule:'.$p['norms']['material_waste_factor']['id']];
        }
        if($p['scope']!=='supply'){
            if(!preg_match('/^[A-Z][A-Z0-9_-]{0,15}$/D',$rateCode))throw new DomainException('Kies een actueel arbeidstarief voor glas.');
            foreach(['installation_hours_per_m2'=>['montage','area_m2'],'handling_hours_per_piece'=>['handling','item']] as $norm=>$fields){
                $lines[]=['key'=>$fields[0],'description'=>mb_substr($name.' · '.$fields[0],0,500),'cost_type'=>'labor','unit'=>'uur','basis'=>$fields[1],'factor'=>$p['norms'][$norm]['value'],
                    'unit_cost'=>'0.0000','rate_code'=>$rateCode,'norm_source'=>'glasmodule:'.$p['norms'][$norm]['id']];
            }
        }
        return ['recipe_instance_id'=>$p['instance'],'recipe_name'=>mb_substr($name,0,160),'width_m'=>$p['width_m'],'height_m'=>$p['height_m'],'lines'=>$lines,'refresh_prices'=>'1'];
    }
}
