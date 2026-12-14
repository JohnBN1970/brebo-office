<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;

use DomainException;

/** Exact, deterministic pick proposal for reconciled lots in ONE stock position
 * and allocation scope. FIFO for confirmed non-expiring articles; FEFO for
 * dated articles. No stock, reservations, purchasing or valuation writes. */
final class StockLotPickPlanner
{
    private static function qty(mixed $v,bool $positive=false):int
    {
        if(!is_int($v)||$v<($positive?1:0))throw new DomainException('Invalid lot quantity or identity.');
        return $v;
    }

    private static function add(int $a,int $b):int
    {
        if($b>PHP_INT_MAX-$a)throw new DomainException('Lot quantity overflow.');
        return $a+$b;
    }

    private static function date(mixed $s):string
    {
        if(!is_string($s)||!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$s,$m)
            ||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))throw new DomainException('Invalid lot calendar date.');
        return $s;
    }

    private static function receivedAt(mixed $s):string
    {
        if(!is_string($s)||!preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2}) (?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$/D',$s,$m))throw new DomainException('Invalid receipt time.');
        self::date($m[1]);return $s;
    }

    /** The digest binds the complete proposal, not authorization or a signature. */
    public static function digest(array $plan):string
    {
        unset($plan['plan_sha256']);
        return hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }

    public static function plan(array $scope,array $lots,int $quantity,string $method,string $issueOn,string $neededOn):array
    {
        if(!in_array($method,['FIFO','FEFO'],true))throw new DomainException('Verified FIFO or FEFO policy required.');
        self::qty($quantity,true);self::date($issueOn);self::date($neededOn);
        if($neededOn<$issueOn)throw new DomainException('Use date precedes planned issue.');
        if(count($lots)>1000)throw new DomainException('Lot proposal too large; use a separately controlled selection.');
        $canonical=[];
        foreach(['position_id','project_id','baseline_line_id','catalogue_article_id','revision','held_milli']as$k){
            $canonical[$k]=self::qty($scope[$k]??null,!in_array($k,['revision','held_milli'],true));
        }
        $articleKey=$scope['article_key']??null;
        if(!is_string($articleKey)||!preg_match('/^[a-f0-9]{64}$/D',$articleKey))throw new DomainException('Verified article identity required.');
        $canonical['article_key']=$articleKey;
        $total=0;$eligible=[];$normalized=[];$excluded=[];
        foreach($lots as$row){
            if(!is_array($row))throw new DomainException('Invalid lot record.');
            foreach(['position_id','project_id','baseline_line_id','catalogue_article_id','article_key']as$k){
                if(($row[$k]??null)!==$canonical[$k])throw new DomainException('Lot outside exact stock and allocation scope.');
            }
            $id=self::qty($row['lot_id']??null,true);$held=self::qty($row['held_milli']??null,true);
            if(isset($normalized[$id]))throw new DomainException('Duplicate lot.');
            $total=self::add($total,$held);
            $received=self::receivedAt($row['received_at']??null);
            $kind=$row['expiry_kind']??null;$quality=$row['quality_state']??null;
            if(!in_array($kind,['dated','not_applicable','unknown'],true)
                ||!in_array($quality,['verified_usable','quarantine','unknown'],true))throw new DomainException('Unknown expiry or quality classification.');
            if(!array_key_exists('expires_on',$row)||!array_key_exists('evidence_ref',$row))throw new DomainException('Incomplete lot evidence.');
            $expiry=$row['expires_on'];$ref=$row['evidence_ref'];
            if($kind==='dated')self::date($expiry);
            elseif($expiry!==null)throw new DomainException('Unexpected expiry date.');
            if($ref!==null&&(!is_string($ref)||trim($ref)===''||strlen($ref)>500||!preg_match('//u',$ref)||preg_match('/[\x00-\x1f\x7f]/',$ref)))
                throw new DomainException('Invalid lot evidence reference.');
            $entry=['lot_id'=>$id,'held_milli'=>$held,'received_at'=>$received,'expiry_kind'=>$kind,
                'expires_on'=>$expiry,'quality_state'=>$quality,'evidence_ref'=>$ref];
            $normalized[$id]=$entry;
            $reason=match(true){
                substr($received,0,10)>$issueOn=>'FUTURE_RECEIPT',
                $quality!=='verified_usable'||$ref===null=>'QUALITY_NOT_VERIFIED',
                $kind==='unknown'=>'EXPIRY_UNKNOWN',
                $method==='FIFO'&&$kind==='dated'=>'FEFO_REQUIRED',
                $method==='FEFO'&&$kind!=='dated'=>'EXPIRY_REQUIRED',
                $expiry!==null&&$expiry<=$neededOn=>'EXPIRED_AT_USE',
                default=>null,
            };
            if($reason!==null){$excluded[$id]=['lot_id'=>$id,'held_milli'=>$held,'reason'=>$reason];continue;}
            $eligible[]=$entry;
        }
        if($total!==$canonical['held_milli'])throw new DomainException('Lots do not reconcile to verified allocated stock.');
        ksort($normalized,SORT_NUMERIC);ksort($excluded,SORT_NUMERIC);
        usort($eligible,static function(array $a,array $b)use($method):int{
            if($method==='FEFO'){
                $c=strcmp($a['expires_on'],$b['expires_on']);if($c!==0)return $c;
            }
            $c=strcmp($a['received_at'],$b['received_at']);
            return $c!==0?$c:$a['lot_id']<=>$b['lot_id'];
        });
        $remaining=$quantity;$allocations=[];$usable=0;
        foreach($eligible as$row){
            $usable=self::add($usable,$row['held_milli']);
            if($remaining===0)continue;
            $take=min($remaining,$row['held_milli']);$remaining-=$take;
            $allocations[]=['lot_id'=>$row['lot_id'],'quantity_milli'=>$take,'received_at'=>$row['received_at'],
                'expires_on'=>$row['expires_on'],'evidence_ref'=>$row['evidence_ref']];
        }
        $result=['scope'=>$canonical,'method'=>$method,'issue_on'=>$issueOn,'needed_on'=>$neededOn,
            'requested_milli'=>$quantity,'usable_milli'=>$usable,'blocked_milli'=>$total-$usable,
            'planned_milli'=>$quantity-$remaining,'shortage_milli'=>$remaining,'status'=>$remaining===0?'ready':'shortage',
            'lots'=>array_values($normalized),'excluded'=>array_values($excluded),'allocations'=>$allocations];
        $result['plan_sha256']=self::digest($result);
        return $result;
    }
}
