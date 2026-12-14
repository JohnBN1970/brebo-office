<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

/** Presentation only: canonical entries retain their original order and amounts. */
final class OfficeCalcGridRecipeRows
{
    public static function group(array $entries, array $groups): array
    {
        $membership = [];
        $recipes = [];
        foreach ($groups as $group) {
            $id = (string)$group['instance_id'];
            $recipes[$id] = ['name'=>(string)$group['name'], 'count'=>count($group['canonical_lines'])];
            foreach ($group['canonical_lines'] as $line) {
                $lineId = (string)$line['line_id'];
                // A duplicate or ambiguous membership must not hide a cost row.
                $membership[$lineId] = array_key_exists($lineId, $membership) ? null : $id;
            }
        }
        $result = [];
        $sequence = 0;
        $index = 0;
        $size = count($entries);
        while ($index < $size) {
            $entry = $entries[$index];
            $id = isset($entry['line']) ? ($membership[(string)$entry['line']['line_id']] ?? null) : null;
            if ($id === null || !isset($entry['line']['direct_total'])) {
                $result[] = $entry;
                ++$index;
                continue;
            }
            $path = $entry['path'];
            $block = [];
            $total = '0.00000000';
            $token = 'recipe-'.(++$sequence);
            do {
                $member = $entries[$index++];
                $member['recipe_token'] = $token;
                $block[] = $member;
                $total = bcadd($total, (string)$member['line']['direct_total'], 8);
                $next = $entries[$index] ?? null;
            } while (isset($next['line']['direct_total'])
                && ($membership[(string)$next['line']['line_id']] ?? null) === $id
                && $next['path'] === $path);
            $result[] = ['recipe'=>[
                'instance_id'=>$id,
                'name'=>$recipes[$id]['name'],
                'token'=>$token,
                'count'=>count($block),
                'partial'=>count($block)!==$recipes[$id]['count'],
                'direct_total'=>$total,
            ], 'path'=>$path];
            foreach ($block as $member) $result[] = $member;
        }
        return $result;
    }
}
