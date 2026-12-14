<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use DateTimeImmutable;
use DateTimeZone;

/** Evidence presentation only; never adjusts clock data or approves work. */
final class OfficeOnSiteReviewPresentation
{
    public static function local(string $value): DateTimeImmutable {
        return (new DateTimeImmutable($value,new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('Europe/Brussels'));
    }

    /** Closed sessions crossing an ISO week become reviewable in their departure
     * week, because the arrival week cannot contain the complete event pair. */
    public static function week(string $start,string $end): string {
        return self::local($end)->format('o-\\WW');
    }

    public static function duration(int $seconds): string {
        $seconds=max(0,$seconds);
        return sprintf('%d:%02d',intdiv($seconds,3600),intdiv($seconds%3600,60));
    }

    public static function exception(int $seconds): bool {
        return $seconds<1 || $seconds>86400;
    }

    public static function anchor(string $in,string $out): string {
        return 'uren-'.hash('sha256',$in.'|'.$out);
    }
}
