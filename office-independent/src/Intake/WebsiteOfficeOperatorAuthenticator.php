<?php
declare(strict_types=1);
namespace Brebo\Office\Intake;
use PDO;
final class WebsiteOfficeOperatorAuthenticator {
  // Fixed bcrypt cost matches the PHP 8.3 PASSWORD_DEFAULT policy used for real accounts.
  // The value is never accepted as a credential; it only equalizes miss verification work.
  private const DUMMY_PASSWORD_HASH = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';

  public function __construct(private readonly PDO $db) {}
  public function authenticate(string $username,string $password): ?string {
    if (!$this->db->inTransaction()) {
      throw new \LogicException('Login authentication requires an active transaction');
    }
    if($username===''||$password==='')return null;
    // The production database row lock is held by the caller through session issuance.
    // SQLite is used by the single-connection component fixture only.
    $driver=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
      throw new \LogicException('Unsupported login database driver');
    }
    $lock=$driver==='mysql' ? ' FOR UPDATE' : '';
    $q=$this->db->prepare('SELECT id,password_hash FROM office_operator_accounts WHERE username=? AND active=1 LIMIT 1'.$lock);
    $q->execute([$username]);$account=$q->fetch(PDO::FETCH_ASSOC);
    $hasStoredPasswordHash=is_array($account)
      && is_string($account['password_hash']??null)
      && $account['password_hash']!=='';
    $stored=$hasStoredPasswordHash ? $account['password_hash'] : self::DUMMY_PASSWORD_HASH;
    $verified=password_verify($password,$stored);
    if(!is_array($account)||!$hasStoredPasswordHash||!$verified)return null;
    return (string)$account['id'];
  }
}
