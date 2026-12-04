<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Persist project planning tasks. Caller must supply the authenticated operator,
 * never an operator ID taken from a request body.
 */
final class OfficeProjectPlanWriter {
  public function __construct(private PDO $db) {}

  public function save(int $operatorId, int $projectId, array $input): int {
    if (!(new OfficeNativeProjectAccess($this->db))->canManage($operatorId, $projectId)) {
      throw new RuntimeException('Geen beheerrecht op dit project.');
    }
    $id = null;
    if (array_key_exists('id', $input)) {
      $id = filter_var($input['id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
      if ($id === false) throw new InvalidArgumentException('Ongeldig taaknummer.');
    }
    $title = trim((string)($input['title'] ?? ''));
    $start = (string)($input['planned_start'] ?? '');
    $end = (string)($input['planned_end'] ?? '');
    $status = (string)($input['status'] ?? 'planned');
    $note = trim((string)($input['critical_note'] ?? ''));
    $sort = filter_var($input['sort_order'] ?? 0, FILTER_VALIDATE_INT);
    if ($title === '' || mb_strlen($title) > 200) throw new InvalidArgumentException('Ongeldige taaknaam.');
    if (!self::validDate($start) || !self::validDate($end) || $end < $start) {
      throw new InvalidArgumentException('Ongeldige planningsperiode.');
    }
    if (!in_array($status, ['planned','in_progress','waiting','critical','done'], true)) {
      throw new InvalidArgumentException('Ongeldige taakstatus.');
    }
    if (mb_strlen($note) > 500 || $sort === false || $sort < 0 || $sort > 1000000) {
      throw new InvalidArgumentException('Ongeldige taakgegevens.');
    }
    $params = [':project'=>$projectId, ':title'=>$title, ':start'=>$start, ':end'=>$end,
      ':status'=>$status, ':note'=>$note === '' ? null : $note, ':sort'=>$sort];
    if ($id !== null) {
      $params[':id'] = $id;
      $stmt = $this->db->prepare('UPDATE office_project_plan_items
        SET title=:title, planned_start=:start, planned_end=:end,
            status=:status, critical_note=:note, sort_order=:sort
        WHERE id=:id AND project_id=:project');
      $stmt->execute($params);
      if ($stmt->rowCount() === 0) {
        $exists = $this->db->prepare('SELECT 1 FROM office_project_plan_items WHERE id=? AND project_id=?');
        $exists->execute([$id, $projectId]);
        if ($exists->fetchColumn() === false) throw new RuntimeException('Planningsregel niet gevonden in dit project.');
      }
      return $id;
    }
    $stmt = $this->db->prepare('INSERT INTO office_project_plan_items
      (project_id,title,planned_start,planned_end,status,critical_note,sort_order)
      VALUES (:project,:title,:start,:end,:status,:note,:sort)');
    $stmt->execute($params);
    return (int)$this->db->lastInsertId();
  }

  private static function validDate(string $value): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) return false;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
  }
}
