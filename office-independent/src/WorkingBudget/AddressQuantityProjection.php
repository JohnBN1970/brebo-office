<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use DomainException;

/** Read-only exact quantities per dwelling; never mutates the locked baseline. */
final class AddressQuantityProjection
{
    /** Consume the public recipe projection, not inaccessible kernel internals. */
    public static function fromRecipeProjection(array $recipe): array
    {
        $snapshot = $recipe['input']['dwelling_application'] ?? null;
        $required = $recipe['dwelling_breakdown']['required_quantities'] ?? null;
        if (!is_array($snapshot) || !is_array($required)) {
            throw new DomainException('Recept bevat geen controleerbare woningverdeling.');
        }
        return self::fromDwellingApplication(['snapshot' => $snapshot, 'line_required' => $required]);
    }

    public static function fromDwellingApplication(array $application): array
    {
        $snapshot = $application['snapshot'] ?? null;
        if (!is_array($snapshot) || ($snapshot['schema'] ?? null) !== 1
            || ($snapshot['mode'] ?? null) !== 'selection'
            || !is_array($snapshot['objects'] ?? null)
            || !is_array($application['line_required'] ?? null)) {
            throw new DomainException('Gecontroleerde woningselectie ontbreekt.');
        }
        $objects = $snapshot['objects'];
        if ($objects === [] || count($objects) > 500) {
            throw new DomainException('Woningselectie is leeg of te groot.');
        }
        $result = [];
        foreach ($objects as $key => $object) {
            if (!is_array($object) || !is_int($object['dwelling_id'] ?? null)
                || $object['dwelling_id'] < 1
                || (string)$key !== (string)$object['dwelling_id']
                || !is_string($object['dwelling_revision'] ?? null)
                || !preg_match('/^[a-f0-9]{64}$/D', $object['dwelling_revision'])) {
                throw new DomainException('Woningidentiteit of revisie ontbreekt.');
            }
            $result[$key] = [
                'dwelling_id' => $object['dwelling_id'],
                'dwelling_revision' => $object['dwelling_revision'],
                'lines' => [],
            ];
        }
        foreach ($application['line_required'] as $lineKey => $quantities) {
            if (!is_string($lineKey) || !preg_match('/^[A-Za-z0-9_-]{1,24}$/D', $lineKey)
                || !is_array($quantities) || count($quantities) !== count($result)) {
                throw new DomainException('Onvolledige woningregelverdeling.');
            }
            foreach ($result as $id => &$row) {
                $quantity = $quantities[$id] ?? null;
                if (!is_string($quantity)
                    || !preg_match('/^(?:0|[1-9][0-9]{0,7})\.[0-9]{4}$/D', $quantity)) {
                    throw new DomainException('Ongeldige of ontbrekende woningregelhoeveelheid.');
                }
                $row['lines'][$lineKey] = $quantity;
            }
            unset($row);
            foreach ($quantities as $id => $_) {
                if (!array_key_exists($id, $result)) {
                    throw new DomainException('Onbekende woning in regelverdeling.');
                }
            }
        }
        return array_values($result);
    }
}
