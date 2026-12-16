<?php
declare(strict_types=1);
namespace Brebo\Office\Quotation;

use PDO;
use DomainException;

/** Read the registered, hash-verified version, never mutable draft sections. */
final class OfficeIssuedQuotationReader
{
    public function __construct(private readonly PDO $db) {}

    public function read(int $dealId,int $quotationId,int $version): array
    {
        if (min($dealId,$quotationId,$version)<1) throw new DomainException('Invalid quotation identity');
        require_once dirname(__DIR__).'/Crm/OfficeOrderNumbers.php';
        $q=$this->db->prepare('SELECT v.snapshot_json,v.snapshot_sha256,n.snapshot_sha256 AS registered_sha256,n.series_id,n.offer_revision,n.calculation_version
            FROM office_quotation_versions v
            JOIN office_quotations q ON q.id=v.quotation_id
            JOIN office_order_quotation_numbers n ON n.quotation_id=v.quotation_id AND n.quotation_version=v.version
            WHERE q.opportunity_id=? AND v.quotation_id=? AND v.version=?');
        $q->execute([$dealId,$quotationId,$version]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==1) throw new DomainException('Registered quotation version unavailable');
        $row=$rows[0];
        $raw=(string)$row['snapshot_json'];
        if (!hash_equals((string)$row['registered_sha256'],(string)$row['snapshot_sha256']) || !hash_equals((string)$row['snapshot_sha256'],hash('sha256',$raw))) {
            throw new DomainException('Quotation snapshot integrity failure');
        }
        $snapshot=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if (!is_array($snapshot)) throw new DomainException('Invalid quotation snapshot');
        return [
            'number'=>\Brebo\Office\Crm\OfficeOrderNumbers::format('O',(int)$row['series_id'],(int)$row['offer_revision']),
            'quotation_id'=>$quotationId,'quotation_version'=>$version,
            'calculation_version'=>(int)$row['calculation_version'],
            'snapshot'=>$snapshot,'snapshot_sha256'=>$row['snapshot_sha256'],
        ];
    }
}
