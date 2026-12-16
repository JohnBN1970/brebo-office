<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

use Brebo\Office\Project\OfficeNativeProjectWriter;
use DomainException;
use PDO;

require_once dirname(__DIR__).'/Project/OfficeNativeProjectWriter.php';

/** Accepted CRM order evidence remains the responsibility of the CRM transfer service. */
final class OfficeCrmNativeProjectAdapter
{
    public function __construct(private readonly int $operatorId, private readonly bool $fromQuotation = false) {}

    public function __invoke(PDO $db,array $opportunity): int
    {
        $id=(int)($opportunity['id']??0);
        if($id<1) throw new DomainException('Invalid accepted opportunity');
        return OfficeNativeProjectWriter::create($db,$this->operatorId,trim((string)($opportunity['title']??'')),
            ($this->fromQuotation?'CRM-QUOTE-':'CRM-DIRECT-').$id,
            ($this->fromQuotation?'Geaccepteerde CRM-offerte':'Directe CRM-opdracht').'; projectvoorbereiding en vierogen-vrijgave vereist.');
    }
}
