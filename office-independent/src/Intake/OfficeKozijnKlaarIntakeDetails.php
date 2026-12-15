<?php
declare(strict_types=1);

namespace Brebo\Office\Intake;

use InvalidArgumentException;

/**
 * Versioned Kozijn Klaar detail contract for a trusted intake caller.
 * This is not a public endpoint, a measurement certificate or a pricing policy.
 * No contact/address fields, uploads, customer-supplied totals or prices.
 */
final class OfficeKozijnKlaarIntakeDetails
{
    public const SOURCE = 'kozijnklaar';
    public const VERSION = 'kozijnklaar-intake-v1';
    public const QUESTIONNAIRE = 'klikvoordeel-demo-v1';
    public const MAX_DESIGNS = 30;
    // Dedicated future transport must explicitly enforce its own limit.
    // The existing 8 KiB generic HTTP receiver is deliberately unchanged.
    public const MAX_DETAIL_BYTES = 32768;

    private const LAYOUTS = [
        'kozijn' => ['fixed', 'two', 'turn', 'three'],
        'raam' => ['fixed', 'turn', 'two'],
        'deur' => ['panel', 'half', 'glazed'],
        'schuifpui' => ['slide', 'slide3'],
    ];
    private const QUESTIONS = ['dimensions', 'photos', 'combined', 'flexible', 'clear'];

    private static function exact(array $value, array $keys): void
    {
        if (count($value) !== count($keys) || array_diff(array_keys($value), $keys) !== []) {
            throw new InvalidArgumentException('kozijnklaar_fields_invalid');
        }
    }

    private static function integer(mixed $value, int $min, int $max): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException('kozijnklaar_integer_invalid');
        }
        return $value;
    }

    private static function choice(mixed $value, array $allowed): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new InvalidArgumentException('kozijnklaar_choice_invalid');
        }
        return $value;
    }

    private static function text(mixed $value, int $max, bool $multiline = false): string
    {
        if (!is_string($value) || strlen($value) > $max * 4
            || preg_match('/\A.{0,'.$max.'}\z/usD', $value) !== 1) {
            throw new InvalidArgumentException('kozijnklaar_text_invalid');
        }
        // Reject controls, including NUL, but allow ordinary textarea whitespace.
        $check = $multiline ? str_replace(["\r", "\n", "\t"], '', $value) : $value;
        if (preg_match('/\p{C}/u', $check) !== 0) {
            throw new InvalidArgumentException('kozijnklaar_text_invalid');
        }
        return $value;
    }

    /** Normalize key order, preserve explicit unanswered values and design order. */
    public static function normalize(array $details): array
    {
        self::exact($details, ['version', 'designs', 'benefit', 'situation', 'notes']);
        if ($details['version'] !== self::VERSION
            || !is_array($details['designs']) || !array_is_list($details['designs'])
            || count($details['designs']) < 1 || count($details['designs']) > self::MAX_DESIGNS
            || !is_array($details['benefit'])) {
            throw new InvalidArgumentException('kozijnklaar_details_invalid');
        }
        $ids = [];
        $designs = [];
        foreach ($details['designs'] as $design) {
            if (!is_array($design)) {
                throw new InvalidArgumentException('kozijnklaar_design_invalid');
            }
            self::exact($design, ['id', 'product', 'width_mm', 'height_mm', 'material', 'layout', 'color', 'quantity', 'location']);
            $id = self::integer($design['id'], 1, 2147483647);
            if (isset($ids[$id])) {
                throw new InvalidArgumentException('kozijnklaar_design_duplicate');
            }
            $ids[$id] = true;
            $product = self::choice($design['product'], array_keys(self::LAYOUTS));
            $designs[] = [
                'id' => $id,
                'product' => $product,
                'width_mm' => self::integer($design['width_mm'], 400, 6000),
                'height_mm' => self::integer($design['height_mm'], 400, 3500),
                'material' => self::choice($design['material'], ['Nog te bepalen', 'Kunststof', 'Aluminium', 'Hout']),
                'layout' => self::choice($design['layout'], self::LAYOUTS[$product]),
                'color' => self::choice($design['color'], ['wit', 'antraciet', 'zwart', 'creme']),
                'quantity' => self::integer($design['quantity'], 1, 100),
                'location' => self::text($design['location'], 60),
            ];
        }
        $benefit = $details['benefit'];
        self::exact($benefit, ['version', 'answers']);
        if ($benefit['version'] !== self::QUESTIONNAIRE || !is_array($benefit['answers'])) {
            throw new InvalidArgumentException('kozijnklaar_questionnaire_invalid');
        }
        self::exact($benefit['answers'], self::QUESTIONS);
        $answers = [];
        foreach (self::QUESTIONS as $key) {
            $value = $benefit['answers'][$key];
            $answers[$key] = $value === null ? null : self::choice($value, ['yes', 'no', 'unknown']);
        }
        return [
            'version' => self::VERSION,
            'designs' => $designs,
            'benefit' => ['version' => self::QUESTIONNAIRE, 'answers' => $answers],
            'situation' => self::choice($details['situation'], ['Bestaande woning', 'Nieuwbouw', 'Nog te bepalen']),
            'notes' => self::text($details['notes'], 500, true),
        ];
    }

    /**
     * Canonical, immutable JSON storage. Exact integer arithmetic in mm².
     * A 64-bit PHP runtime is required (maximum total 63 billion mm²).
     */
    public static function storageJson(array $details): string
    {
        if (PHP_INT_SIZE < 8) {
            throw new \LogicException('kozijnklaar_requires_64_bit');
        }
        $value = self::normalize($details);
        $totalArea = 0;
        $totalQuantity = 0;
        foreach ($value['designs'] as $design) {
            $totalQuantity += $design['quantity'];
            $totalArea += $design['width_mm'] * $design['height_mm'] * $design['quantity'];
        }
        $value['server_totals'] = [
            'design_count' => count($value['designs']),
            'quantity' => $totalQuantity,
            'indicative_area_mm2' => $totalArea,
        ];
        // Answers are evidence for future review; no financial value is awarded.
        $value['benefit_review'] = 'not_assessed';
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > self::MAX_DETAIL_BYTES) {
            throw new InvalidArgumentException('kozijnklaar_details_too_large');
        }
        return $json;
    }
}
