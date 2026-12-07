<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/Documents/OfficeReportDraft.php';

function reportCheck(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$draft = new OfficeReportDraft();
$draft->addChapter('a', 'Bevindingen');
$draft->addChapter('b', 'Advies');
$draft->addBlock('a', 'one', 'text', ['text' => 'Concept']);
$draft->addBlock('a', 'two', 'photo', []);
$draft->updateBlock('a', 'one', ['text' => 'Gewijzigd']);
$draft->moveBlock('a', 'one', 'b', 0);
$snapshot = $draft->snapshot();
reportCheck($snapshot['chapters'][1]['blocks'][0]['data']['text'] === 'Gewijzigd', 'Edit and move must preserve data');
reportCheck(count($snapshot['chapters'][0]['blocks']) === 1, 'Move must remove original');
try {
    $draft->moveBlock('b', 'one', 'a', 99);
    throw new RuntimeException('Invalid position accepted');
} catch (InvalidArgumentException $expected) {}
reportCheck($draft->snapshot() === $snapshot, 'Rejected move must preserve draft');
$draft->removeBlock('b', 'one');
reportCheck($draft->snapshot()['chapters'][1]['blocks'] === [], 'Remove failed');
echo "Report draft regression PASS\n";
