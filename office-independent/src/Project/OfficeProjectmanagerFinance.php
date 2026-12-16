<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

use Brebo\Office\Finance\OfficeFinanceAccess;
use DomainException;
use PDO;

require_once dirname(__DIR__).'/Finance/OfficeFinanceAccess.php';

final class OfficeProjectmanagerFinance
{
    public const TYPES = ['depot', 'contractor_term', 'contractor_change'];

    public static function authorize(PDO $db, int $operatorId, bool $write): void
    {
        $access = new OfficeFinanceAccess($db, (string)$operatorId);
        if (!$access->allows('read') || ($write && !$access->allows('draft_edit'))) {
            throw new DomainException('Financiële toegang geweigerd.');
        }
    }

    public static function validate(string $type, array $data, ?array $prior): void
    {
        if ($type === 'depot') {
            self::amount($data, 'budget');
            self::amount($data, 'deposit');
            self::text($data, 'reference');
            return;
        }

        $amount = self::amount($data, 'amount');
        self::text($data, 'reference');
        $state = $data['state'] ?? '';
        if (!is_string($state)) throw new DomainException('Ongeldige status.');
        if ($type === 'contractor_change') {
            if (!in_array($data['kind'] ?? '', ['Meerwerk', 'Minderwerk'], true)) {
                throw new DomainException('Kies meerwerk of minderwerk.');
            }
            self::transition($state, $prior, ['Concept'=>['Akkoord opdrachtgever', 'Afgewezen']]);
            if ($state !== 'Concept') self::text($data, 'decisionReference');
            return;
        }

        self::transition($state, $prior, [
            'Concept'=>['Gecontroleerd'],
            'Gecontroleerd'=>['Geadviseerd'],
            'Geadviseerd'=>['Akkoord opdrachtgever', 'Afgewezen'],
            'Akkoord opdrachtgever'=>['Extern betaald'],
        ]);
        if ($state === 'Concept') return;
        $checked = self::amount($data, 'checked');
        if ($checked > $amount) throw new DomainException('Gecontroleerd bedrag mag de termijnstaat niet overschrijden.');
        self::text($data, 'checkReference');
        if ($state === 'Gecontroleerd') return;
        $advice = self::amount($data, 'advice');
        if ($advice > $checked) throw new DomainException('Betaaladvies mag het gecontroleerde bedrag niet overschrijden.');
        self::text($data, 'adviceReference');
        if ($state === 'Geadviseerd') return;
        self::text($data, 'decisionReference');
        if ($state !== 'Extern betaald') return;
        if (self::amount($data, 'paid') !== $advice || $advice === 0) {
            throw new DomainException('De externe betalingsbevestiging moet overeenkomen met het goedgekeurde betaaladvies.');
        }
        self::text($data, 'paymentReference');
    }

    private static function transition(string $state, ?array $prior, array $steps): void
    {
        $previousState = $prior['state'] ?? null;
        if ($previousState === null ? $state !== 'Concept'
            : !in_array($state, $steps[$previousState] ?? [], true)
                && !($previousState === 'Concept' && $state === 'Concept')) {
            throw new DomainException('Ongeldige overgang in de financiële registratie.');
        }
    }

    private static function amount(array $data, string $key): int
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]{0,11})\.([0-9]{2})$/D', $value, $parts)) {
            throw new DomainException('Vul een bedrag in met twee decimalen.');
        }
        return (int)$parts[1] * 100 + (int)$parts[2];
    }

    private static function text(array $data, string $key): void
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || trim($value) === '' || strlen($value) > 1024) {
            throw new DomainException('Vul de controle- of bewijsreferentie in.');
        }
    }
}
