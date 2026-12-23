<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

use PDO;
require_once __DIR__.'/OfficeCrmDirectProjectTransfer.php';
require_once __DIR__.'/OfficeCrmNativeProjectAdapter.php';

/**
 * Explicit application service. The HTTP controller must validate the current
 * Office session, request CSRF and the user-intended accepted opportunity.
 * This does not start work or create a calculation / locked budget.
 */
final class OfficeCrmDirectProjectAcceptance
{
    public function __construct(private readonly PDO $db) {}

    /** Positive decimal identifiers may contain leading zeroes, never octal. */
    public static function documentIdFromForm(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/^[0-9]+$/D', trim($value))) return null;
        $id=filter_var(ltrim(trim($value), '0'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        return $id===false ? null : $id;
    }

    /** Keep decimal text exact; an empty or ambiguous value is not a contract price. */
    public static function priceFromForm(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $value=trim($value);
        return preg_match('/^[0-9]{1,12}(?:[,.][0-9]{1,2})?$/D', $value) ? $value : null;
    }

    public function transferForOperator(int $operatorId,int $opportunityId,?int $documentId=null,?string $price=null): int
    {
        return $this->transferWithEvidence($operatorId,$opportunityId,$price,
            $documentId===null ? null : static fn(array $deal): int => $documentId);
    }

    /** Explicit operator confirmation, not a document or external signature. */
    public function transferManuallyConfirmedForOperator(int $operatorId,int $opportunityId,string $price): int
    {
        return $this->transferWithEvidence($operatorId,$opportunityId,$price,
            static fn(array $deal): ?int => null, true);
    }

    /** A real, validated PDF is registered in the existing private document store
     * only inside the authorized direct-order transfer transaction. */
    public function transferUploadedForOperator(int $operatorId,int $opportunityId,array $upload,string $price): int
    {
        return $this->transferWithEvidence($operatorId,$opportunityId,$price,
            fn(array $deal):int=>$this->registerContractPdf($operatorId,$deal,$upload));
    }

    public function registerContractPdf(int $operatorId,array $deal,array $upload):int
    {
        if(!$this->db->inTransaction())throw new \DomainException('Transactie vereist.');
        $path=$upload['tmp_name']??null;
        $filename=$upload['name']??null;
        if (($upload['error']??null)!==UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)
            || !is_string($filename)) {
            throw new \DomainException('Ongeldige opdrachtbewijs-upload.');
        }
        $filename=trim(basename(str_replace('\\','/',$filename)));
        $size=filesize($path);
        if ($filename==='' || strlen($filename)>255 || $size===false || $size<1 || $size>25*1024*1024
            || (new \finfo(FILEINFO_MIME_TYPE))->file($path)!=='application/pdf') {
            throw new \DomainException('Upload een geldig PDF-opdrachtbewijs van maximaal 25 MB.');
        }
        // Confirm the write permission before touching binary storage; the
        // commercial acceptance insert and native adapter also recheck it.
        $write=$this->db->prepare("SELECT 1 FROM office_operator_accounts a
            JOIN office_module_permissions g ON g.operator_id=a.id
            WHERE a.id=? AND a.active=1 AND a.can_edit_crm=1 AND g.module='projects' AND g.permission='create' LIMIT 1");
        $write->execute([$operatorId]);
        if ($write->fetchColumn()===false) throw new \DomainException('Opdrachtacceptatie vereist CRM-schrijfrecht.');
        require_once dirname(__DIR__).'/Documents/OfficePrivateFileStorage.php';
        require_once dirname(__DIR__).'/Documents/OfficeDocumentRegistry.php';
        $storage=new \Brebo\Office\Documents\OfficePrivateFileStorage((string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT'));
        $registry=new \Brebo\Office\Documents\OfficeDocumentRegistry($this->db);
        $documentId=$registry->register($storage->put($path),$filename,$filename,'application/pdf','office_direct_order_upload');
        $registry->attachContext($documentId,'organization',(string)$deal['relation_id'],'contractual');
        return $documentId;
    }

    private function transferWithEvidence(int $operatorId,int $opportunityId,?string $price,?callable $resolveEvidence,bool $manual=false): int
    {
        // Check on every invocation, including idempotent repeat requests.
        // The adapter rechecks inside the creation transaction.
        if ($operatorId < 1 || $opportunityId < 1) {
            throw new \DomainException('Invalid transfer identity');
        }
        $actor=$this->db->prepare(
            "SELECT 1 FROM office_operator_accounts a
             JOIN office_module_permissions g ON g.operator_id=a.id
             WHERE a.id=? AND a.active=1 AND g.module='projects'
               AND g.permission='create' LIMIT 1"
        );
        $actor->execute([$operatorId]);
        if ($actor->fetchColumn()===false) {
            throw new \DomainException('Native project creation permission required');
        }
        $projectId = (new OfficeCrmDirectProjectTransfer($this->db))->transfer(
            $opportunityId,
            new OfficeCrmNativeProjectAdapter($operatorId),
            $resolveEvidence===null ? null : function(array $deal) use ($operatorId,$resolveEvidence,$price,$manual): void {
                if (!preg_match('/^([0-9]{1,12})(?:[,.]([0-9]{1,2}))?$/D',$price??'',$parts)) {
                    throw new \DomainException('Controleer het bewijsdocument en de opdrachtwaarde.');
                }
                $documentId=$resolveEvidence($deal);
                if (!$manual && ($documentId===null || $documentId<1)) throw new \DomainException('Controleer het bewijsdocument en de opdrachtwaarde.');
                $cents=(int)$parts[1]*100+(int)str_pad($parts[2]??'',2,'0');
                $write=$this->db->prepare("INSERT INTO office_commercial_acceptances
                    (opportunity_id,acceptance_kind,evidence_document_id,evidence_reference,accepted_by_operator_id,
                     accepted_at,contract_amount_ex_vat_cents,idempotency_key)
                    SELECT ?,'direct_order',?,?,a.id,CURRENT_TIMESTAMP,?,? FROM office_operator_accounts a
                    JOIN office_module_permissions g ON g.operator_id=a.id
                    WHERE a.id=? AND a.active=1 AND a.can_edit_crm=1 AND g.module='projects' AND g.permission='create'");
                $write->execute([$deal['id'],$documentId,$manual ? OfficeCrmDirectProjectTransfer::MANUAL_CONFIRMATION : null,$cents,hash('sha256','direct-order:'.$deal['id']),$operatorId]);
                if ($write->rowCount()!==1) throw new \DomainException('Opdrachtacceptatie vereist CRM-schrijfrecht.');
            }
        );
        // A second creator may be authorized to create projects but not to
        // view an existing project created by another operator. Do not leak
        // its ID through the idempotent direct-transfer response.
        $membership=$this->db->prepare(
            "SELECT 1 FROM office_project_memberships m
             JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
             WHERE m.project_id=? AND m.operator_id=?
               AND m.permission IN ('read','manage') LIMIT 1"
        );
        $membership->execute([$projectId,$operatorId]);
        if ($membership->fetchColumn()===false) {
            throw new \DomainException('Project membership required to open transferred project');
        }
        return $projectId;
    }
}
