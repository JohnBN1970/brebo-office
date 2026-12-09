<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;

/**
 * Persist one reviewed recipe material line through the existing canonical Calc
 * repository. No parallel tables and no unreviewed browser-supplied prices.
 * Caller must provide its authenticated actor, rights callback and revision.
 */
final class OfficeCalcRecipeMaterialWriter
{
    public function __construct(
        private readonly OfficeCalcCrmDraftLineRepository $lines,
        private readonly OfficeCalcDraftMaterialSource $materials
    ) {}

    public function save(
        int $draftId,
        int $actorId,
        string $lineId,
        string $expectedRevision,
        callable $canManageOpportunity,
        int $supplierArticleId,
        int $priceId,
        string $date,
        string $purchaseQuantity,
        string $expectedUnit,
        ?int $buildingElementId = null,
        ?int $buildingElementRevision = null,
        ?int $sourceBuildingId = null
    ): void {
        if ($draftId < 1 || $actorId < 1 || $supplierArticleId < 1 || $priceId < 1
            || !preg_match('/^[a-zA-Z0-9_-]{1,60}$/D', $lineId)
            || !preg_match('/^[0-9]{1,6}(?:\.[0-9]{1,4})?$/D', $purchaseQuantity)
            || !extension_loaded('bcmath') || bccomp($purchaseQuantity, '0', 4) <= 0
            || trim($expectedRevision) === '') {
            throw new DomainException('Ongeldige receptregel of revisie.');
        }
        // This is the existing catalog adapter: verifies read access, active price
        // version, source document/import and supplier article.
        $source = $this->materials->choose((string) $actorId, $supplierArticleId, $priceId, $date);
        if ($source['unit'] !== $expectedUnit) {
            throw new DomainException('Recept- en cataloguseenheid verschillen.');
        }
        $this->lines->save(
            $draftId, $actorId, $lineId, 'material', $source['description'],
            1, 0, null, $canManageOpportunity, $expectedRevision,
            'Receptmateriaal gecontroleerd: '.$source['source_reference'],
            $purchaseQuantity, $source['unit_price'], $source['unit'], $source,
            null, null, null, $buildingElementId, $buildingElementRevision, $sourceBuildingId
        );
    }
}
