<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use Brebo\Office\Buildings\OfficePdokAddressLookup;
use Brebo\Office\Buildings\OfficeBuildingAddressSearch;
use Brebo\Office\Maintenance\OfficeMaintenanceAccess;
use Closure;
use PDO;

require_once __DIR__.'/../Buildings/OfficePdokAddressLookup.php';
require_once __DIR__.'/../Buildings/OfficeBuildingAddressSearch.php';
require_once __DIR__.'/../Maintenance/OfficeMaintenanceAccess.php';

/** Read-only, exact official address comparison. An address is not a building ID. */
final class OfficeArchiveAddressReview
{
    public function __construct(private readonly PDO $db,
        private readonly ?OfficePdokAddressLookup $pdok=null,
        private readonly ?Closure $flemishTransport=null) {}

    private static function normal(string $value): string
    {
        return mb_strtolower(trim((string)preg_replace('/\s+/u',' ',$value)),'UTF-8');
    }

    private static function postal(string $value): string
    {
        return strtoupper(str_replace(' ','',trim($value)));
    }

    /** Conservative complete single-address pattern. Never send arbitrary document text. */
    public static function parse(string $value): ?array
    {
        if (strlen($value)>960 || preg_match('/[\x00-\x1f\x7f]/',$value)) return null;
        $value=trim((string)preg_replace('/\s+/u',' ',str_replace(' / ',' ',$value)));
        $explicit=null;
        if (preg_match('/\s*,?\s+(nederland|netherlands|belgi(?:ë|e|um|que|en))$/iu',$value,$m)) {
            $explicit=in_array(mb_strtolower($m[1],'UTF-8'),['nederland','netherlands'],true)?'nl':'be';
            $value=trim(substr($value,0,-strlen($m[0])));
        }
        // Exclude ranges, multiple addresses, business prose and incomplete locations.
        if (strlen($value)>160 || !preg_match('/^(?<street>[\p{L}][\p{L}\d .\x{2019}\'-]{0,95}?)\s+(?<number>[1-9]\d{0,5}[A-Za-z]?)\s*,?\s*(?<postal>[1-9]\d{3}(?:\s?[A-Za-z]{2})?)\s+(?<city>[\p{L}][\p{L} .\x{2019}\'-]{1,65})$/uD',$value,$m))
            return null;
        $postal=self::postal($m['postal']);
        $country=strlen($postal)===6?'nl':'be';
        if ($explicit!==null && $explicit!==$country) return null;
        // A missing Dutch postcode suffix is not automatically a Belgian address
        // if the document explicitly states the Netherlands.
        $street=trim($m['street']).' '.$m['number'];
        $city=trim($m['city']);
        $display=$country==='nl'?substr($postal,0,4).' '.substr($postal,4):$postal;
        return ['source'=>$country,'street_address'=>$street,'postal_code'=>$display,'city'=>$city,
            'query'=>$street.' '.$display.' '.$city];
    }

    private static function same(array $a,array $b): bool
    {
        return self::normal((string)($a['street_address']??''))===self::normal((string)($b['street_address']??''))
            && self::postal((string)($a['postal_code']??''))===self::postal((string)($b['postal_code']??''))
            && self::normal((string)($a['city']??''))===self::normal((string)($b['city']??''));
    }

    /** Snapshot of the live comparison, not a permission token. Recompute before saving. */
    public static function fingerprint(array $review): string
    {
        return hash('sha256',json_encode($review,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION));
    }

    /** Only the server's fresh comparison may supply an existing candidate or official address. */
    public static function decision(string $choice,?string $buildingId,string $reason,?string $expected,?array $review): array
    {
        $reason=trim($reason);
        if (!in_array($choice,['existing_candidate','new_candidate','manual_review','not_project_address'],true)
            ||strlen($reason)>600||!mb_check_encoding($reason,'UTF-8')||preg_match('/[\x00-\x1f\x7f]/',$reason))
            throw new \DomainException('address_decision_invalid');
        $out=['choice'=>$choice,'reason'=>$reason,'building_id'=>null,'match_basis'=>null,
            'target_fingerprint'=>null,'official_address'=>null,'review_fingerprint'=>null];
        if (in_array($choice,['manual_review','not_project_address'],true)) {
            if ($buildingId!==null||$expected!==null||$reason==='') throw new \DomainException('address_decision_invalid');
            return $out;
        }
        if ($review===null||($review['state']??null)!=='official_address_verified'
            ||!is_string($expected)||!hash_equals(self::fingerprint($review),$expected)
            ||($review['match_limit_reached']??true)!==false)
            throw new \DomainException('address_decision_reverify_required');
        $out['official_address']=$review['address'];
        $out['review_fingerprint']=$expected;
        if ($choice==='new_candidate') {
            if ($buildingId!==null||$review['matches']!==[]||$reason==='')
                throw new \DomainException('address_decision_existing_or_unresolved');
            // No accessible match is NOT proof that the canonical register is empty.
            return $out;
        }
        if (!is_string($buildingId)||!preg_match('/^[1-9][0-9]{0,18}$/D',$buildingId))
            throw new \DomainException('address_decision_invalid');
        foreach ($review['matches'] as $match) {
            if ($match['id']!==$buildingId) continue;
            if (!in_array($match['basis'],['same_bag_address','same_address_components'],true))
                throw new \DomainException('address_decision_conflict');
            $out['building_id']=$buildingId;
            $out['match_basis']=$match['basis'];
            $out['target_fingerprint']=self::fingerprint($match);
            return $out;
        }
        throw new \DomainException('address_decision_candidate_unavailable');
    }

