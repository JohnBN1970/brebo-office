<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use Closure;
use DomainException;
use Brebo\Office\Documents\OfficeDocumentAccessGate;

require_once dirname(__DIR__).
    '/Documents/OfficeDocumentAccessGate.php';

final class PurchaseInvoiceDocumentAuthorization
{
    private readonly OfficeDocumentAccessGate $gate;

    public function __construct(
        private readonly PDO $db,
        private readonly string $actor,
        Closure $contextAuthorization
    ) {
        if (trim($actor) === '') {
            throw new DomainException(
                'Authenticated operator required.'
            );
        }

        $this->gate = new OfficeDocumentAccessGate(
            $contextAuthorization
        );
    }

    public function authorize(
        int $projectId,
        int $documentId
    ): bool {
        if ($projectId < 1 || $documentId < 1) {
            return false;
        }

        $q = $this->db->prepare(
            'SELECT context_type,context_id
             FROM office_document_contexts
             WHERE document_id=?'
        );

        $q->execute([$documentId]);

        $contexts = $q->fetchAll(PDO::FETCH_ASSOC);

        if ($contexts === []) {
            return false;
        }

        foreach ($contexts as &$context) {
            $context['context_id'] =
                (string)$context['context_id'];

            if ($context['context_type'] !== 'project' ||
                $context['context_id'] !== (string)$projectId) {
                return false;
            }
        }

        unset($context);

        $this->gate->requireAccess(
            $this->actor,
            $contexts,
            'read'
        );

        return true;
    }
}
