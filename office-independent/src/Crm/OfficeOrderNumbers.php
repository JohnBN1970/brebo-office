<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

use PDO;
use DomainException;

final class OfficeOrderNumbers
{
    // The deployed v1 table remains unchanged. Quotation identifiers live in
    // a separate one-to-one binding table but reserve the same global sequence.
    public const SCHEMA = <<<'SQL'
CREATE TABLE IF NOT EXISTS office_order_number_series (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    calculation_id BIGINT UNSIGNED NULL UNIQUE,
    direct_project_id BIGINT UNSIGNED NULL UNIQUE,
    CHECK ((calculation_id IS NULL) <> (direct_project_id IS NULL))
) ENGINE=InnoDB
SQL;

    public const QUOTATION_SCHEMA = <<<'SQL'
CREATE TABLE IF NOT EXISTS office_order_quotation_numbers (
    quotation_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    series_id BIGINT UNSIGNED NOT NULL UNIQUE,
    CONSTRAINT fk_office_quote_number_series FOREIGN KEY (series_id)
      REFERENCES office_order_number_series(id)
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
        $exists=$db->prepare('SELECT series_id FROM office_order_quotation_numbers WHERE quotation_id=?');
        $exists->execute([$quotationId]);
        if ($exists->fetchColumn()!==false) return;
        $db->exec('INSERT INTO office_order_number_series (calculation_id,direct_project_id) VALUES (NULL,NULL)');
        $seriesId=(int)$db->lastInsertId();
        $save=$db->prepare('INSERT INTO office_order_quotation_numbers (quotation_id,series_id) VALUES (?,?)');
        $save->execute([$quotationId,$seriesId]);
    }

    public static function quotation(PDO $db,int $quotationId,int $version): ?string
    {
        if ($quotationId < 1 || $version < 1) {
            throw new DomainException('Ongeldige offerteversie.');
        }
        $q=$db->prepare('SELECT n.series_id FROM office_order_quotation_numbers n WHERE n.quotation_id=?');
        $q->execute([$quotationId]);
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