    public function review(int $actor,array $proposal): array
    {
        if ($actor<1) throw new \DomainException('address_review_forbidden');
        $active=$this->db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1');
        $active->execute([$actor]);
        if ($active->fetchColumn()===false) throw new \DomainException('address_review_forbidden');
        $input=self::parse((string)($proposal['value']??''));
        if ($input===null) return ['state'=>'manual_address_review','matches'=>[]];
        try {
            if ($input['source']==='nl') {
                $lookup=$this->pdok??new OfficePdokAddressLookup();
                $found=array_values(array_filter($lookup->search($input['query']),fn($row)=>self::same($input,$row)));
                if (count($found)!==1) return ['state'=>'official_address_not_unique','matches'=>[]];
                $official=$lookup->verify($found[0]['bag_id']);
                if (!self::same($input,$official)) return ['state'=>'official_address_changed','matches'=>[]];
                $address=['source'=>'nl','bag_id'=>$official['bag_id'],
                    'street_address'=>$official['street_address'],'postal_code'=>$official['postal_code'],'city'=>$official['city'],
                    'latitude'=>$official['latitude'],'longitude'=>$official['longitude']];
            } else {
                $found=array_values(array_filter(OfficeBuildingAddressSearch::flemishResults($input['query'],$this->flemishTransport),
                    fn($row)=>self::same($input,$row)));
                if (count($found)!==1) return ['state'=>'official_address_not_unique','matches'=>[]];
                $official=OfficeBuildingAddressSearch::verifyFlemishSelection($input['query'],
                    OfficeBuildingAddressSearch::flemishSelectionKey($found[0]),$this->flemishTransport);
                if (!self::same($input,$official)) return ['state'=>'official_address_changed','matches'=>[]];
                $address=['source'=>'be','bag_id'=>null,
                    'street_address'=>$official['street_address'],'postal_code'=>$official['postal_code'],'city'=>$official['city'],
                    'latitude'=>$official['lat'],'longitude'=>$official['lon']];
            }
        } catch (\Throwable) {
            return ['state'=>'official_address_unavailable','matches'=>[]];
        }
        // Same established register/project permissions as the building dossier.
        // Match BAG address ID OR exact address components; no name/fuzzy match.
        $grants=getenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED')==='enabled'
            ? ' OR EXISTS (SELECT 1 FROM office_building_register_grants g WHERE g.building_id=b.id AND g.operator_id=a.id)' : '';
        $bag=getenv('OFFICE_BUILDING_BAG_SCHEMA_VERIFIED')==='enabled';
        $byBag=$bag&&$address['source']==='nl';
        $columns=$bag?',b.bag_id':',NULL AS bag_id';
        $sql="SELECT b.id,b.building_name,b.street_address,b.postal_code,b.city".$columns."
            FROM office_buildings b JOIN office_operator_accounts a ON a.id=? AND a.active=1
            WHERE b.active=1 AND (
                EXISTS (SELECT 1 FROM office_project_buildings pb JOIN office_projects p ON p.id=pb.project_id
                    JOIN office_project_memberships m ON m.project_id=pb.project_id
                    WHERE pb.building_id=b.id AND m.operator_id=a.id AND m.permission IN ('read','manage'))".$grants.")
            AND ((UPPER(REPLACE(b.postal_code,' ',''))=? AND LOWER(TRIM(b.street_address))=LOWER(?)
                  AND LOWER(TRIM(b.city))=LOWER(?))".($byBag?' OR b.bag_id=?':'').") ORDER BY b.id LIMIT 51";
        $params=[$actor,self::postal($address['postal_code']),$address['street_address'],$address['city']];
        if ($byBag) $params[]=$address['bag_id'];
        $q=$this->db->prepare($sql);
        $q->execute($params);
        $matches=[];
        $access=new OfficeMaintenanceAccess($this->db);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($access->building($actor,(int)$row['id'])===null) continue;
            $same=self::same($address,$row);
            $bagSame=$byBag && $row['bag_id']===$address['bag_id'];
            $conflict=(!$same && $bagSame) || ($same && !empty($row['bag_id']) && !$bagSame);
            if (!$same&&!$bagSame) continue;
            $matches[]=['id'=>(string)$row['id'],'name'=>$row['building_name'],
                'street_address'=>$row['street_address'],'postal_code'=>$row['postal_code'],'city'=>$row['city'],
                'basis'=>$conflict?'address_conflict':($bagSame?'same_bag_address':'same_address_components')];
        }
        $limited=count($matches)>50;
        $matches=array_slice($matches,0,50);
        return ['state'=>'official_address_verified','address'=>$address,'matches'=>$matches,
            'match_limit_reached'=>$limited,'building_identity_confirmed'=>false,
            'canonical_records_created'=>false,'review_required'=>true];
    }
}
