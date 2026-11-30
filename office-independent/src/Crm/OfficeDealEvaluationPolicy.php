<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;
final class OfficeDealEvaluationPolicy
{
    public const CHANGE_REASONS=['internal_error','scope','commercial','other_conditions'];
    public const LOSS_REASONS=['price','technical','internal','planning','commercial','competition','contract','customer_cancelled','own_decision','unknown'];
    public static function validateLoss(string $primary,array $reasons,string $explanation): void
    {
        if (!in_array($primary,self::LOSS_REASONS,true) || !in_array($primary,$reasons,true) || array_diff($reasons,self::LOSS_REASONS)) throw new \DomainException('Loss reason required.');
        if (in_array('unknown',$reasons,true) && count(array_unique($reasons))!==1) throw new \DomainException('Unknown cannot be combined with known reasons.');
    }
    public static function awardReasons(array $recordedReasons,bool $sentOfferVerified,bool $historyComplete): array
    {
        if (!$sentOfferVerified || !$historyComplete) return ['unknown'];
        foreach ($recordedReasons as $reason) {
            if (!is_string($reason) || !in_array($reason,self::CHANGE_REASONS,true)) throw new \DomainException('Invalid recorded change reason.');
        }
        return $recordedReasons===[]?['direct_award']:array_values(array_unique($recordedReasons));
    }
    // Monetary amounts are integer cents; percentage input is basis points.
    public static function adjustedPrice(int $original,string $mode,int $value): int
    {
        if ($original<0) throw new \InvalidArgumentException('Invalid original price.');
        $price=match($mode) {
            'amount'=>$original+$value,
            'percentage'=>$original+round($original*($value/10000),0,PHP_ROUND_HALF_UP),
            'target'=>$value,
            default=>throw new \InvalidArgumentException('Invalid adjustment mode.')
        };
        if ($price<0 || $price>=PHP_INT_MAX) throw new \DomainException('Invalid resulting price.');
        return (int)$price;
    }
}
