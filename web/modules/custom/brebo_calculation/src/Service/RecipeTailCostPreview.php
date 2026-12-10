<?php
declare(strict_types=1);

namespace Drupal\brebo_calculation\Service;

// Keep the existing preview API on the same standalone calculation kernel.
// Office-test deploys that kernel without depending on Drupal or web sources.
require_once dirname(__DIR__, 6) . '/office-independent/src/Calculation/OfficeCalcCommercialCalculator.php';
class_alias(\Brebo\Office\Calculation\OfficeCalcCommercialCalculator::class, __NAMESPACE__ . '\\RecipeTailCostPreview');
