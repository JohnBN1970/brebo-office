<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

use Brebo\Office\Calculation\{OfficeCalcCrmDraftAccess,OfficeCalcDraftCollaboration};
use Brebo\Office\Project\{OfficeBuildingElementAccess,OfficeBuildingElementRepository,OfficeNativeProjectAccess};
use Brebo\Office\Buildings\OfficeBuildingAudit;
use Closure;
use DomainException;
use PDO;
use Throwable;

require_once __DIR__.'/OfficeDocumentTakeoffParser.php';
require_once __DIR__.'/OfficeDocumentAccessGate.php';
require_once __DIR__.'/OfficePrivateFileStorage.php';
require_once dirname(__DIR__).'/Calculation/OfficeCalcCrmDraftAccess.php';
require_once dirname(__DIR__).'/Calculation/OfficeCalcDraftCollaboration.php';
require_once dirname(__DIR__).'/Project/OfficeBuildingElementAccess.php';
require_once dirname(__DIR__).'/Project/OfficeBuildingElementRepository.php';
require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';
require_once dirname(__DIR__).'/Buildings/OfficeBuildingAudit.php';

/** Office owns reviewed facts. Only its existing building register is changed. */
final class OfficeBuildingDocumentTakeoff
{
    private Closure $rights;
    public function __construct(private readonly PDO $db,callable $rights,private readonly OfficePrivateFileStorage $storage,private readonly ?Closure $extractor=null)
    { $this->rights=Closure::fromCallable($rights); }

    public static function enabled(): bool
    {
        foreach (['OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED',
            'OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED','OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED',
            'OFFICE_BUILDING_ELEMENT_GRANTS_SCHEMA_VERIFIED','OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED',
            'OFFICE_NATIVE_PROJECTS_ENABLED','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED'] as $flag)
            if (getenv($flag)!=='enabled') return false;
        return getenv('OFFICE_BASE_PATH')==='/office-test';
    }

