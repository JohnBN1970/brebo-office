<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use Closure;
use DomainException;
use PDO;
use Throwable;

foreach (['OfficeCalcAiProposal','OfficeCalcAiProposalStore','OfficeCalcCrmDraftAccess','OfficeCalcCrmDraftLineRepository','OfficeCalcDraftCollaboration','OfficeCalcLaborNorm','OfficeCalcQuantityAdjustments'] as $class) require_once __DIR__.'/'.$class.'.php';
foreach (['OfficeAiKnowledgeStore','OfficeAiKnowledgeContext','OfficeAiKnowledgeAccess','OfficeAiKnowledgeView','OfficeAiProposalClient'] as $class) require_once __DIR__.'/../Documents/'.$class.'.php';
require_once __DIR__.'/../Project/OfficeNativeProjectAccess.php';

/** Proposal -> explicit review -> existing canonical write, with one atomic audit/decision. */
final class OfficeCalcAiAssistant
{
    private readonly Closure $rights;
    private readonly Closure $provider;
    private readonly OfficeCalcAiProposalStore $store;
    private readonly \Brebo\Office\Documents\OfficeAiKnowledgeContext $knowledge;

    /** Provider injection is trusted server configuration/test wiring, never a request parameter. */
    public function __construct(private readonly PDO $db, callable $rights, ?Closure $provider=null)
    {
        $this->rights=Closure::fromCallable($rights);
        $access=new \Brebo\Office\Documents\OfficeAiKnowledgeAccess($db);
        $this->knowledge=new \Brebo\Office\Documents\OfficeAiKnowledgeContext(new \Brebo\Office\Documents\OfficeAiKnowledgeStore($db,Closure::fromCallable($access)));
        $client=new \Brebo\Office\Documents\OfficeAiProposalClient($this->knowledge);
        $this->provider=$provider??static fn(int $actor,int $draft,string $task,array $knowledge): array=>$client->proposeCalculation((string)$actor,(string)$draft,$task,$knowledge);
        $this->store=new OfficeCalcAiProposalStore($db,fn(int $actor,int $draft): bool=>$this->authorized($actor,$draft));
    }

    public static function available(): bool
    {
        if (getenv('OFFICE_BASE_PATH')!=='/office-test') return false;
        foreach (['OFFICE_TEST_AI_PROPOSALS_ENABLED','OFFICE_TEST_AI_CALCULATION_ENABLED','OFFICE_CALC_AI_PROPOSALS_SCHEMA_VERIFIED',
            'OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'] as $flag)
            if (getenv($flag)!=='enabled') return false;
        return true;
    }

    private function authorized(int $actor,int $draft): bool
    {
        return self::available() && (new OfficeCalcCrmDraftAccess($this->db))->canManage($actor,$draft,$this->rights)
            && (new OfficeCalcDraftCollaboration($this->db))->canEdit($actor,$draft);
    }

    private function assertAccess(int $actor,int $draft): void
    {
        if (!$this->authorized($actor,$draft)) throw new DomainException('Geen toegang tot de calculatiespecialist.');
    }

