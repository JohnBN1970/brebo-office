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
            LEFT JOIN calculation_versions v ON v.calculation_id=c.id AND v.status<>\'external_history\' WHERE d.id=? GROUP BY s.id');
        $q->execute([$draft]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        return $row ? self::format('C',(int)$row['id'],(int)$row['revision']) : null;
    }

    public const QUOTATION_SCHEMA = <<<'SQL'
CREATE TABLE IF NOT EXISTS office_order_quotation_numbers (
    quotation_id BIGINT UNSIGNED NOT NULL,
    quotation_version INT UNSIGNED NOT NULL,
    series_id BIGINT UNSIGNED NOT NULL,
    offer_revision INT UNSIGNED NOT NULL,
    calculation_version INT UNSIGNED NOT NULL,
    snapshot_sha256 CHAR(64) NOT NULL,
    PRIMARY KEY (quotation_id,quotation_version),
    UNIQUE KEY uq_offer_number (series_id,offer_revision),
    FOREIGN KEY (series_id) REFERENCES office_order_number_series(id)
) ENGINE=InnoDB
SQL;

    public static function reserveQuotation(PDO $db,int $quotationId,int $version,int $dealId): string
    {
        if (!$db->inTransaction() || min($quotationId,$version,$dealId)<1) {
            throw new DomainException('Transactie en geldige offerteversie vereist.');
        }
        $lock=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? ' FOR UPDATE' : '';
        $source=$db->prepare("SELECT s.id,b.calculation_version,b.cost_json,b.cost_sha256,
                c.id AS native_id,v.id AS version_id,q.snapshot_json,q.snapshot_sha256
            FROM office_quotation_budget_bindings b
            JOIN office_quotation_versions q ON q.quotation_id=b.quotation_id AND q.version=b.quotation_version
            JOIN office_calc_crm_drafts d ON d.id=b.draft_id AND d.opportunity_id=b.opportunity_id
            JOIN calculations c ON c.office_calculation_id=d.calculation_id
            JOIN calculation_versions v ON v.calculation_id=c.id AND v.version_no=b.calculation_version
            JOIN office_order_number_series s ON s.calculation_id=d.calculation_id
            WHERE b.quotation_id=? AND b.quotation_version=? AND b.opportunity_id=?".$lock);
        $source->execute([$quotationId,$version,$dealId]);
        $rows=$source->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==1) throw new DomainException('Unieke calculatiegrondslag ontbreekt.');
        $row=$rows[0];
        $cost=json_decode($row['cost_json'],true,512,JSON_THROW_ON_ERROR);
        if (!hash_equals($row['cost_sha256'],hash('sha256',$row['cost_json']))
            || (int)($cost['native_calculation_id']??0)!==(int)$row['native_id']
            || (int)($cost['native_version_id']??0)!==(int)$row['version_id']) {
            throw new DomainException('De vastgelegde calculatieversie komt niet overeen.');
        }
        if (!hash_equals((string)$row['snapshot_sha256'],hash('sha256',(string)$row['snapshot_json']))) throw new DomainException('Offerte-inhoud gewijzigd.');
        $series=(int)$row['id'];
        $existing=$db->prepare('SELECT series_id,offer_revision,calculation_version,snapshot_sha256 FROM office_order_quotation_numbers WHERE quotation_id=? AND quotation_version=?'.$lock);
        $existing->execute([$quotationId,$version]);
        if ($entry=$existing->fetch(PDO::FETCH_ASSOC)) {
            if (!hash_equals((string)$entry['snapshot_sha256'],(string)$row['snapshot_sha256']) || (int)$entry['series_id']!==$series || (int)$entry['calculation_version']!==(int)$row['calculation_version']) throw new DomainException('Offertebron gewijzigd.');
            return self::format('O',$series,(int)$entry['offer_revision']);
        }
        $last=$db->prepare('SELECT offer_revision FROM office_order_quotation_numbers WHERE series_id=? ORDER BY offer_revision DESC LIMIT 1'.$lock);
        $last->execute([$series]);
        $revision=(int)$last->fetchColumn()+1;
        $write=$db->prepare('INSERT INTO office_order_quotation_numbers (quotation_id,quotation_version,series_id,offer_revision,calculation_version,snapshot_sha256) VALUES (?,?,?,?,?,?)');
        $write->execute([$quotationId,$version,$series,$revision,$row['calculation_version'],$row['snapshot_sha256']]);
        return self::format('O',$series,$revision);
    }

    public static function quotation(PDO $db,int $quotationId,int $version): ?string
    {
        $q=$db->prepare('SELECT series_id,offer_revision FROM office_order_quotation_numbers WHERE quotation_id=? AND quotation_version=?');
        $q->execute([$quotationId,$version]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        return $row ? self::format('O',(int)$row['series_id'],(int)$row['offer_revision']) : null;
    }

    /** Exact historical number lookup; caller must enforce Deal read access. */
    public static function findQuotation(PDO $db,string $number,int $dealId): ?array
    {
        if ($dealId<1 || !preg_match('/^O-([0-9]{6,18})-([0-9]{2,9})$/D',$number,$m)) return null;
        $series=(int)$m[1]; $revision=(int)$m[2];
        if (min($series,$revision)<1 || self::format('O',$series,$revision)!==$number) return null;
        $q=$db->prepare('SELECT n.quotation_id,n.quotation_version,n.calculation_version,s.calculation_id,
                q.opportunity_id,t.office_project_id
            FROM office_order_quotation_numbers n
            JOIN office_order_number_series s ON s.id=n.series_id
            JOIN office_quotations q ON q.id=n.quotation_id
            LEFT JOIN office_deal_accepted_quotation_basis a ON a.quotation_id=n.quotation_id
                AND a.quotation_version=n.quotation_version AND a.calculation_id=s.calculation_id
                AND a.calculation_version=n.calculation_version
            LEFT JOIN office_calc_crm_acceptance_transfers t ON t.id=a.transfer_id
                AND t.crm_opportunity_id=q.opportunity_id
            WHERE n.series_id=? AND n.offer_revision=? AND q.opportunity_id=?');
        $q->execute([$series,$revision,$dealId]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==1) return null;
        $row=$rows[0];
        $row['quotation_number']=$number;
        $row['calculation_number']=self::format('C',$series,(int)$row['calculation_version']);
        return $row;
    }

    public static function directAward(PDO $db,int $project): ?string
    {
        $q=$db->prepare('SELECT id FROM office_order_number_series WHERE direct_project_id=?');
        $q->execute([$project]);
        $series=$q->fetchColumn();
        return $series===false ? null : self::format('G',(int)$series,1);
    }
}
