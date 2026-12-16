<?php
declare(strict_types=1);

/** Pure draft model; persistence and dossier authorization belong to Office services. */
final class OfficeReportDraft
{
    private const TYPES = ['text', 'photo', 'annotation', 'table', 'chart', 'risk_matrix', 'cost_estimate', 'page_break'];
    private array $chapters = [];

    public function addChapter(string $id, string $title): void
    {
        if (trim($id) === '' || trim($title) === '' || isset($this->chapters[$id])) {
            throw new InvalidArgumentException('Invalid or duplicate chapter.');
        }
        $this->chapters[$id] = ['id' => $id, 'title' => $title, 'blocks' => []];
    }

    public function addBlock(string $chapterId, string $id, string $type, array $data): void
    {
        if (!isset($this->chapters[$chapterId]) || trim($id) === '' || !in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Invalid report block.');
        }
        foreach ($this->chapters as $chapter) {
            foreach ($chapter['blocks'] as $block) {
                if ($block['id'] === $id) {
                    throw new InvalidArgumentException('Duplicate block.');
                }
            }
        }
        $this->chapters[$chapterId]['blocks'][] = ['id' => $id, 'type' => $type, 'data' => $data];
    }

    public function updateBlock(string $chapterId, string $id, array $data): void
    {
        $index = $this->blockIndex($chapterId, $id);
        $this->chapters[$chapterId]['blocks'][$index]['data'] = $data;
    }

    public function removeBlock(string $chapterId, string $id): void
    {
        $index = $this->blockIndex($chapterId, $id);
        array_splice($this->chapters[$chapterId]['blocks'], $index, 1);
    }

    public function moveBlock(string $chapterId, string $id, string $targetChapterId, int $position): void
    {
        $index = $this->blockIndex($chapterId, $id);
        if (!isset($this->chapters[$targetChapterId])) {
            throw new InvalidArgumentException('Unknown target chapter.');
        }
        $count = count($this->chapters[$targetChapterId]['blocks']) - ($chapterId === $targetChapterId ? 1 : 0);
        if ($position < 0 || $position > $count) {
            throw new InvalidArgumentException('Invalid target position.');
        }
        $block = $this->chapters[$chapterId]['blocks'][$index];
        array_splice($this->chapters[$chapterId]['blocks'], $index, 1);
        array_splice($this->chapters[$targetChapterId]['blocks'], $position, 0, [$block]);
    }

    private function blockIndex(string $chapterId, string $id): int
    {
        foreach (($this->chapters[$chapterId]['blocks'] ?? []) as $index => $block) {
            if ($block['id'] === $id) {
                return $index;
            }
        }
        throw new InvalidArgumentException('Unknown report block.');
    }

    public function snapshot(): array
    {
        return ['schema_version' => 1, 'status' => 'draft', 'chapters' => array_values($this->chapters)];
    }
}
