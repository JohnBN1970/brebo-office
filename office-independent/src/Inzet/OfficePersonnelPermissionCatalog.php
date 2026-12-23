<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

final class OfficePersonnelPermissionCatalog
{
    public static function modules(): array
    {
        return [
            'crm' => [
                'label' => 'CRM en verkoop',
                'permissions' => [
                    'read' => 'Toegewezen dossiers inzien',
                    'read_all' => 'Alle dossiers inzien',
                    'edit' => 'Bevoegde dossiers bewerken',
                    'assign' => 'Dossiers toewijzen'
                ]
            ],
            'projects' => [
                'label' => 'Projecten',
                'permissions' => [
                    'create' => 'Project aanmaken'
                ]
            ],
            'finance' => [
                'label' => 'Financien',
                'permissions' => [
                    'read' => 'Inzien',
                    'draft_edit' => 'Concepten bewerken',
                    'bank_read' => 'Bankgegevens inzien'
                ]
            ],
            'stock' => [
                'label' => 'Magazijn',
                'permissions' => [
                    'read' => 'Inzien',
                    'count' => 'Voorraad tellen'
                ]
            ],
            'materials' => [
                'label' => 'Materialen',
                'permissions' => [
                    'read' => 'Inzien',
                    'import' => 'Importeren'
                ]
            ],
            'procurement' => [
                'label' => 'Inkoop',
                'permissions' => [
                    'read' => 'Inzien'
                ]
            ],
            'quality' => [
                'label' => 'Kwaliteit',
                'permissions' => [
                    'read' => 'Inzien'
                ]
            ],
            'risk' => [
                'label' => 'Risicomanagement',
                'permissions' => [
                    'read' => 'Inzien'
                ]
            ],
            'ai_knowledge' => [
                'label' => 'AI en kennismodel',
                'permissions' => [
                    'read' => 'Inzien',
                    'create' => 'Aanmaken',
                    'approve_own' => 'Eigen voorstellen goedkeuren'
                ]
            ],
            'marketing' => [
                'label' => 'Marketing',
                'permissions' => [
                    'read' => 'Inzien',
                    'edit' => 'Bewerken'
                ]
            ],
            'market_monitor' => [
                'label' => 'Marktmonitor',
                'permissions' => [
                    'read' => 'Inzien'
                ]
            ],
            'strategy' => [
                'label' => 'Strategie',
                'permissions' => [
                    'read' => 'Inzien',
                    'edit' => 'Bewerken'
                ]
            ]
        ];
    }

    public static function contains(
        string $module,
        string $permission
    ): bool {
        return isset(
            self::modules()[$module]['permissions'][$permission]
        );
    }
}
