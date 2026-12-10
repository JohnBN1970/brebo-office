<?php
declare(strict_types=1);
namespace Brebo\Office\Buildings;

use Closure;
use DomainException;
use RuntimeException;

/** Bounded, read-only PDOK BAG Features client. No arbitrary URLs or guessed membership. */
final class OfficeBagBlockLookup
{
    private const BASE='https://api.pdok.nl/kadaster/bag/ogc/v2/collections/';
    private const R=6378137.0;
    public function __construct(private ?Closure $transport=null) {}

    public static function identity(mixed $value): bool {
        return is_string($value) && preg_match('/^[0-9]{16}$/D',$value)===1;
    }
    public static function bounds(float $lat,float $lon): array {
        if (!is_finite($lat)||!is_finite($lon)||$lat<50.7||$lat>53.8||$lon<3||$lon>7.4) throw new DomainException('Koppel eerst een geldige BAG-locatie.');
        $x=self::R*deg2rad($lon);$y=self::R*log(tan(M_PI/4+deg2rad($lat)/2));
        $inverse=static fn(float $v):float=>rad2deg(2*atan(exp($v/self::R))-M_PI/2);
        return [rad2deg(($x-200)/self::R),$inverse($y-125),rad2deg(($x+200)/self::R),$inverse($y+125)];
    }
    private function features(string $collection,array $bbox): array {
        if (!in_array($collection,['pand','verblijfsobject'],true)) throw new DomainException('Ongeldige collectie.');
        $url=self::BASE.$collection.'/items?'.http_build_query(['bbox'=>implode(',',$bbox),'limit'=>1000], '', '&', PHP_QUERY_RFC3986);
        $raw=$this->transport!==null?($this->transport)($url):@file_get_contents($url,false,stream_context_create(['http'=>['timeout'=>8,'follow_location'=>0,'header'=>"Accept: application/geo+json\r\n"]]),0,12000001);
        if (!is_string($raw)||strlen($raw)>12000000) throw new RuntimeException('PDOK tijdelijk niet beschikbaar of resultaat te groot.');
        $data=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        if (($data['type']??null)!=='FeatureCollection'||!is_array($data['features']??null)) throw new RuntimeException('Onbekend PDOK-formaat.');
        $rows=$data['features'];
        foreach ($data['links']??[] as $link) if (($link['rel']??null)==='next') throw new RuntimeException('Te veel BAG-objecten; deze selectie is niet compleet.');
        if (count($rows)>=1000 || (isset($data['numberMatched']) && (int)$data['numberMatched']!==count($rows)) || (isset($data['numberReturned']) && (int)$data['numberReturned']!==count($rows))) throw new RuntimeException('Onvolledige BAG-selectie.');
        return $rows;
    }
    public function buildings(float $lat,float $lon): array {
        $out=[];
        foreach ($this->features('pand',self::bounds($lat,$lon)) as $feature) {
            $p=$feature['properties']??[];
            $id=$p['identificatie']??null;
            $count=$p['aantal_verblijfsobjecten']??null;
            if (!self::identity($id)||!is_numeric($count)||(int)$count<1||str_contains(strtolower((string)($p['status']??'')),'gesloopt')) continue;
            $out[$id]=['id'=>$id,'feature_id'=>(string)($feature['id']??''),'year'=>(int)($p['bouwjaar']??0),'count'=>(int)$count,'geometry'=>$feature['geometry']??null];
        }
        ksort($out);return $out;
    }
    private static function relationIds(mixed $relations): array {
        $ids=[];
        if (!is_array($relations)) return $ids;
        foreach ($relations as $r) {
            $values=is_string($r)?[$r]:(is_array($r)?array_intersect_key($r,array_flip(['id','identificatie','href','value'])):[]);
            foreach ($values as $v) {
                if (!is_string($v)) continue;
                if (preg_match('~(?:^|/)([0-9]{16}|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(?:[?#].*)?$~iD',$v,$m)) $ids[]=$m[1];
            }
        }
        return array_unique($ids);
    }
    private static function expandBounds(array $bbox,mixed $coordinates): array {
        if (!is_array($coordinates)) return $bbox;
        if (count($coordinates)>=2&&is_numeric($coordinates[0]??null)&&is_numeric($coordinates[1]??null)) {
            $x=(float)$coordinates[0];$y=(float)$coordinates[1];
            if ($x<3||$x>7.4||$y<50.7||$y>53.8) throw new RuntimeException('Onbekende BAG-projectie.');
            return [min($bbox[0],$x-.0001),min($bbox[1],$y-.0001),max($bbox[2],$x+.0001),max($bbox[3],$y+.0001)];
        }
        foreach ($coordinates as $part) $bbox=self::expandBounds($bbox,$part);
        return $bbox;
    }
    public function dwellings(float $lat,float $lon,array $selected,array $buildings): array {
        if (!$selected||count($selected)>30) throw new DomainException('Selecteer 1 tot 30 verschillende panden.');
        foreach ($selected as $id) if (!self::identity($id)) throw new DomainException('Ongeldige pandidentiteit.');
        if (count(array_unique($selected,SORT_STRING))!==count($selected)) throw new DomainException('Selecteer verschillende panden.');
        $lookup=[];$counts=[];$bbox=self::bounds($lat,$lon);
        foreach ($selected as $id) {
            if (!self::identity($id)||!isset($buildings[$id])) throw new DomainException('Pand valt buiten de actuele kaartselectie.');
            $b=$buildings[$id];$lookup[$id]=$id;
            if ($b['feature_id']!=='') $lookup[$b['feature_id']]=$id;
            $counts[$id]=[];
            $bbox=self::expandBounds($bbox,$b['geometry']['coordinates']??[]);
        }
        if ($bbox[2]-$bbox[0]>.025||$bbox[3]-$bbox[1]>.025) throw new DomainException('Selectiegebied te groot.');
        $out=[];
        foreach ($this->features('verblijfsobject',$bbox) as $f) {
            $p=$f['properties']??[];
            $members=[];
            foreach (self::relationIds($p['pand']??null) as $id) if (isset($lookup[$id])) $members[]=$lookup[$id];
            $members=array_values(array_unique($members));
            if (!$members) continue;
            $id=$p['identificatie']??null;
            if (!self::identity($id)) throw new RuntimeException('BAG-verblijfsobject zonder identiteit.');
            foreach ($members as $member) $counts[$member][$id]=true;
            $use=$p['gebruiksdoel']??null;
            if (!is_string($use)||!preg_match('/\bwoonfunctie\b/i',$use)) continue;
            $addressId=$p['hoofdadres_identificatie']??null;
            $street=trim((string)($p['openbare_ruimte_naam']??''));
            $postal=strtoupper(str_replace(' ','',(string)($p['postcode']??'')));
            $city=trim((string)($p['woonplaats_naam']??''));
            $n=$p['huisnummer']??null;
            $letter=trim((string)($p['huisletter']??''));$addition=trim((string)($p['toevoeging']??''));
            $number=(string)$n.$letter.($addition!==''?'-'.$addition:'');
            if (!self::identity($addressId)||!is_numeric($n)||(int)$n<1||$street===''||$city===''||!preg_match('/^[0-9]{4}[A-Z]{2}$/D',$postal)||strlen($number)>40||strlen($street)>255||strlen($city)>160||strlen($use)>255) throw new RuntimeException('Onvolledige officiële woningadressen; import gestopt.');
            $area=filter_var($p['oppervlakte']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $out[$id]=['id'=>$id,'address_id'=>$addressId,'street'=>$street,'number'=>$number,'postal'=>substr($postal,0,4).' '.substr($postal,4),'city'=>$city,'area'=>$area===false?null:$area,'use'=>$use,'pands'=>$members,'status'=>(string)($p['status']??'')];
        }
        foreach ($counts as $id=>$found) if (count($found)!==$buildings[$id]['count']) throw new RuntimeException('BAG-pand '.$id.': aantal verblijfsobjecten wijkt af; geen onvolledige import.');
        uasort($out,static fn($a,$b)=>strnatcasecmp($a['street'].' '.$a['number'],$b['street'].' '.$b['number']));
        return $out;
    }

    /** Project actual polygon outlines into the same PDOK aerial image frame. */
    public static function paths(array $building,array $bounds): array {
        $geom=$building['geometry']??[];
        $polys=match($geom['type']??''){ 'Polygon'=>[$geom['coordinates']??[]],'MultiPolygon'=>$geom['coordinates']??[],default=>[]};
        $merc=static fn(float $lat):float=>self::R*log(tan(M_PI/4+deg2rad($lat)/2));
        $south=$merc($bounds[1]);$north=$merc($bounds[3]);$out=[];
        foreach ($polys as $polygon) {
            if (!is_array($polygon)) continue;
            $parts=[];
            foreach ($polygon as $ring) {
                if (!is_array($ring)||count($ring)<4) continue;
                $points=[];
                foreach ($ring as $p) {
                    if (!is_array($p)||!is_numeric($p[0]??null)||!is_numeric($p[1]??null)||$p[0]<3||$p[0]>7.4||$p[1]<50.7||$p[1]>53.8) continue 2;
                    $x=800*((float)$p[0]-$bounds[0])/($bounds[2]-$bounds[0]);$y=500*($north-$merc((float)$p[1]))/($north-$south);
                    $points[]=sprintf('%.2F %.2F',$x,$y);
                }
                $parts[]='M'.implode(' L',$points).' Z';
            }
            if ($parts) $out[]=implode(' ',$parts);
        }
        return $out;
    }
}
