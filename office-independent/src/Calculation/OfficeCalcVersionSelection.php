<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use DomainException;
use PDO;

/**
 * Native version numbers are stable identifiers, not source chronology.
 * An external history version is read-only evidence, never the active
 * editable/quotable calculation merely because it was discovered later.
 */
final class OfficeCalcVersionSelection
{
    public const EXTERNAL_HISTORY = 'external_history';
    public const EXTERNAL_CONFIRMED = 'external_confirmed';

    public static function current(PDO $db,int $nativeCalculationId):?array
    {
        if ($nativeCalculationId<1) throw new DomainException('Calculatie-identiteit ontbreekt.');
        $q=$db->prepare("SELECT * FROM calculation_versions
            WHERE calculation_id=? AND status<>'external_history'
            ORDER BY version_no DESC LIMIT 1");
        $q->execute([$nativeCalculationId]);
        return $q->fetch(PDO::FETCH_ASSOC)?:null;
    }

    /** Caller owns the existing CRM draft/calculation transaction and row lock. */
    public static function nextNumber(PDO $db,int $nativeCalculationId):int
    {
        if (!$db->inTransaction()||$nativeCalculationId<1) throw new DomainException('Calculatietransactie vereist.');
        $q=$db->prepare('SELECT COALESCE(MAX(version_no),0) FROM calculation_versions WHERE calculation_id=?');
        $q->execute([$nativeCalculationId]);
        $max=(int)$q->fetchColumn();
        if ($max<0||$max>=2147483647) throw new DomainException('Calculatieversienummer buiten bereik.');
        return $max+1;
    }

    /** No new empty draft in an archive-only calculation. */
    public static function initialNumber(PDO $db,int $nativeCalculationId):int
    {
        $q=$db->prepare('SELECT 1 FROM calculation_versions WHERE calculation_id=? LIMIT 1');
        $q->execute([$nativeCalculationId]);
        if ($q->fetchColumn()!==false) throw new DomainException('Historische calculatie vereist een expliciet vrijgegeven actuele versie.');
        return 1;
    }
}
