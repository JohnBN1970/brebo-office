<?php

declare(strict_types=1);

namespace Brebo\Office\Inzet;

/** Pause registration policy independent of Drupal. */
final class PausePolicy {
  public const OFF = 'off';
  public const OPTIONAL = 'optional';
  public const REQUIRED = 'required';

  /** Manual reviewed deduction, not an observed break interval. Gross evidence stays intact. */
  public static function netSecondsAfterBreak(int $grossSeconds,int $pauseMinutes): int {
    if($grossSeconds<1||$grossSeconds>86400||$pauseMinutes<0||$pauseMinutes>1440||$pauseMinutes*60>=$grossSeconds) {
      throw new \DomainException('Pauzeaftrek moet kleiner zijn dan de geverifieerde aanwezigheid');
    }
    return $grossSeconds-$pauseMinutes*60;
  }

  public function normalize(?string $mode): string {
    return in_array($mode, [self::OFF, self::OPTIONAL, self::REQUIRED], true) ? $mode : self::OFF;
  }

  public function showsPauseControls(?string $mode): bool {
    return $this->normalize($mode) !== self::OFF;
  }

  public function requiresPauseRegistration(?string $mode): bool {
    return $this->normalize($mode) === self::REQUIRED;
  }
}
