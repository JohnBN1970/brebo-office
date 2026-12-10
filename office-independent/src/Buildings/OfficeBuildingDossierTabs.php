<?php
declare(strict_types=1);

namespace Brebo\Office\Buildings;

/** Select only a visible dossier page; existing deep links remain functional. */
final class OfficeBuildingDossierTabs
{
    public static function select(array $available, array $query): string
    {
        if (isset($query['opname_id']) && isset($available['opnames'])) return 'opnames';
        if (isset($query['pdok_q']) && isset($available['locatie'])) return 'locatie';
        $tab=$query['tab']??null;
        return is_string($tab) && isset($available[$tab]) ? $tab : 'overzicht';
    }
}