    private function scope(int $actor,int $draft,int $building,bool $lock=false): array
    {
        if (!self::enabled() || $building<1) throw new DomainException('Documentopname is nog niet vrijgegeven.');
        if ($lock && !$this->db->inTransaction()) throw new DomainException('Documentopname mist een transactie.');
        $suffix=$lock&&$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$this->db->prepare('SELECT d.opportunity_id FROM office_calc_crm_drafts d JOIN office_operator_accounts a ON a.id=? AND a.active=1 AND a.can_edit_crm=1 WHERE d.id=?'.$suffix);
        $q->execute([$actor,$draft]);$deal=$q->fetchColumn();
        if ($deal===false || !(new OfficeCalcCrmDraftAccess($this->db))->canManage($actor,$draft,$this->rights)
            || !(new OfficeBuildingElementAccess($this->db))->canManageBeforeProject($actor,$building,(int)$deal))
            throw new DomainException('Geen toegang tot deze documentopname of dit bouwdelenregister.');
        if ($lock) {
            // Read the current grant and Deal state, even if an earlier read opened
            // a repeatable-read snapshot. Hold this authorization until commit.
            $q=$this->db->prepare("SELECT g.operator_id FROM office_building_element_grants g
                JOIN office_crm_deal_buildings b ON b.building_id=g.building_id AND b.opportunity_id=g.opportunity_id
                JOIN office_crm_opportunities o ON o.id=g.opportunity_id
                WHERE g.operator_id=? AND g.building_id=? AND g.opportunity_id=?
                AND o.status='open' AND o.stage IN ('prospect','opportunity','proposal','negotiation')".$suffix);
            $q->execute([$actor,$building,(int)$deal]);
            if ($q->fetchColumn()===false) throw new DomainException('De toegang tot het bouwdelenregister is gewijzigd.');
        }
        $q=$this->db->prepare('SELECT id,building_name FROM office_buildings WHERE id=? AND active=1'.$suffix);$q->execute([$building]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row || !$this->contextAllowed($actor,'building',(string)$building,$lock)) throw new DomainException('Geen toegang tot het volledige gebouwendossier.');
        $row['deal_id']=(int)$deal;return $row;
    }

    private function contextAllowed(int $actor,string $type,string $id,bool $lock=false): bool
    {
        if (!preg_match('/^[1-9][0-9]{0,17}$/D',$id)) return false;
        if ($lock) {
            if (!$this->db->inTransaction()) throw new DomainException('Documentopname mist een transactie.');
            $suffix=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            if ($type==='project') {
                $q=$this->db->prepare("SELECT m.project_id FROM office_projects p JOIN office_project_memberships m ON m.project_id=p.id
                    JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
                    WHERE p.id=? AND m.operator_id=? AND m.permission IN ('read','manage')".$suffix);
                $q->execute([(int)$id,$actor]);return $q->fetchColumn()!==false;
            }
            if ($type!=='building') return false;
            if (getenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED')==='enabled') {
                $q=$this->db->prepare('SELECT g.building_id FROM office_building_register_grants g
                    JOIN office_buildings b ON b.id=g.building_id AND b.active=1
                    JOIN office_operator_accounts a ON a.id=g.operator_id AND a.active=1
                    WHERE g.building_id=? AND g.operator_id=?'.$suffix);
                $q->execute([(int)$id,$actor]);if ($q->fetchColumn()!==false) return true;
            }
            $q=$this->db->prepare("SELECT pb.building_id FROM office_project_buildings pb JOIN office_buildings b ON b.id=pb.building_id AND b.active=1
                JOIN office_project_memberships m ON m.project_id=pb.project_id
                JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
                WHERE pb.building_id=? AND m.operator_id=? AND m.permission IN ('read','manage')".$suffix);
            $q->execute([(int)$id,$actor]);return $q->fetchColumn()!==false;
        }
        if ($type==='project') return (new OfficeNativeProjectAccess($this->db))->canRead($actor,(int)$id);
        if ($type!=='building') return false;
        $grant=getenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED')==='enabled'
            ? ' OR EXISTS(SELECT 1 FROM office_building_register_grants g WHERE g.building_id=b.id AND g.operator_id=?)' : '';
        $q=$this->db->prepare("SELECT 1 FROM office_buildings b WHERE b.id=? AND b.active=1 AND (EXISTS(
            SELECT 1 FROM office_project_buildings pb JOIN office_project_memberships m ON m.project_id=pb.project_id
            JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
            WHERE pb.building_id=b.id AND m.operator_id=? AND m.permission IN ('read','manage'))".$grant.')');
        $q->execute($grant===''?[(int)$id,$actor]:[(int)$id,$actor,$actor]);return $q->fetchColumn()!==false;
    }

    private function document(int $actor,int $building,int $id,bool $bytes,bool $lock=false): array
    {
        if ($id<1) throw new DomainException('Kies een bestaand document.');
        if ($lock&&!$this->db->inTransaction()) throw new DomainException('Documentopname mist een transactie.');
        $suffix=$lock&&$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        // Lock the document identity before its context range. The existing FK
        // also serializes newly attached contexts against this publication.
        $q=$this->db->prepare("SELECT d.id,d.title,d.original_filename,d.mime_type,o.storage_provider,o.storage_key,o.sha256,o.byte_size
            FROM office_documents d JOIN office_document_originals o ON o.id=d.original_id WHERE d.id=? AND d.lifecycle_status='active'".$suffix);
        $q->execute([$id]);$doc=$q->fetch(PDO::FETCH_ASSOC);
        $q=$this->db->prepare('SELECT context_type,context_id FROM office_document_contexts WHERE document_id=? ORDER BY context_type,context_id'.$suffix);$q->execute([$id]);$contexts=$q->fetchAll(PDO::FETCH_ASSOC);
        (new OfficeDocumentAccessGate(fn(string $who,string $type,string $context,string $action):bool=>$who===(string)$actor&&$action==='read'&&$this->contextAllowed($actor,$type,$context,$lock)))
            ->requireAccess((string)$actor,$contexts,'read');
        $belongs=false;
        foreach ($contexts as $context) {
            if ($context['context_type']==='building' && $context['context_id']===(string)$building) $belongs=true;
            if ($context['context_type']==='project') {
                $q=$this->db->prepare('SELECT 1 FROM office_project_buildings WHERE project_id=? AND building_id=?'.$suffix);$q->execute([$context['context_id'],$building]);
                if ($q->fetchColumn()!==false) $belongs=true;
            }
        }
        if (!$belongs) throw new DomainException('Het document hoort niet bij het gekozen gebouw.');
        if (!$doc || $doc['storage_provider']!=='office_private' || (int)$doc['byte_size']<1 || (int)$doc['byte_size']>15*1024*1024
            || !in_array($doc['mime_type'],['text/plain','text/csv','text/tab-separated-values','application/pdf','image/jpeg','image/png','image/webp'],true))
            throw new DomainException('Dit document is niet beschikbaar voor hoeveelhedenherkenning.');
        $result=['id'=>(int)$doc['id'],'title'=>$doc['title'],'filename'=>$doc['original_filename'],'mime_type'=>$doc['mime_type'],
            'sha256'=>$doc['sha256'],'context_hash'=>hash('sha256',json_encode($contexts,JSON_THROW_ON_ERROR))];
        if ($bytes) {
            try {
                $path=$this->storage->authorizedPath($doc['storage_key']);
                $content=file_get_contents($path);
            } catch (\RuntimeException|\InvalidArgumentException $error) {
                throw new DomainException('De oorspronkelijke documentinhoud kon niet worden gecontroleerd.',0,$error);
            }
            if (!is_string($content)||strlen($content)!==(int)$doc['byte_size']||!hash_equals($doc['sha256'],hash('sha256',$content))) throw new DomainException('De oorspronkelijke documentinhoud kon niet worden gecontroleerd.');
            $result['bytes']=$content;
        }
        return $result;
    }

    public function candidates(int $actor,int $draft,int $building): array
    {
        $this->scope($actor,$draft,$building);
        $q=$this->db->prepare("SELECT DISTINCT c.document_id FROM office_document_contexts c WHERE (c.context_type='building' AND c.context_id=?)
            OR (c.context_type='project' AND EXISTS(SELECT 1 FROM office_project_buildings pb WHERE CAST(pb.project_id AS CHAR)=c.context_id AND pb.building_id=?)) ORDER BY c.document_id DESC LIMIT 200");
        $q->execute([(string)$building,$building]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);$out=[];
        foreach ($ids as $id) { try { $out[]=$this->document($actor,$building,(int)$id,false); } catch (DomainException|\RuntimeException) { /* Filter before exposing names. */ } }
        return $out;
    }

    public function download(int $actor,int $draft,int $building,int $document): array
    {
        $this->scope($actor,$draft,$building);
        return $this->document($actor,$building,$document,true);
    }

    public function receipt(int $actor,int $draft,int $building,string $id): ?array
    {
        $scope=$this->scope($actor,$draft,$building);
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new DomainException('Ongeldige documentreview.');
        $json=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?"JSON_UNQUOTE(JSON_EXTRACT(after_json,'$.document_takeoff_id'))":"json_extract(after_json,'$.document_takeoff_id')";
        $q=$this->db->prepare('SELECT after_json FROM office_building_audit_events WHERE building_id=? AND context_type=? AND context_id=? AND '.$json.'=? ORDER BY id DESC LIMIT 1');
        $q->execute([$building,'deal',$scope['deal_id'],$id]);$raw=$q->fetchColumn();if ($raw===false) return null;
        $receipt=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        if (($receipt['draft_id']??null)!==$draft) throw new DomainException('Deze review hoort bij een andere calculatie.');
        foreach ($receipt['documents']??[] as $document) $this->document($actor,$building,(int)$document['id'],false);
        return $receipt;
    }

    private function buildingState(int $building,bool $lock=false): array
    {
        if ($lock&&!$this->db->inTransaction()) throw new DomainException('Documentopname mist een transactie.');
        $suffix=$lock&&$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$this->db->prepare('SELECT id,housing_type_id,classification_code,element_code,description,unit,quantity,source_kind,source_reference,revision FROM office_building_elements WHERE building_id=? ORDER BY id'.$suffix);
        $q->execute([$building]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Keep this server-side, bound to actor/draft and an expiring Office review session. */
    public function propose(int $actor,int $draft,int $building,array $documentIds,string $expected): array
    {
        $scope=$this->scope($actor,$draft,$building);$collaboration=new OfficeCalcDraftCollaboration($this->db);
        $collaboration->expect($expected,$collaboration->state($draft));
        if ($documentIds===[]||count($documentIds)>5||count(array_unique($documentIds,SORT_REGULAR))!==count($documentIds)) throw new DomainException('Selecteer één tot vijf verschillende documenten.');
        $before=$this->buildingState($building);$documents=[];$rows=[];$issues=[];
        foreach ($documentIds as $id) {
            if (!is_int($id)||$id<1) throw new DomainException('Ongeldige documentselectie.');
            $document=$this->document($actor,$building,$id,true);$content=$document['bytes'];unset($document['bytes']);
            $method='office_text_original';
            if (!str_starts_with($document['mime_type'],'text/')) {
                if ($this->extractor===null) throw new DomainException('De bestaande documentherkenning is voor PDF of afbeeldingen nog niet beschikbaar.');
                $result=($this->extractor)($content,$document['mime_type'],$document['filename']);
                if (($result['status']??'')!=='extracted'||!is_string($result['text']??null)||trim($result['text'])==='') throw new DomainException('Het document is niet betrouwbaar uitgelezen; er zijn geen hoeveelheden opgeslagen.');
                $content=$result['text'];$method=(string)($result['extractor']??'office_managed');
            }
            $parsed=OfficeDocumentTakeoffParser::parse($content);$document['extraction_method']=$method;$documents[(string)$id]=$document;
            foreach ($parsed['rows'] as $row) {
                $row['document_id']=$id;$row['source_hash']=$document['sha256'];$row['extraction_method']=$method.':'.$parsed['method'];$row['confidence']=null;
                $rows[]=$row;
            }
            foreach ($parsed['issues'] as $issue) $issues[]=$document['filename'].': '.$issue;
        }
        if (count($rows)>40) throw new DomainException('Beoordeel maximaal 40 posities tegelijk. Kies minder documenten.');
        return ['id'=>bin2hex(random_bytes(16)),'actor_id'=>$actor,'draft_id'=>$draft,'deal_id'=>$scope['deal_id'],'building_id'=>$building,
            'building_name'=>$scope['building_name'],'expected_revision'=>$expected,'building_token'=>hash('sha256',json_encode($before,JSON_THROW_ON_ERROR)),
            'created_at'=>time(),'expires'=>time()+1800,'documents'=>$documents,'rows'=>$rows,'issues'=>$issues,
            'existing_elements'=>array_values(array_filter($before,static fn(array $row):bool=>$row['housing_type_id']===null))];
    }

    /** Re-authorize before displaying any cached source text from the server session. */
    public function validatePendingReview(int $actor,int $draft,array $proposal): array
    {
        if (($proposal['actor_id']??null)!==$actor || ($proposal['draft_id']??null)!==$draft
            || !is_int($proposal['building_id']??null) || !preg_match('/^[a-f0-9]{32}$/D',(string)($proposal['id']??''))
            || ($proposal['expires']??0)<time() || !is_array($proposal['documents']??null) || $proposal['documents']===[])
            throw new DomainException('De documentreview is verlopen of niet beschikbaar.');
        $scope=$this->scope($actor,$draft,$proposal['building_id']);
        if ($scope['deal_id']!==($proposal['deal_id']??null)) throw new DomainException('Het brondossier is gewijzigd.');
        foreach ($proposal['documents'] as $id=>$source) {
            $current=$this->document($actor,$proposal['building_id'],(int)$id,false);
            if (!hash_equals((string)($source['sha256']??''),$current['sha256'])
                || !hash_equals((string)($source['context_hash']??''),$current['context_hash']))
                throw new DomainException('De documentbron of dossierkoppeling is gewijzigd. Start de review opnieuw.');
        }
        return $proposal;
    }

    /** No unreviewed fact or client-supplied source becomes canonical. Atomic and replay-safe. */
    public function publish(int $actor,int $draft,array $proposal,array $selected,string $reason): array
    {
        if ($this->db->inTransaction() || ($proposal['actor_id']??null)!==$actor || ($proposal['draft_id']??null)!==$draft
            || !preg_match('/^[a-f0-9]{32}$/D',(string)($proposal['id']??'')) || ($proposal['expires']??0)<time()
            || $selected===[]||count($selected)>40||trim($reason)===''||mb_strlen($reason)>1000) throw new DomainException('De documentreview is verlopen of onvolledig.');
        $reviewed=[];
        foreach ($selected as $index=>$input) {
            if (!ctype_digit((string)$index)||(string)$index!==(string)(int)$index||!isset($proposal['rows'][(int)$index])||!is_array($input)||($input['reviewed']??'')!=='1') throw new DomainException('Bevestig iedere geselecteerde positie afzonderlijk.');
            $row=OfficeDocumentTakeoffParser::review($input);$original=$proposal['rows'][(int)$index];
            $row['source']=$original;$row['row_index']=(int)$index;$row['target_id']=null;$row['target_revision']=null;
            if (($input['target_id']??'')!=='') {
                foreach (['target_id','target_revision'] as $field) if (!is_string($input[$field]??null)||!preg_match('/^[1-9][0-9]{0,17}$/D',$input[$field])) throw new DomainException('Kies een geldig bestaand bouwdeel met revisie.');
                $row['target_id']=(int)$input['target_id'];$row['target_revision']=(int)$input['target_revision'];
            }
            $reviewed[]=$row;
        }
        $hash=hash('sha256',json_encode(['rows'=>$reviewed,'reason'=>$reason],JSON_THROW_ON_ERROR));
        $this->db->beginTransaction();
        try {
            $building=(int)$proposal['building_id'];$scope=$this->scope($actor,$draft,$building,true);
            if ($scope['deal_id']!==$proposal['deal_id']) throw new DomainException('Het brondossier is gewijzigd.');
            foreach ($proposal['documents'] as $id=>$source) {
                $current=$this->document($actor,$building,(int)$id,true,true);unset($current['bytes']);
                if (!hash_equals($source['sha256'],$current['sha256'])||!hash_equals($source['context_hash'],$current['context_hash'])) throw new DomainException('De documentbron of dossierkoppeling is gewijzigd. Start de review opnieuw.');
            }
            $json=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?"JSON_UNQUOTE(JSON_EXTRACT(after_json,'$.document_takeoff_id'))":"json_extract(after_json,'$.document_takeoff_id')";
            $suffix=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$this->db->prepare('SELECT after_json FROM office_building_audit_events WHERE building_id=? AND context_type=? AND context_id=? AND '.$json.'=? ORDER BY id DESC LIMIT 1'.$suffix);
            $q->execute([$building,'deal',$scope['deal_id'],$proposal['id']]);$old=$q->fetchColumn();
            if ($old!==false) {
                $receipt=json_decode($old,true,64,JSON_THROW_ON_ERROR);
                if (!hash_equals($receipt['review_hash']??'',$hash)) throw new DomainException('Deze review is al met andere waarden verwerkt.');
                $this->db->commit();return ['status'=>'already_imported','elements'=>$receipt['elements']];
            }
            $collaboration=new OfficeCalcDraftCollaboration($this->db);$collaboration->expect($proposal['expected_revision'],$collaboration->state($draft));
            $before=$this->buildingState($building,true);
            if (!hash_equals($proposal['building_token'],hash('sha256',json_encode($before,JSON_THROW_ON_ERROR)))) throw new DomainException('Het bouwdelenregister is gewijzigd. Lees de documentselectie opnieuw in.');
            $elements=[];$used=[];$codes=[];$repository=new OfficeBuildingElementRepository($this->db);
            foreach ($reviewed as $row) {
                if (isset($codes[$row['position']])) throw new DomainException('De geselecteerde documenten bevatten hetzelfde merk. Beoordeel het bronconflict eerst.');
                $codes[$row['position']]=true;$source=$row['source'];
                $reference='office-doc:'.$source['document_id'].':'.$source['source_hash'].':takeoff:'.$proposal['id'].':row:'.$row['row_index'];
                $q=$this->db->prepare('SELECT id FROM office_building_elements WHERE building_id=? AND housing_type_id IS NULL AND element_code=? AND id<>?'.$suffix);
                $q->execute([$building,$row['position'],$row['target_id']??0]);
                if ($q->fetchColumn()!==false) throw new DomainException('Merk '.$row['position'].' bestaat al. Kies expliciet het bestaande gebouwbrede bouwdeel dat moet worden herzien.');
                if ($row['target_id']!==null) {
                    if (isset($used[$row['target_id']])) throw new DomainException('Een bestaand bouwdeel kan maar eenmaal in dezelfde review worden gewijzigd.');
                    $used[$row['target_id']]=true;
                    $q=$this->db->prepare("UPDATE office_building_elements SET classification_code=?,element_code=?,description=?,unit='st',quantity=?,source_kind='drawing',source_reference=?,revision=revision+1
                        WHERE id=? AND building_id=? AND housing_type_id IS NULL AND revision=?");
                    $q->execute([$row['classification'],$row['position'],$row['description'],$row['quantity'],$reference,$row['target_id'],$building,$row['target_revision']]);
                    if ($q->rowCount()!==1) throw new DomainException('Het gekozen bouwdeel is niet beschikbaar of is gewijzigd.');
                    $id=$row['target_id'];$revision=$row['target_revision']+1;
                } else {
                    $id=$repository->create($building,null,$row['classification'],$row['position'],$row['description'],'st',$row['quantity'],'drawing',$reference);$revision=1;
                }
                $row['element_id']=$id;$row['element_revision']=$revision;$row['source_reference']=$reference;$row['reviewed_by']=$actor;$row['reviewed_at']=gmdate('c');$elements[]=$row;
            }
            (new OfficeBuildingAudit($this->db))->record($building,$actor,'updated','deal',$scope['deal_id'],['elements'=>$before],
                ['document_takeoff_id'=>$proposal['id'],'review_hash'=>$hash,'draft_id'=>$draft,'documents'=>array_values($proposal['documents']),
                    'elements'=>$elements,'reason'=>$reason,'review_status'=>'accepted']);
            $this->db->commit();return ['status'=>'published','elements'=>$elements];
        } catch (Throwable $error) { if ($this->db->inTransaction()) $this->db->rollBack();throw $error; }
    }

    /** Only geometry tied to the exact current canonical element/revision is returned. */
    public function reviewedGeometry(int $actor,int $draft,int $building,int $element,bool $lock=false): ?array
    {
        $scope=$this->scope($actor,$draft,$building,$lock);
        $suffix=$lock&&$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$this->db->prepare('SELECT source_reference,revision,quantity FROM office_building_elements WHERE id=? AND building_id=?'.$suffix);$q->execute([$element,$building]);$current=$q->fetch(PDO::FETCH_ASSOC);
        if (!$current||!preg_match('/^office-doc:([1-9][0-9]*):([a-f0-9]{64}):takeoff:([a-f0-9]{32}):row:([0-9]+)$/D',(string)$current['source_reference'],$match)) return null;
        $source=$this->document($actor,$building,(int)$match[1],$lock,$lock);if (!hash_equals($source['sha256'],$match[2])) return null;
        $json=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?"JSON_UNQUOTE(JSON_EXTRACT(after_json,'$.document_takeoff_id'))":"json_extract(after_json,'$.document_takeoff_id')";
        $q=$this->db->prepare('SELECT after_json FROM office_building_audit_events WHERE building_id=? AND context_type=? AND context_id=? AND '.$json.'=? ORDER BY id DESC LIMIT 1'.$suffix);$q->execute([$building,'deal',$scope['deal_id'],$match[3]]);$raw=$q->fetchColumn();
        if ($raw===false) return null;$data=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        if (($data['draft_id']??null)!==$draft || ($data['review_status']??null)!=='accepted') return null;
        $matched=false;
        foreach ($data['documents']??[] as $reviewed) {
            if ((int)($reviewed['id']??0)===(int)$match[1] && ($reviewed['sha256']??null)===$source['sha256']
                && ($reviewed['context_hash']??null)===$source['context_hash']) {$matched=true;break;}
        }
        if (!$matched) return null;
        foreach ($data['elements']??[] as $row) if (($row['element_id']??null)===$element&&($row['element_revision']??null)===(int)$current['revision']
            &&($row['source_reference']??'')===$current['source_reference']&&bccomp($row['quantity'],(string)$current['quantity'],4)===0)
            return ['width_m'=>$row['width_m'],'height_m'=>$row['height_m'],'area_m2'=>$row['area_m2'],'perimeter_m'=>$row['perimeter_m'],
                'source_reference'=>$current['source_reference'],'document_context_hash'=>$source['context_hash'],'document_id'=>(int)$match[1],'source_page'=>$row['source']['source_page']??null,'reviewed_by'=>$row['reviewed_by'],
                'element_revision'=>(int)$current['revision'],'quantity'=>(string)$current['quantity']];
        return null;
    }
}
