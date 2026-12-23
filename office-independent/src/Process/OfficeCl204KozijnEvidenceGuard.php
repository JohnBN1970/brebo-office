<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

final class OfficeCl204KozijnEvidenceGuard
{
    public static function protect(
        array $previous,
        array $next
    ): array {
        $photos = $previous['kozijn_fotobewijs'] ?? [];

        if (!is_array($photos)) {
            throw new \RuntimeException(
                'Ongeldige bestaande fotoregistratie'
            );
        }

        // Evidence can only originate from the
        // dedicated document upload service.
        unset($next['kozijn_fotobewijs']);

        if ($photos !== []) {
            $next['kozijn_fotobewijs'] = $photos;
        }

        $positions = [];

        foreach (
            $next['kozijnopname']['kozijnen'] ?? []
            as $row
        ) {
            $position = $row['positie'] ?? '';

            if (is_string($position)
                && trim($position) !== '') {
                $positions[] = trim($position);
            }
        }

        foreach ($photos as $photo) {
            $position = $photo['positie'] ?? null;

            if (!is_string($position)
                || !in_array($position, $positions, true)) {
                throw new \InvalidArgumentException(
                    'Kozijnpositie met fotobewijs mag '
                    . 'niet worden verwijderd of hernummerd.'
                );
            }
        }

        $before = $previous['kozijnopname'] ?? [];
        $after = $next['kozijnopname'] ?? [];

        $oldSignature = $before['ondertekening'] ?? [];

        unset($before['ondertekening']);
        unset($after['ondertekening']);

        if (($oldSignature['akkoord_opname'] ?? '') === 'Ja'
            && $before !== $after) {

            $next['kozijnopname']['ondertekening'] = [
                'naam_ondertekenaar' => '',
                'datum_ondertekening' => '',
                'akkoord_opname' => 'Nee',
                'handtekening' => '[]'
            ];
        }

        return $next;
    }
}
