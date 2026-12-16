<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;
final class OfficeFormalRevisionPolicy
{
    public static function nextRevision(int $current, bool $released, string $origin, bool $approved, bool $recalled, ?int $requestId): int
    {
        if ($current<0) throw new \InvalidArgumentException('Invalid formal revision.');
        if (!$released || !$recalled || $origin!=='external') return $current;
        if (!$approved || $requestId===null || $requestId<1) throw new \DomainException('Approved external request required.');
        if ($current===PHP_INT_MAX) throw new \OverflowException('Revision limit.');
        return $current+1;
    }
}
