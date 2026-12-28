<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

require_once __DIR__.'/OfficeCl204KozijnPhotoEvidence.php';

final class OfficeCl204KozijnPhotoTarget
{
    public static function resolve(
        ?array $opname,
        int $expectedRevision,
        string $position,
        string $category
    ): array {
        if ($opname === null) {
            throw new \DomainException('Opname ontbreekt.');
        }

        if (($opname['status'] ?? '') !== 'concept') {
            throw new \DomainException('Opname is niet bewerkbaar.');
        }

        if ($expectedRevision < 1 ||
            (int)($opname['revision'] ?? 0) !== $expectedRevision) {
            throw new \DomainException('Revisie gewijzigd.');
        }

        $id = (int)($opname['id'] ?? 0);
        $position = trim($position);

        OfficeCl204KozijnPhotoEvidence::title(
            $id, $position, $category
        );

        $matches = [];

        foreach (
            $opname['data']['kozijnopname']['kozijnen'] ?? []
            as $row
        ) {
            if (($row['positie'] ?? null) === $position) {
                $matches[] = $row;
            }
        }

        if (count($matches) !== 1) {
            throw new \DomainException(
                'Kozijnpositie niet eenduidig gevonden.'
            );
        }

        return [
            'opname_id' => $id,
            'revision' => $expectedRevision,
            'positie' => $position,
            'category' => $category
        ];
    }
}
