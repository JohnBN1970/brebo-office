<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

use PDO;
use DomainException;

final class OfficeOrderNumbers
{
    // Do not change this v1 checksum: deployment migrates quotation_id in a
    // separate, reviewed v2 step after the existing C/G identities are loaded.
    public const SCHEMA = <<<'SQL'
CREATE TABLE IF NOT EXISTS office_order_number_series (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    calculation_id BIGINT UNSIGNED NULL UNIQUE,
    direct_project_id BIGINT UNSIGNED NULL UNIQUE,
    CHECK ((calculation_id IS NULL) <> (direct_project_id IS NULL))
) ENGINE=InnoDB
SQL;

    public static function format(string $kind,int $series,int $revision): string
    {
        if (!in_array($kind,['C','O','G'],true) || min($series,$revision)<1) {
            throw new DomainException('Ongeldige opdrachtidentiteit.');
        }
        return sprintf('%s-%06d-%02d',$kind,$series,$revision);
    }

    public static function reserve(PDO $db,string $source,int $id): void
    {
        if (!$db->inTransaction() || $id<1 || !in_array($source,['calculation_id','direct_project_id'],true)) {
            throw new DomainException('Transactie en geldige bron vereist.');
        }
        $insert=$db->prepare("INSERT INTO office_order_number_series ($source) VALUES (?)");
        $insert->execute([$id]);
    }

    public static function calculation(PDO $db,int $draft): ?string
    {
        $q=$db->prepare('SELECT s.id,COALESCE(MAX(v.version_no),1) AS revision
            FROM office_calc_crm_drafts d JOIN office_order_number_series s ON s.calculation_id=d.calculation_id
            LEFT JOIN calculations c ON c.office_calculation_id=d.calculation_id
            LEFT JOIN calculation_versions v ON v.calculation_id=c.id WHERE d.id=? GROUP BY s.id');
        $q->execute([$draft]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        return $row ? self::format('C',(int)$row['id'],(int)$row['revision']) : null;
    }

    public static function reserveQuotation(PDO $db,int $quotationId): void
    {
        if (!$db->inTransaction() || $quotationId<1) {
            throw new DomainException('Transactie en geldige offerte vereist.');
        }
        // The v2 schema permits exactly one source per allocated series row.
        $q=$db->prepare('INSERT INTO office_order_number_series (quotation_id) VALUES (?)');
        $q->execute([$quotationId]);
    }

    public static function quotation(PDO $db,int $quotationId,int $version): ?string
    {
        if ($quotationId < 1 || $version < 1) {
            throw new DomainException('Ongeldige offerteversie.');
        }
        $q=$db->prepare('SELECT s.id FROM office_order_number_series s JOIN office_quotation_versions v ON v.quotation_id=s.quotation_id WHERE s.quotation_id=? AND v.version=?');
        $q->execute([$quotationId,$version]);
        $series=$q->fetchColumn();
        return $series===false ? null : self::format('O',(int)$series,$version);
    }

    public static function directAward(PDO $db,int $project): ?string
    {
        $q=$db->prepare('SELECT id FROM office_order_number_series WHERE direct_project_id=?');
        $q->execute([$project]);
        $series=$q->fetchColumn();
        return $series===false ? null : self::format('G',(int)$series,1);
    }
}
