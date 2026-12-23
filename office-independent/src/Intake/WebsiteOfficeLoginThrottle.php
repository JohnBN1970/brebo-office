<?php
declare(strict_types=1);
namespace Brebo\Office\Intake;
use PDO;
final class WebsiteOfficeLoginThrottle {
  public function __construct(private readonly PDO $db){}
  /**
   * Reserve both rate-limit identities with row locks before authentication.
   * The caller must keep this transaction until the login outcome is recorded.
   * Stable ordering avoids account/IP lock inversions across concurrent requests.
   */
  public function lockAndCheck(string $identity,string $ipIdentity,int $now): bool {
    return $this->lockIdentitiesAndCheck([$identity,$ipIdentity],$now);
  }
  /**
   * Reserve and commit one attempt before recovery admission or redemption.
   * Own the short transaction so nested queue/reset transactions remain separate.
   */
  public function reserveAttempt(string $identity,int $now): bool {
    if ($this->db->inTransaction()) {
      throw new \LogicException('Attempt reservation must own its transaction');
    }
    $this->db->beginTransaction();
    try {
      if (!$this->lockIdentitiesAndCheck([$identity],$now)) {
        $this->db->rollBack();
        return false;
      }
      $this->failed($identity,$now);
      $this->db->commit();
      return true;
    } catch (\Throwable $error) {
      if ($this->db->inTransaction()) $this->db->rollBack();
      throw $error;
    }
  }
  private function lockIdentitiesAndCheck(array $identities,int $now): bool {
    if (!$this->db->inTransaction()) {
      throw new \LogicException('Login admission requires a transaction');
    }
    $hashes=array_unique(array_map(static fn(string $identity): string => hash('sha256',$identity),$identities));
    sort($hashes,SORT_STRING);
    $insert=$this->db->prepare('INSERT INTO office_login_attempts (identity_hash,failures,window_started_at) VALUES (?,0,?) ON DUPLICATE KEY UPDATE identity_hash=identity_hash');
    $lock=$this->db->prepare('SELECT failures,window_started_at FROM office_login_attempts WHERE identity_hash=? FOR UPDATE');
    foreach ($hashes as $hash) {
      // An absent row must also be reserved. A zero-count expired window
      // preserves the original first-failure timing.
      $insert->execute([$hash,gmdate('Y-m-d H:i:s',$now-900)]);
      $lock->execute([$hash]);
      $row=$lock->fetch(PDO::FETCH_ASSOC);
      $lock->closeCursor();
      if (!$row) {
        throw new \RuntimeException('Login admission row unavailable');
      }
      $started=strtotime($row['window_started_at'].' UTC');
      if ($started===false || ($started>$now-900 && (int)$row['failures']>=5)) {
        return false;
      }
    }
    return true;
  }
  public function allowed(string $identity,int $now): bool {
    $q=$this->db->prepare('SELECT failures,window_started_at FROM office_login_attempts WHERE identity_hash=?');
    $q->execute([hash('sha256',$identity)]);$row=$q->fetch(PDO::FETCH_ASSOC);
    return !$row||strtotime($row['window_started_at'].' UTC')<=$now-900||(int)$row['failures']<5;
  }
  public function failed(string $identity,int $now): void {
    $hash=hash('sha256',$identity);$date=gmdate('Y-m-d H:i:s',$now-900);
    $q=$this->db->prepare('INSERT INTO office_login_attempts (identity_hash,failures,window_started_at) VALUES (?,1,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE failures=IF(window_started_at<=?,1,failures+1),window_started_at=IF(window_started_at<=?,UTC_TIMESTAMP(),window_started_at)');
    $q->execute([$hash,$date,$date]);
  }
  public function reset(string $identity): void {
    $q=$this->db->prepare('DELETE FROM office_login_attempts WHERE identity_hash=?');$q->execute([hash('sha256',$identity)]);
  }
}
