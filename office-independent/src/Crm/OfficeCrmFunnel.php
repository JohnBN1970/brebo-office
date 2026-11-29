<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

/**
 * One commercial pipeline. A lead is qualified into an existing/new prospect
 * relation; customer is a relation role, not a second person record.
 * Recording work (opname) is optional and never a blocking funnel stage.
 */
final class OfficeCrmFunnel {
    public const STAGES = [
        'prospect' => 'Intake',
        'opportunity' => 'Calculatie',
        'proposal' => 'Offerte',
        'negotiation' => 'Onderhandeling',
        'onhold' => 'Onhold',
        'won' => 'Gegund',
        'lost' => 'Verloren',
        'lead' => 'Lead (historisch)',
    ];
    public const NEXT = [
        'lead' => ['prospect', 'lost'],
        'prospect' => ['opportunity', 'proposal', 'onhold', 'lost'],
        'opportunity' => ['proposal', 'onhold', 'lost'],
        'proposal' => ['opportunity', 'negotiation', 'onhold', 'won', 'lost'],
        'negotiation' => ['opportunity', 'proposal', 'onhold', 'won', 'lost'],
        'onhold' => ['prospect', 'opportunity', 'proposal', 'negotiation', 'lost'],
        'won' => [],
        'lost' => [],
    ];
    public static function canTransition(string $from, string $to): bool {
        return in_array($to, self::NEXT[$from] ?? [], true);
    }
    public static function normalizeView(string $view): string {
        return in_array($view, ['kanban', 'list', 'calendar'], true) ? $view : 'kanban';
    }
    public static function label(string $stage): string {
        return self::STAGES[$stage] ?? 'Onbekend';
    }
}
