<?php
declare(strict_types=1);

namespace Brebo\Office\Finance\Center;

use PDO;
use DomainException;

require_once __DIR__.'/Ledger.php';
require_once __DIR__.'/PurchaseCreditBooking.php';
require_once __DIR__.'/PurchaseCreditPersistence.php';
require_once __DIR__.'/PurchaseCreditSettlement.php';

final class PurchaseCreditTransaction
{
    private readonly Ledger $ledger;

    public function __construct(
        private readonly PDO $db,
        private readonly string $actor
    ) {
        $this->ledger = new Ledger($db,$actor);
    }

    public static function documentKey(
        int $supplierId,
        string $invoiceNumber
    ): string {
        if ($supplierId < 1 ||
            trim($invoiceNumber) === '') {
            throw new DomainException(
                'Invalid credit document identity.'
            );
        }

        return Amounts::hash([
            strtolower((string)$supplierId),
            strtolower(trim($invoiceNumber)),
        ]);
    }

    public static function requireUnusedDocument(
        string $documentKey,
        array $existing
    ): void {
        foreach ($existing as $posting) {
            if (($posting['document_key'] ?? null)
                === $documentKey) {
                throw new DomainException(
                    'Supplier document already registered.'
                );
            }
        }
    }


    private function lockedHistory(
        array $original
    ): array {
        if (!$this->db->inTransaction()) {
            throw new DomainException(
                'Active credit transaction required.'
            );
        }

        $this->ledger->authorize(true);

        $q = $this->db->query(
            "SELECT id,source_id,snapshot_json
             FROM office_finance_postings
             WHERE source_kind='purchase_credit'
             AND status='booked'
             ORDER BY id
             FOR UPDATE"
        );

        $references = $q->fetchAll(PDO::FETCH_ASSOC);
        $postings = [];

        foreach ($references as $row) {
            $snapshot = json_decode(
                (string)$row['snapshot_json'],
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            $id = filter_var(
                $snapshot['original_posting_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            if ($id === false ||
                $id < 1 ||
                $id !== (int)$row['source_id']) {
                throw new DomainException(
                    'Credit history reference invalid.'
                );
            }

            if ($id !==
                $original['original_posting_id']) {
                continue;
            }

            $posting = $this->ledger->get(
                (int)$row['id'],true
            );

            if (!hash_equals(
                (string)$posting['source_hash'],
                Amounts::hash($snapshot)
            )) {
                throw new DomainException(
                    'Credit snapshot integrity failed.'
                );
            }

            $postings[] = $posting;
        }

        $history = PurchaseCreditHistory::project(
            $original,$postings
        );

        $history['locked_history_read'] = true;

        return $history;
    }

    public static function approvalHash(
        string $proposalHash,
        string $documentKey,
        array $posting,
        array $history,
        array $settlement
    ): string {
        return Amounts::hash([
            'proposal_hash'=>$proposalHash,
            'document_key'=>$documentKey,
            'original_posting_id'=>(int)$posting['id'],
            'original_source_hash'=>$posting['source_hash'],
            'original_revision'=>(int)$posting['revision'],
            'original_paid_cents'=>(int)$posting['paid_cents'],
            'original_g_cents'=>(int)$posting['g_cents'],
            'original_status'=>$posting['status'],
            'history'=>$history['history_by_line'],
            'settlement'=>$settlement,
        ]);
    }

    public function preview(
        int $postingId,
        int $projectId,
        int $supplierId,
        string $invoiceNumber,
        array $requestedLines
    ): array {
        return $this->execute(
            $postingId,
            $projectId,
            $supplierId,
            $invoiceNumber,
            $requestedLines
        );
    }

    public function book(
        int $postingId,
        int $projectId,
        int $supplierId,
        string $invoiceNumber,
        array $requestedLines,
        string $expectedHash,
        string $bookingDate
    ): int {
        if (!preg_match(
            '/^[a-f0-9]{64}$/D',
            $expectedHash
        )) {
            throw new DomainException(
                'Invalid credit approval hash.'
            );
        }

        if (PHP_SAPI !== 'cli' ||
            $this->db->getAttribute(
                PDO::ATTR_DRIVER_NAME
            ) !== 'mysql' ||
            getenv('OFFICE_CREDIT_ISOLATED_TEST')
                !== 'enabled' ||
            $this->db->query(
                'SELECT DATABASE()'
            )->fetchColumn()
                !== 'purchase_invoice_reconciliation_ci') {
            throw new DomainException(
                'Credit booking not released.'
            );
        }

        $result = $this->execute(
            $postingId,
            $projectId,
            $supplierId,
            $invoiceNumber,
            $requestedLines,
            $expectedHash,
            $bookingDate
        );

        return $result['posting_id'];
    }

    private function execute(
        int $postingId,
        int $projectId,
        int $supplierId,
        string $invoiceNumber,
        array $requestedLines,
        ?string $expectedHash = null,
        ?string $bookingDate = null
    ): array {
        if (min($postingId,$projectId,$supplierId) < 1) {
            throw new DomainException(
                'Invalid credit identity.'
            );
        }

        if ($this->db->inTransaction()) {
            throw new DomainException(
                'Existing transaction not supported.'
            );
        }

        if ($this->db->getAttribute(
            PDO::ATTR_DRIVER_NAME
        ) !== 'mysql') {
            throw new DomainException(
                'MariaDB transaction required.'
            );
        }

        $this->ledger->authorize(true);

        $this->db->beginTransaction();

        try {
            $this->ledger->authorize(true);

            $q = $this->db->prepare(
                "SELECT 1
                 FROM office_project_memberships
                 WHERE operator_id=?
                 AND project_id=?
                 AND permission='manage'"
            );

            $q->execute([
                $this->actor,$projectId
            ]);

            if (!$q->fetchColumn()) {
                throw new DomainException(
                    'Project management permission required.'
                );
            }

            $posting = $this->ledger->get(
                $postingId,true
            );

            $original =
                PurchaseCreditOriginal::validate(
                    $posting,
                    $projectId,
                    $supplierId
                );

            $snapshot = json_decode(
                $posting['snapshot_json'],
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if (!empty(
                $snapshot['approved_hour_evidence']
            )) {
                throw new DomainException(
                    'Credit requires labour evidence review.'
                );
            }

            if (!hash_equals(
                (string)$posting['source_hash'],
                Amounts::hash($snapshot)
            )) {
                throw new DomainException(
                    'Original invoice integrity failed.'
                );
            }

            // Settlement currently covers one project only.
            // Never calculate a partial project history
            // against a multi-project payment balance.
            foreach ($posting['lines'] as $line) {
                if ((int)(
                    $line['office_project_id'] ?? 0
                ) !== $projectId) {
                    throw new DomainException(
                        'Multi-project credit requires review.'
                    );
                }
            }

            $key = self::documentKey(
                $supplierId,
                $invoiceNumber
            );

            $q = $this->db->prepare(
                'SELECT id,document_key
                 FROM office_finance_postings
                 WHERE document_key=?
                 FOR UPDATE'
            );

            $q->execute([$key]);

            self::requireUnusedDocument(
                $key,
                $q->fetchAll(PDO::FETCH_ASSOC)
            );

            $history = $this->lockedHistory($original);

            $proposal = PurchaseCreditBooking::prepare(
                $original,
                $history,
                $invoiceNumber,
                $requestedLines
            );

            $credited = 0;

            foreach ($history['history_by_line'] as $entries) {
                foreach ($entries as $entry) {
                    $gross = (int)$entry['gross_cents'];

                    if ($gross < 0 ||
                        $credited > PHP_INT_MAX - $gross) {
                        throw new DomainException(
                            'Invalid cumulative credit.'
                        );
                    }

                    $credited += $gross;
                }
            }

            $newCredit = -$proposal['gross_cents'];

            if ($newCredit <= 0 ||
                $credited > PHP_INT_MAX - $newCredit) {
                throw new DomainException(
                    'Credit settlement overflow.'
                );
            }

            $settlement = PurchaseCreditSettlement::calculate(
                (int)$posting['gross_cents'],
                (int)$posting['paid_cents'],
                $credited + $newCredit,
                (int)$posting['g_cents']
            );

            $proposal['settlement'] = $settlement;

            $proposal['original_revision'] =
                (int)$posting['revision'];

            $proposal['original_paid_cents'] =
                (int)$posting['paid_cents'];

            $proposal['previous_credit_cents'] =
                $credited;

            $proposal['proposal_hash'] =
                self::approvalHash(
                    $proposal['proposal_hash'],
                    $key,
                    $posting,
                    $history,
                    $settlement
                );

            $proposal['document_key'] = $key;
            $proposal['transaction_preview'] = true;
            $proposal['original_lock_requested'] = true;
            $proposal['booking_authorized'] = false;
            $proposal['database_changed'] = false;

            if ($expectedHash !== null) {
                if (!hash_equals(
                    $proposal['proposal_hash'],
                    $expectedHash
                )) {
                    throw new DomainException(
                        'Credit proposal changed.'
                    );
                }

                if ($bookingDate === null ||
                    $settlement['review_required'] ||
                    $settlement['refund_due_cents'] > 0) {
                    throw new DomainException(
                        'Credit settlement requires review.'
                    );
                }

                $bookingDate = Amounts::date($bookingDate);

                if ($bookingDate < $posting['booking_date'] ||
                    $bookingDate > gmdate('Y-m-d')) {
                    throw new DomainException(
                        'Invalid credit booking date.'
                    );
                }

                $this->ledger->authorize(true);

                $postingId = PurchaseCreditPersistence::insert(
                    $this->db,
                    $this->actor,
                    $proposal,
                    $bookingDate,
                    $invoiceNumber,
                    $key
                );

                $q = $this->db->prepare(
                    "UPDATE office_finance_postings
                     SET revision=revision+1
                     WHERE id=?
                     AND revision=?
                     AND status='booked'"
                );

                $q->execute([
                    $original['original_posting_id'],
                    (int)$posting['revision']
                ]);

                if ($q->rowCount() !== 1) {
                    throw new DomainException(
                        'Original invoice changed.'
                    );
                }

                $this->db->commit();

                $proposal['posting_id'] = $postingId;
                $proposal['state'] = 'booked';
                $proposal['database_changed'] = true;

                return $proposal;
            }

            return $proposal;

        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
        }
    }
}
