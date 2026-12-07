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

    public function snapshot(): array
    {
        return ['schema_version' => 1, 'status' => 'draft', 'chapters' => array_values($this->chapters)];
    }
}
