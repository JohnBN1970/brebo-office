<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;

use DomainException;
use PDO;
use Throwable;

require_once __DIR__.'/StockPurchaseControl.php';
require_once __DIR__.'/MaterialIdentityReadModel.php';

/**
 * Explicitly issues a draft purchase order after project authorization.
 * Idempotent on repeated issue of the same order; never modifies line prices.
 */
final class PurchaseOrderIssueService
{
    public function __construct(private readonly PDO $db, private readonly \Closure $authorizeProject) {}

    public function issue(int $projectId, int $orderId, int $actorId, ?string $evidence=null, ?string $reviewedHash=null): array
    {
        if ($projectId < 1 || $orderId < 1 || $actorId < 1) {
            throw new \InvalidArgumentException('Invalid purchase order issue request.');
        }
        if (($this->authorizeProject)($projectId, $actorId, 'issue_purchase_order') !== true) {
            throw new DomainException('Purchase order issue access denied.');
        }
        if ($this->db->inTransaction()) throw new DomainException('Issue service owns transaction.');
        $this->db->beginTransaction();
        try {
            if (StockPurchaseControl::enabled()) StockPurchaseControl::lockProject($this->db,$projectId);
            // Read only the reference first; stock transitions lock project before order.
            $peek=$this->db->prepare('SELECT order_ref FROM office_work_budget_purchase_orders WHERE id=? AND project_id=?');
            $peek->execute([$orderId,$projectId]);
            $reference=$peek->fetchColumn();
            if($reference!==false&&StockPurchaseControl::stockReference((string)$reference)&&!StockPurchaseControl::enabled()) throw new DomainException('Stock procurement control is not enabled.');
            $select = $this->db->prepare(
                'SELECT id, project_id, status, order_ref FROM office_work_budget_purchase_orders WHERE id = ? FOR UPDATE'
            );
            $select->execute([$orderId]);
            $order = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($order) || (int)$order['project_id'] !== $projectId) {
                throw new DomainException('Purchase order not found for project.');
            }
            if (StockPurchaseControl::requiresControl($this->db,$orderId,(string)$order['order_ref'])) {
                StockPurchaseControl::authorizeIssue($this->db,$projectId,$orderId,$actorId,$evidence,$reviewedHash);
            }
            if ($order['status'] === 'issued') {
                $this->db->commit();
                return ['order_id'=>$orderId,'issued'=>false];
            }
            if ($order['status'] !== 'draft') {
                throw new DomainException('Only draft orders can be issued.');
            }
            $lines = $this->db->prepare(
                'SELECT b.*, l.id AS purchase_line_id, l.quantity_milli, l.unit_price_cents,
                        bl.locked_at, t.office_project_id, m.id AS identity_id, m.unit AS identity_unit
                 FROM office_work_budget_purchase_order_lines l
                 JOIN office_calc_work_budget_lines b ON b.id = l.baseline_line_id
                 JOIN office_calc_work_budget_baselines bl ON bl.id = b.baseline_id
                 JOIN office_calc_crm_acceptance_transfers t ON t.id = bl.acceptance_transfer_id
                 LEFT JOIN office_work_budget_material_identity m ON m.baseline_line_id = b.id
                 WHERE l.order_id = ? FOR UPDATE'
            );
            $lines->execute([$orderId]);
            $found = false;$executionByBaseline=[];
            foreach ($lines->fetchAll(PDO::FETCH_ASSOC) as $line) {
                $found = true;
                if ((int)$line['office_project_id'] !== $projectId
                    || $line['cost_type'] !== 'material'
                    || $line['locked_at'] === null
                    || $line['identity_id'] === null
                    || !preg_match('/^[1-9][0-9]*$/D', (string)$line['quantity_milli'])
                    || !preg_match('/^(0|[1-9][0-9]*)$/D', (string)$line['unit_price_cents'])) {
                    throw new DomainException('Purchase order contains an invalid project material.');
                }
                $baseline=(int)$line['baseline_id'];
                if(!array_key_exists($baseline,$executionByBaseline))
                    $executionByBaseline[$baseline]=MaterialIdentityReadModel::executionForBaseline($this->db,$baseline,$projectId);
                MaterialIdentityReadModel::requirePhysical($line,$executionByBaseline[$baseline],$line['identity_unit']);
            }
            if (!$found) throw new DomainException('Cannot issue an empty purchase order.');
            $update = $this->db->prepare(
                "UPDATE office_work_budget_purchase_orders SET status = 'issued', issued_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND project_id = ? AND status = 'draft'"
            );
            $update->execute([$orderId,$projectId]);
            if ($update->rowCount() !== 1) throw new DomainException('Order state changed.');
            $this->db->commit();
            return ['order_id'=>$orderId,'issued'=>true];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }
}
