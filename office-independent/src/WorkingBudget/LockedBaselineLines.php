<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use RuntimeException;

/**
 * Read-only bridge from the canonical, locked Calc->CRM baseline.
 * Deliberately does not invent actuals, commitments, or approved changes.
 * Consumers must join authoritative Office sources separately.
 */
final class LockedBaselineLines
{
    public function __construct(private readonly PDO $db) {}

    public function forProject(int $projectId): ?array
    {
        if ($projectId < 1) {
            throw new \InvalidArgumentException('Invalid Office project ID.');
        }
        $statement = $this->db->prepare(
            'SELECT b.id, b.version_number, b.locked_at
             FROM office_calc_crm_acceptance_transfers t
             INNER JOIN office_calc_work_budget_baselines b ON b.acceptance_transfer_id = t.id
             WHERE t.office_project_id = :project
             ORDER BY b.version_number DESC, b.id DESC LIMIT 1'
        );
        $statement->execute(['project' => $projectId]);
        $baseline = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($baseline)) {
            return null;
        }
        if (empty($baseline['locked_at'])) {
            throw new RuntimeException('Baseline is not locked.');
        }
        // Optional additive v2 fields. Old installations remain readable until
        // the Office-test migration is explicitly applied.
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $columns = $this->db->query('PRAGMA table_info(office_calc_work_budget_lines)')->fetchAll(PDO::FETCH_ASSOC);
            $columns = array_column($columns, 'name');
        } else {
            $columns = $this->db->query(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS " .
                "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'office_calc_work_budget_lines'"
            )->fetchAll(PDO::FETCH_COLUMN);
        }
        $decimalFields = ['quantity_decimal', 'unit_cost_decimal', 'budget_decimal'];
        $available = count(array_intersect($decimalFields, $columns)) === count($decimalFields);
        $selection = 'source_line_id, cost_type, quantity, unit_cost_cents, budget_cents, activity_ref';
        if ($available) {
            $selection .= ', quantity_decimal, unit_cost_decimal, budget_decimal';
        }
        $statement = $this->db->prepare(
            'SELECT '.$selection.' FROM office_calc_work_budget_lines WHERE baseline_id = :baseline ORDER BY id'
        );
        $statement->execute(['baseline' => $baseline['id']]);
        $lines = [];
        $seen = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $line) {
            $type = (string) $line['cost_type'];
            if (!in_array($type, ['labor', 'material', 'equipment', 'subcontract', 'other'], true)) {
                throw new RuntimeException('Unknown baseline cost type.');
            }
            $source = (string) $line['source_line_id'];
            if ($source === '' || isset($seen[$source])) {
                throw new RuntimeException('Missing or duplicate source line ID.');
            }
            $seen[$source] = true;
            $raw = (string) $line['budget_cents'];
            if (!preg_match('/^(0|[1-9][0-9]*)$/D', $raw)) {
                throw new RuntimeException('Invalid baseline amount.');
            }
            $amount = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if (!is_int($amount)) {
                throw new RuntimeException('Baseline amount overflow.');
            }
            foreach (['quantity', 'unit_cost_cents'] as $numericField) {
                $numericRaw = (string) $line[$numericField];
                if (!preg_match('/^(0|[1-9][0-9]*)(?:\.[0-9]{1,4})?$/D', $numericRaw, $parts)
                    || filter_var($parts[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
                    throw new RuntimeException('Invalid baseline quantity or unit price.');
                }
            }
            if ($available && $line['quantity_decimal'] !== null) {
                foreach ($decimalFields as $field) {
                    if (!is_string($line[$field]) || !preg_match('/^(?:0|[1-9][0-9]{0,17})(?:\\.[0-9]{1,4})?$/D', $line[$field])) {
                        throw new RuntimeException('Invalid decimal baseline field: '.$field);
                    }
                }
            }
            $lines[] = [
                'code' => $source,
                'cost_type' => $type,
                'activity_ref' => $line['activity_ref'],
                'baseline_cents' => $amount,
                // PDO MySQL returns DECIMAL as strings. Preserve fractional values;
                // integral legacy values keep the existing integer contract.
                'quantity' => self::numericValue((string)$line['quantity']),
                'unit_cost_cents' => self::numericValue((string)$line['unit_cost_cents']),
                'quantity_decimal' => $available ? $line['quantity_decimal'] : null,
                'unit_cost_decimal' => $available ? $line['unit_cost_decimal'] : null,
                'budget_decimal' => $available ? $line['budget_decimal'] : null,
            ];
        }
        require_once __DIR__.'/LockedBaselineExecutionReader.php';
        $execution=(new LockedBaselineExecutionReader($this->db))->forBaseline($projectId,(int)$baseline['id'],$lines);
        $executionRows=$execution===null?[]:\Brebo\Office\Calculation\OfficeCalcExecutionSnapshot::rowsById($execution);
        foreach ($lines as &$line) {
            $sourceId=$execution['financial_line_sources'][$line['code']]??null;
            $line['execution']=$sourceId===null?null:($executionRows[$sourceId]??null);
        }
        unset($line);
        return [
            'project_id' => $projectId,
            'baseline_id' => (int) $baseline['id'],
            'version_number' => (int) $baseline['version_number'],
            'locked_at' => $baseline['locked_at'],
            'currency' => 'EUR',
            'vat_basis' => 'excluding',
            'lines' => $lines,
            'execution_snapshot' => $execution,
        ];
    }

    private static function numericValue(string $value): int|string
    {
        return preg_match('/^(0|[1-9][0-9]*)(?:\.0+)?$/D', $value, $parts)
            ? (int)$parts[1] : $value;
    }
}
