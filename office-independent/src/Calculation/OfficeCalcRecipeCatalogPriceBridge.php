<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;
require_once __DIR__.'/OfficeCalcMaterialPricePreview.php';

/**
 * Bridge the existing reviewed Office material catalogue into recipe cost previews.
 * Reuses OfficeCalcDraftMaterialSource::choose (rights, validity and price-version checks).
 * Catalogue prices are per usage unit, never silently treated as package prices.
 */
final class OfficeCalcRecipeCatalogPriceBridge
{
    public function __construct(private readonly OfficeCalcDraftMaterialSource $source) {}

    public function preview(string $actor, string $date, array $takeoffLines, array $selections): array
    {
        $prices = [];
        foreach ($takeoffLines as $line) {
            $code = $line['code'] ?? null;
            $selection = is_string($code) ? ($selections[$code] ?? null) : null;
            if (!is_array($selection)
                || !is_int($selection['supplier_article_id'] ?? null)
                || !is_int($selection['price_id'] ?? null)) {
                throw new DomainException('Kies voor iedere receptregel een gecontroleerd catalogusartikel.');
            }
            $article = $this->source->choose($actor, $selection['supplier_article_id'], $selection['price_id'], $date);
            if (($line['unit'] ?? null) !== $article['unit']) {
                throw new DomainException('Recepteenheid komt niet overeen met de cataloguseenheid.');
            }
            $prices[$code] = [
                'approved' => true,
                'basis' => 'consumption_unit',
                'currency' => 'EUR',
                'unit_price' => $article['unit_price'],
                'source_reference' => $article['source_reference'],
            ];
        }
        return OfficeCalcMaterialPricePreview::calculate($takeoffLines, $prices);
    }
}
