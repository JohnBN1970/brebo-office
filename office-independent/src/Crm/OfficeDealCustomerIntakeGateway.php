<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

use DomainException;
use PDO;
use Brebo\Office\Intake\OfficeIntakeSourceAuthenticator;
use Brebo\Office\Intake\OfficeIntakeReplayGuard;

require_once __DIR__.'/OfficeDealCustomerIntake.php';
require_once dirname(__DIR__).'/Intake/OfficeIntakeSourceAuthenticator.php';
require_once dirname(__DIR__).'/Intake/OfficeIntakeReplayGuard.php';

/** Dedicated server-to-server authentication boundary. No registered HTTP route.
 * Platform MUST establish recipient email ownership before signing exchange.
 * The secret must be dedicated to this purpose, never sent to a browser.
 */
final class OfficeDealCustomerIntakeGateway
{
    public const SOURCE='deal_customer_portal';
    private readonly OfficeIntakeSourceAuthenticator $auth;
    private readonly OfficeIntakeReplayGuard $replay;
    private readonly OfficeDealCustomerIntake $intake;

    public function __construct(PDO $db,string $dedicatedSecret)
    {
        if (strlen($dedicatedSecret)<32) throw new DomainException('customer_gateway_not_configured');
        $this->auth=new OfficeIntakeSourceAuthenticator([self::SOURCE=>$dedicatedSecret]);
        $this->replay=new OfficeIntakeReplayGuard($db);
        $this->intake=new OfficeDealCustomerIntake($db);
    }

    /** Caller passes server time, not client time. Return only customer-safe data.
     * A future HTTP controller must separately enforce exact test host, HTTPS,
     * feature/schema gates, rate limits, no-store, and generic error responses.
     */
    public function handle(string $body,string $timestamp,string $nonce,string $signature,int $now): array
    {
        if ($body===''||strlen($body)>65536) throw new DomainException('invalid_customer_request');
        $this->auth->verify(self::SOURCE,$body,$timestamp,$nonce,$signature,$now);
        $this->replay->reserve(self::SOURCE,$nonce);
        $payload=json_decode($body,true,16,JSON_THROW_ON_ERROR);
        if (!is_array($payload)||!is_string($payload['action']??null)) throw new DomainException('invalid_customer_request');
        switch ($payload['action']) {
            case 'recipient_check':
                self::exact($payload,['action','invitation_token','email']);
                return $this->intake->checkRecipient(self::str($payload,'invitation_token'),self::str($payload,'email'),$now);
            case 'exchange':
                self::exact($payload,['action','invitation_token','verified_email']);
                return $this->intake->exchangeVerifiedRecipient(self::str($payload,'invitation_token'),self::str($payload,'verified_email'),$now);
            case 'view':
                self::exact($payload,['action','session']);
                return $this->intake->view(self::str($payload,'session'),$now);
            case 'save':
                self::exact($payload,['action','session','revision','answers']);
                if (!is_array($payload['answers'])) throw new DomainException('invalid_customer_request');
                return $this->intake->saveDraft(self::str($payload,'session'),self::revision($payload),$payload['answers'],$now);
            case 'submit':
                self::exact($payload,['action','session','revision']);
                return $this->intake->submit(self::str($payload,'session'),self::revision($payload),$now);
            default:
                throw new DomainException('invalid_customer_request');
        }
    }

    private static function exact(array $payload,array $keys): void
    {
        if (count($payload)!==count($keys)||array_diff(array_keys($payload),$keys)!==[]) throw new DomainException('invalid_customer_request');
    }
    private static function str(array $payload,string $key): string
    {
        if (!is_string($payload[$key]??null)) throw new DomainException('invalid_customer_request');
        return $payload[$key];
    }
    private static function revision(array $payload): int
    {
        if (!is_int($payload['revision']??null)||$payload['revision']<0) throw new DomainException('invalid_customer_request');
        return $payload['revision'];
    }
}