    private function lockDraft(int $actor,int $draft): void
    {
        if (!$this->db->inTransaction()) throw new DomainException('Calculatietransactie ontbreekt.');
        $q=$this->db->prepare('SELECT id FROM office_calc_crm_drafts WHERE id=?'.($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
        $q->execute([$draft]);if (!$q->fetchColumn()) throw new DomainException('Calculatie ontbreekt.');
        $this->assertAccess($actor,$draft);
    }

    private function knowledgeSelection(array $selection): array
    {
        if ($selection===[]) return [];
        $id=$selection['project_id']??null;$domain=$selection['domain']??null;$ids=$selection['ids']??null;
        if ((!is_int($id)&&!is_string($id)) || !preg_match('/^[1-9][0-9]{0,17}$/D',(string)$id)
            || !is_string($domain) || !isset(\Brebo\Office\Documents\OfficeAiKnowledgeView::DOMAINS[$domain])
            || !is_array($ids) || !array_is_list($ids) || count($ids)<1 || count($ids)>20)
            throw new DomainException('Selecteer expliciet een toegankelijk kennisproject, kennisgebied en goedgekeurde kennis.');
        return ['project_id'=>(int)$id,'domain'=>$domain,'ids'=>$ids];
    }

    private function knowledgeSnapshot(int $actor,array $selection,bool $lock=false): array
    {
        if ($selection===[]) return [];
        try { $rows=$this->knowledge->select((string)$actor,(string)$selection['project_id'],$selection['domain'],$selection['ids'],$lock); }
        catch (\RuntimeException) { throw new DomainException('De geselecteerde projectkennis is niet meer beschikbaar binnen je leesrechten of goedkeuring.'); }
        return array_map(static fn(array $row):array=>['id'=>$row['id'],'revision'=>$row['revision'],'title'=>$row['title'],
            'source'=>$row['source'],'content_hash'=>hash('sha256',OfficeCalcAiProposalStore::json($row))],$rows);
    }

    private function element(int $draft,int $id,int $revision,bool $lock=false): ?array
    {
        if ($id===0 && $revision===0) return null;
        foreach (['OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED','OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED'] as $flag)
            if (getenv($flag)!=='enabled') throw new DomainException('Bouwdeelcontext is nog niet beschikbaar.');
        if ($id<1 || $revision<1) throw new DomainException('Kies een actueel bouwdeel met bronrevisie.');
        $q=$this->db->prepare('SELECT e.id,e.building_id,e.housing_type_id,e.revision,e.quantity,e.unit,e.description,e.source_kind,e.source_reference FROM office_building_elements e
            JOIN office_crm_deal_buildings b ON b.building_id=e.building_id JOIN office_calc_crm_drafts d ON d.opportunity_id=b.opportunity_id
            LEFT JOIN office_housing_types h ON h.id=e.housing_type_id AND h.building_id=e.building_id
            WHERE d.id=? AND e.id=? AND (e.housing_type_id IS NULL OR h.id IS NOT NULL)'.($lock&&$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
        $q->execute([$draft,$id]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==1 || (int)$rows[0]['revision']!==$revision) throw new DomainException('Het geselecteerde bouwdeel is gewijzigd of hoort niet bij deze Deal.');
        $row=$rows[0];
        foreach (['id','building_id','revision'] as $key) $row[$key]=(int)$row[$key];
        $row['housing_type_id']=$row['housing_type_id']===null?null:(int)$row['housing_type_id'];
        $row['quantity']=(string)$row['quantity'];
        return $row;
    }

    private function context(int $actor,int $draft,array $selection,string $expected,array $knowledge): array
    {
        $this->assertAccess($actor,$draft);
        $ids=$selection['line_ids']??[];
        if (!is_array($ids)||!array_is_list($ids)||count($ids)>20||count($ids)!==count(array_unique($ids,SORT_REGULAR))) throw new DomainException('Selecteer maximaal twintig unieke calculatieregels.');
        foreach ($ids as $id) if (!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{1,60}$/D',$id)) throw new DomainException('Ongeldige regelselectie.');
        $width=trim((string)($selection['width_m']??''));$height=trim((string)($selection['height_m']??''));
        if (($width==='')!==($height==='')) throw new DomainException('Geef breedte en hoogte samen op.');
        if ($width!=='') { $width=OfficeCalcAiProposal::number(str_replace(',','.',$width),true);$height=OfficeCalcAiProposal::number(str_replace(',','.',$height),true); }
        $normalized=['line_ids'=>$ids,'element_id'=>(int)($selection['element_id']??0),'element_revision'=>(int)($selection['element_revision']??0),'width_m'=>$width,'height_m'=>$height];
        $audit=new OfficeCalcDraftCollaboration($this->db);$state=$audit->state($draft);$audit->expect($expected,$state);
        $lines=[];
        foreach ((new OfficeCalcCrmDraftLineRepository($this->db))->list($draft,$actor,$this->rights) as $line)
            if (in_array($line['line_id'],$ids,true)) $lines[$line['line_id']]=$line;
        if (count($lines)!==count($ids)) throw new DomainException('Een geselecteerde calculatieregel is niet beschikbaar.');
        $element=$this->element($draft,$normalized['element_id'],$normalized['element_revision']);
        if ($lines===[] && $element===null) throw new DomainException('Selecteer eerst calculatieregels of een bouwdeel.');
        $knowledge=$this->knowledgeSelection($knowledge);$sources=$this->knowledgeSnapshot($actor,$knowledge);
        $refs=array_map(static fn(string $id):string=>'calculation-line:'.$id,array_keys($lines));
        if ($element!==null) $refs[]='building-element:'.$element['id'].'@'.$element['revision'];
        foreach ($sources as $source) $refs[]='knowledge:'.$source['id'].'@'.$source['revision'];
        return ['draft_id'=>$draft,'revision_token'=>$expected,'selection'=>$normalized,'lines'=>$lines,'element'=>$element,
            'knowledge_selection'=>$knowledge,'knowledge'=>$sources,'source_refs'=>$refs];
    }

    public function suggest(int $actor,int $draft,string $mode,string $question,array $selection,string $expected,array $knowledge=[]): array
    {
        if ($this->db->inTransaction() || !in_array($mode,['recipe','quantity','labor_norm','review'],true) || trim($question)==='' || mb_strlen($question)>2000)
            throw new DomainException('Kies een vraag van maximaal 2000 tekens.');
        $this->db->beginTransaction();
        try { $this->lockDraft($actor,$draft);$context=$this->context($actor,$draft,$selection,$expected,$knowledge);$this->db->commit(); }
        catch (Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack();throw $e; }
        $selected=[];
        foreach ($context['lines'] as $id=>$line) {
            $fields=OfficeCalcAiProposal::allowedLineFields($line);
            $selected[]=['line_id'=>$id,'description'=>$line['description'],'cost_type'=>$line['cost_type'],'unit'=>$line['unit'],
                'net_quantity'=>$line['net_quantity_decimal'],'gross_quantity'=>$line['quantity_decimal'],'labor_norm'=>$line['labor_norm'],
                'unit_price'=>$line['unit_cost_decimal'],'allowed_fields'=>$fields,'source_ref'=>'calculation-line:'.$id];
        }
        $task=OfficeCalcAiProposalStore::json(['instruction'=>'Uitsluitend voorstel. quantity betekent nettohoeveelheid. Onbekende norm/prijs blijft null. Gebruik alleen bronrefs en allowed_fields; bestaande receptregels niet los wijzigen. Een nieuw recept heeft menselijke bevestiging en alle ontbrekende waarden nodig.',
            'mode'=>$mode,'question'=>trim($question),'draft_id'=>$draft,'revision_token'=>$expected,'lines'=>$selected,
            'building_element'=>$context['element'],'width_m'=>$context['selection']['width_m'],'height_m'=>$context['selection']['height_m'],
            'source_refs'=>$context['source_refs']]);
        if (strlen($task)>12000) throw new DomainException('De geselecteerde context is te groot. Kies minder regels of een kortere vraag.');
        try { $result=($this->provider)($actor,$draft,$task,$context['knowledge_selection']); }
        catch (Throwable $error) { throw new DomainException('De calculatiespecialist kon geen voorstel leveren. Je invoer is behouden; probeer het later opnieuw.',0,$error); }
        if (!is_array($result) || !is_string($result['text']??null) || mb_strlen($result['text'])>12000
            || ($result['humanReviewRequired']??null)!==true || ($result['suggestedTools']??null)!==[])
            throw new DomainException('Het AI-antwoord voldoet niet aan het voorstelcontract.');
        $proposals=[];$seen=[];
        foreach (['calculationProposals'=>'line','recipeProposals'=>'recipe'] as $key=>$kind) {
            $rows=$result[$key]??[];
            if (!is_array($rows)||!array_is_list($rows)||count($rows)>($kind==='line'?20:1)) throw new DomainException('Te veel of ongeldige AI-voorstellen.');
            foreach ($rows as $row) {
                if (!is_array($row)) throw new DomainException('Ongeldig AI-voorstel.');
                $proposal=OfficeCalcAiProposal::validate([...$row,'kind'=>$kind],$context);
                $identity=$kind==='recipe'?'recipe':$proposal['line_id'].':'.$proposal['field'];
                if (isset($seen[$identity])) throw new DomainException('Dubbel voorstel voor dezelfde regel.');
                $seen[$identity]=true;$proposals[]=$proposal;
            }
        }
        if ($proposals===[]) $proposals[]=['kind'=>'advice','reason'=>$result['text']];
        $batch=bin2hex(random_bytes(16));$ids=[];
        $this->db->beginTransaction();
        try {
            $this->lockDraft($actor,$draft);
            $current=$this->context($actor,$draft,$selection,$expected,$knowledge);
            if (OfficeCalcAiProposalStore::json($current)!==OfficeCalcAiProposalStore::json($context)) throw new DomainException('De broncontext is gewijzigd tijdens het AI-verzoek. Vraag opnieuw een voorstel.');
            foreach ($proposals as $proposal) $ids[]=$this->store->create($actor,$draft,$batch,$context,$proposal,$result['text']);
            $this->db->commit();
        } catch (Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack();throw $e; }
        return ['batch_id'=>$batch,'text'=>$result['text'],'humanReviewRequired'=>true,'proposal_ids'=>$ids,
            'proposals'=>array_map(fn(string $id):array=>$this->store->read($actor,$draft,$id),$ids)];
    }

    public function list(int $actor,int $draft): array
    {
        $rows=[];
        $this->assertAccess($actor,$draft);
        $audit=new OfficeCalcDraftCollaboration($this->db);$current=$audit->token($audit->state($draft));
        foreach ($this->store->list($actor,$draft) as $row) {
            // A draft collaborator does not inherit the requester's project knowledge grant.
            try { $this->knowledgeSnapshot($actor,$row['context']['knowledge_selection']); }
            catch (DomainException) { continue; }
            $row['stale']=!hash_equals($row['revision_token'],$current);
            $rows[]=$row;
        }
        return $rows;
    }

    public function get(int $actor,int $draft,string $id): array
    {
        $row=$this->store->read($actor,$draft,$id);
        $this->knowledgeSnapshot($actor,$row['context']['knowledge_selection']);
        return $row;
    }

    /** Existing project-only knowledge catalogue; no permission is inherited from the calculation. */
    public function knowledgeOptions(int $actor,int $draft,int $project,string $domain='calculation'): array
    {
        $this->assertAccess($actor,$draft);
        if ($project<1 || !isset(\Brebo\Office\Documents\OfficeAiKnowledgeView::DOMAINS[$domain])) throw new DomainException('Kies een geldig kennisproject en kennisgebied.');
        $access=new \Brebo\Office\Documents\OfficeAiKnowledgeAccess($this->db);
        $store=new \Brebo\Office\Documents\OfficeAiKnowledgeStore($this->db,Closure::fromCallable($access));
        try { return array_values(array_filter($store->catalogue((string)$actor,'project',(string)$project,$domain),static fn(array $row):bool=>$row['status']==='approved')); }
        catch (\RuntimeException) { throw new DomainException('Geen leesrecht op goedgekeurde kennis in dit project.'); }
    }

    public function review(int $actor,int $draft,string $id,string $decision,string $reason,string $expected,array $adjustment=[],?OfficeCalcDraftMaterialSource $materials=null): array
    {
        $reason=trim($reason);
        if ($this->db->inTransaction() || !in_array($decision,['apply','adjust','reject'],true) || $reason==='' || mb_strlen($reason)>1000
            || ($decision!=='adjust' && $adjustment!==[])) throw new DomainException('Geef een expliciete beoordeling met reden.');
        $review=['decision'=>$decision,'reason'=>$reason,'adjustment'=>$adjustment];
        $row=$this->store->read($actor,$draft,$id);$context=$row['context'];
        $this->knowledgeSnapshot($actor,$context['knowledge_selection']);
        if ($row['status']!=='pending') {
            if (($row['status']==='applied'&&$decision!=='reject'||$row['status']==='rejected'&&$decision==='reject')
                && (string)$row['reviewed_json']===OfficeCalcAiProposalStore::json($review)) return ['id'=>$id,'status'=>$row['status'],'idempotent'=>true];
            throw new DomainException('Dit voorstel is al anders beoordeeld.');
        }
        if ($decision==='reject') {
            $this->db->beginTransaction();
            try { $this->lockDraft($actor,$draft);$this->store->finish($actor,$draft,$id,'rejected',$review,null);$this->db->commit(); }
            catch (Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack();throw $e; }
            return ['id'=>$id,'status'=>'rejected','idempotent'=>false];
        }
        if (!hash_equals((string)$row['revision_token'],$expected)) throw new DomainException('Dit voorstel hoort bij een andere revisie. Vraag een nieuw voorstel.');
        $current=$this->context($actor,$draft,$context['selection'],$expected,$context['knowledge_selection']);
        if (OfficeCalcAiProposalStore::json($current)!==OfficeCalcAiProposalStore::json($context)) throw new DomainException('De voorstelbron is gewijzigd. Vraag een nieuw voorstel.');
        $proposal=$row['payload'];
        $finish=function(PDO $connection) use($actor,$draft,$id,$context,$review,$row):void {
            if ($connection!==$this->db || !$connection->inTransaction()) throw new DomainException('Voorstel en calculatie moeten één transactie gebruiken.');
            $locked=$this->store->read($actor,$draft,$id,true);
            if ($locked['status']!=='pending'||!hash_equals($locked['payload_sha256'],$row['payload_sha256'])||!hash_equals($locked['context_sha256'],$row['context_sha256'])) throw new DomainException('Dit voorstel is inmiddels gewijzigd of beoordeeld.');
            if ($this->knowledgeSnapshot($actor,$context['knowledge_selection'],true)!==$context['knowledge']) throw new DomainException('De kennisbron is gewijzigd of ingetrokken.');
            $element=$context['element'];
            if ($element!==null && $this->element($draft,$element['id'],$element['revision'],true)!==$element) throw new DomainException('De bouwdeelbron is gewijzigd.');
            $audit=new OfficeCalcDraftCollaboration($connection);$after=$audit->state($draft);
            $audit->record($draft,$actor,'revision_saved','AI-voorstel '.$id.' beoordeeld: '.mb_substr($review['reason'],0,900),$after,$after);
            $this->store->finish($actor,$draft,$id,'applied',$review,$audit->token($audit->state($draft)));
        };
        $repo=new OfficeCalcCrmDraftLineRepository($this->db);
        try {
            if ($proposal['kind']==='line') $this->applyLine($repo,$actor,$draft,$proposal,$context,$decision==='adjust'?$adjustment:[],$expected,$reason,$id,$finish);
            elseif ($proposal['kind']==='recipe') {
                $input=$this->recipeInput($row,$decision==='adjust'?$adjustment:[]);
                $repo->saveBuildingRecipe($draft,$actor,$context['element']['id'],$context['element']['revision'],$input,$this->rights,$expected,$materials,$finish);
            } else throw new DomainException('Dit advies bevat geen toepasbare wijziging. Gebruik het gewone calculatieformulier.');
        } catch (Throwable $error) {
            $again=$this->store->read($actor,$draft,$id);
            if ($again['status']==='applied' && (string)$again['reviewed_json']===OfficeCalcAiProposalStore::json($review)) return ['id'=>$id,'status'=>'applied','idempotent'=>true];
            throw $error;
        }
        return ['id'=>$id,'status'=>'applied','idempotent'=>false];
    }

    /** Ordinary nested form values; no raw JSON editor is required. */
    public function recipeInput(array $row,array $adjustment=[],bool $requireComplete=true): array
    {
        $proposal=$row['payload'];$context=$row['context'];
        if (($proposal['kind']??null)!=='recipe') throw new DomainException('Dit voorstel is geen recept.');
        $input=['recipe_instance_id'=>'ai'.substr((string)$row['id'],0,26),'recipe_name'=>$proposal['name'],'recipe_quantity'=>'',
            'width_m'=>$context['selection']['width_m'],'height_m'=>$context['selection']['height_m'],'lines'=>$proposal['lines']];
        if ($adjustment!==[]) {
            if (array_keys($adjustment)!==['input'] || !is_array($adjustment['input'])) throw new DomainException('Ongeldige receptbeoordeling.');
            $candidate=$adjustment['input'];
            if (isset($candidate['recipe_instance_id']) && $candidate['recipe_instance_id']!==$input['recipe_instance_id']) throw new DomainException('De identiteit van het AI-recept mag niet worden gewijzigd.');
            $input=array_replace($input,$candidate);$input['recipe_instance_id']='ai'.substr((string)$row['id'],0,26);
        }
        foreach ($requireComplete?($input['lines']??[]):[] as $line) {
            if (!is_array($line) || ($line['factor']??null)===null || trim((string)$line['factor'])===''
                || ((($line['unit_cost']??null)===null || trim((string)$line['unit_cost'])==='') && trim((string)($line['price_id']??''))==='' && trim((string)($line['rate_code']??''))===''))
                throw new DomainException('Vul iedere ontbrekende norm en prijs expliciet in of kies een gecontroleerde catalogusbron.');
        }
        return $input;
    }

    private function applyLine(OfficeCalcCrmDraftLineRepository $repo,int $actor,int $draft,array $proposal,array $context,array $adjustment,string $expected,string $reason,string $id,Closure $finish): void
    {
        if ($adjustment!==[] && array_keys($adjustment)!==['value']) throw new DomainException('Alleen de voorgestelde waarde mag hier worden aangepast.');
        $field=$proposal['field'];$value=$adjustment['value']??$proposal['proposed_value'];
        if ($value===null) throw new DomainException('Vul de ontbrekende waarde expliciet in bij Aanpassen en toepassen.');
        $value=OfficeCalcAiProposal::number(str_replace(',','.',(string)$value),$field==='quantity');
        $line=$context['lines'][$proposal['line_id']];$net=$field==='quantity'?$value:$line['net_quantity_decimal'];
        $quantity=$net;$cost=$field==='unit_price'?$value:$line['unit_cost_decimal'];
        $loss=$line['material_loss_percent'];$extra=$line['extra_labor_hours'];
        if ($loss!==null) $quantity=OfficeCalcQuantityAdjustments::material($net,$loss,$cost)['gross_quantity'];
        elseif ($extra!==null) $quantity=OfficeCalcQuantityAdjustments::labor($net,$extra,$cost)['total_hours'];
        $labor=null;
        if ($line['labor_driver']!==null) {
            $driver=$field==='labor_norm'?'norm':$line['labor_driver'];
            $input=$field==='labor_norm'?$value:($driver==='norm'?$line['labor_norm']:$line['labor_hours']);
            $labor=['driver'=>$driver,'input'=>$input,'hourly_rate'=>$line['labor_hourly_rate'],'rate_code'=>(string)($line['labor_rate_code']??'')];
            $cost=OfficeCalcLaborNorm::calculate($quantity,$driver,$input,$line['labor_hourly_rate'])['labor_unit_cost'];
        }
        $components=$line['cost_components'];$components[$line['cost_type']]=$cost;
        $metadata=getenv('OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED')==='enabled'?['net_quantity'=>$net,'material_loss_percent'=>$loss,'extra_labor_hours'=>$extra]:null;
        $repo->save($draft,$actor,$line['line_id'],$line['cost_type'],$line['description'],max(1,(int)$quantity),0,null,$this->rights,$expected,
            'AI-voorstel '.$id.' · '.mb_substr($reason,0,900),$quantity,$cost,$line['unit'],null,$metadata,$labor,$components,null,null,null,$finish);
    }
}
