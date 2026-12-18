<?php
declare(strict_types=1);
namespace Brebo\Office\Process;

use PDO;
use InvalidArgumentException;
use DomainException;

require_once __DIR__.'/OfficeLeadQualification.php';

/** Additional questions in the existing FR-201 JSON and immutable event stream. */
final class OfficeLeadQualificationReview
{
    public const DECISIONS=['continue'=>'Doorzetten naar Deal','information'=>'Informatie opvragen','park'=>'Parkeren','decline'=>'Afwijzen'];
    public const STAGES=['continue'=>'qualified','information'=>'contacted','park'=>'onhold','decline'=>'rejected'];
    public const FIELDS=[
        'customer_type'=>['Klanttype',['unknown'=>'Onbekend','supplier'=>'Toeleverancier','main_contractor'=>'Hoofdleverancier','private'=>'Particulier','other'=>'Overig zakelijk']],
        'partners'=>['Betrokken partners',[]],
        'size'=>['Omvang / schaal van de opdracht',[]],
        'fit'=>['Past deze opdracht bij onze dienstverlening en capaciteit?',['unknown'=>'Onbekend','yes'=>'Ja','no'=>'Nee']],
        'cir_entity'=>['Uitsluitend rechtspersoon gecontroleerd (geen natuurlijke persoon)',['unknown'=>'Niet bevestigd','yes'=>'Bevestigd']],
        'cir_status'=>['CIR — resultaat',['unknown'=>'Niet uitgevoerd','no_hit'=>'Geen treffer','hit'=>'Treffer op KvK','uncertain'=>'Identiteit onzeker','unavailable'=>'Register niet beschikbaar']],
        'cir_date'=>['CIR — controledatum',[]],
        'cir_reference'=>['CIR — publicatiereferentie / korte controletoelichting',[]],
        'credit_doubt'=>['Aanvullende zakelijke twijfel?',['unknown'=>'Onbekend','yes'=>'Ja','no'=>'Nee']],
        'debtt_status'=>['Debtt — handmatige tweede lijn',['unknown'=>'Niet aangevraagd','requested'=>'Aangevraagd','completed'=>'Beoordeeld','unavailable'=>'Niet beschikbaar']],
        'debtt_date'=>['Debtt — datum',[]],
        'debtt_result'=>['Debtt — zakelijke uitkomst / interne referentie (geen rapportinhoud)',[]],
    ];
    public static function normalize(string $key,mixed $value): string
    {
        if (!isset(self::FIELDS[$key])||!is_string($value)||strlen($value)>2000) throw new InvalidArgumentException('Ongeldig kwalificatieveld');
        $value=trim($value);
        $options=self::FIELDS[$key][1];
        if ($options!==[]&&!isset($options[$value])) throw new InvalidArgumentException('Ongeldige keuze');
        if (in_array($key,['cir_date','debtt_date'],true)&&$value!=='') {
            $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);
            if (!$d||$d->format('Y-m-d')!==$value||$value>date('Y-m-d')) throw new InvalidArgumentException('Ongeldige datum');
        }
        return $value;
    }
    public static function relation(PDO $db,int $leadId,bool $lock=false): array
    {
        $q=$db->prepare('SELECT r.id,r.relation_kind,r.display_name,r.legal_name,r.chamber_of_commerce,r.country_code,r.phone FROM office_crm_leads l JOIN office_crm_relations r ON r.id=l.relation_id AND r.status=\'active\' WHERE l.id=?'.($lock&&$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
        $q->execute([$leadId]); return $q->fetch(PDO::FETCH_ASSOC)?:[];
    }
    public static function identity(array $relation): string
    {
        if (($relation['relation_kind']??'')!=='company'||($relation['country_code']??'')!=='NL'||!preg_match('/^[0-9]{8}$/D',(string)($relation['chamber_of_commerce']??''))) return '';
        return hash('sha256',json_encode([$relation['id'],$relation['chamber_of_commerce'],$relation['legal_name'],$relation['display_name']],JSON_THROW_ON_ERROR));
    }
    public static function checks(array $data,array $relation): array
    {
        $business=self::identity($relation)!==''&&($data['cir_entity']??'')==='yes'&&($data['customer_type']??'')!=='private';
        $cir=$data['cir_status']??'unknown'; $debtt=$data['debtt_status']??'unknown';
        if (!$business&&($cir!=='unknown'||$debtt!=='unknown')) throw new InvalidArgumentException('Alleen bevestigde Nederlandse rechtspersoon met KvK');
        if ($cir!=='unknown'&&(empty($data['cir_date'])||empty($data['cir_reference']))) throw new InvalidArgumentException('CIR datum en toelichting vereist');
        if ($debtt!=='unknown'&&(!in_array($cir,['hit','uncertain','unavailable'],true)&&($data['credit_doubt']??'')!=='yes')) throw new InvalidArgumentException('Tweede lijn alleen bij signaal of twijfel');
        if ($debtt!=='unknown'&&empty($data['debtt_date'])) throw new InvalidArgumentException('Debtt datum vereist');
        if ($debtt==='completed'&&empty($data['debtt_result'])) throw new InvalidArgumentException('Debtt uitkomst vereist');
        return [$cir,$debtt];
    }
    public static function advice(array $data): string
    {
        if (($data['fit']??'')==='no') return 'Afwijzing overwegen — dienstverlening of capaciteit past niet. Medewerker beslist.';
        if (($data['fit']??'')!=='yes'||OfficeLeadQualification::services($data)===[]||empty($data['scope'])||empty($data['location'])||empty($data['planning'])||in_array($data['customer_type']??'unknown',['unknown',''],true)) return 'Informatie opvragen — essentiële intakegegevens ontbreken.';
        $cir=$data['cir_status']??'unknown'; $debtt=$data['debtt_status']??'unknown';
        if (in_array($cir,['hit','uncertain','unavailable'],true)) return 'Inhoudelijk passend, maar er is een zakelijk kredietsignaal of de controle is onzeker/niet beschikbaar. Beoordeel dit handmatig; geen automatische afwijzing.';
        if ($debtt==='requested'||$debtt==='unavailable') return 'Inhoudelijk passend; de tweede-lijns Debtt-controle is nog niet afgerond of niet beschikbaar. Beoordeel handmatig voordat verplichtingen worden aangegaan.';
        if ($debtt==='completed') return 'Inhoudelijk passend; de handmatige Debtt-uitkomst is vastgelegd en vraagt menselijke beoordeling.';
        if ($cir==='no_hit') return 'Passend op basis van de ingevulde intake. CIR gaf geen treffer; dat is geen bewijs van kredietwaardigheid. Medewerker beslist.';
        return 'Passend op basis van de ingevulde intake. Medewerker beslist.';
    }
    public static function leadFingerprint(PDO $db,int $leadId): string
    {
        $q=$db->prepare('SELECT title,description,relation_id,contact_name,contact_email,owner_operator_id FROM office_crm_leads WHERE id=?');
        $q->execute([$leadId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        return $row?hash('sha256',json_encode($row,JSON_THROW_ON_ERROR)):'';
    }
    public static function validDecision(array $data,array $relation,int $actor,string $leadFingerprint): bool
    {
        return ($data['decision']??'')==='continue'&&($data['decision_actor']??'')===(string)$actor
            &&($data['decision_relation']??'')===(string)($relation['id']??'')
            &&($data['decision_identity']??'')===self::identity($relation)
            &&$leadFingerprint!==''&&($data['decision_lead']??'')===$leadFingerprint;
    }
    /** One amount per Deal; equal discipline set, EUR, actual accepted price or
     * verified current approved calculation-backed quotation, never costs or forecasts. */
    public static function estimate(PDO $db,array $data,int $actor): array
    {
        $services=OfficeLeadQualification::services($data); sort($services);
        if (!$services||getenv('OFFICE_CRM_DEAL_CATEGORIES_SCHEMA_VERIFIED')!=='enabled') return ['count'=>0,'reason'=>'Selecteer eerst diensten; categoriegegevens moeten beschikbaar zijn.'];
        $q=$db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1');
        $q->execute([$actor]); if (!$q->fetchColumn()) return ['count'=>0,'reason'=>'Geen rechten voor commerciële referenties.'];
        $rows=$db->query("SELECT o.id,c.category_code FROM office_crm_opportunities o JOIN office_crm_deal_categories c ON c.opportunity_id=o.id WHERE o.currency='EUR' ORDER BY o.id,c.category_code")->fetchAll(PDO::FETCH_ASSOC);
        $categories=[]; foreach($rows as $r) $categories[(int)$r['id']][]=$r['category_code'];
        $matches=[]; foreach($categories as $id=>$codes){$codes=array_values(array_unique($codes));sort($codes);if($codes===$services)$matches[$id]=true;}
        $amounts=[]; $source=[];
        if (!$matches) return ['count'=>0,'reason'=>'Geen vergelijkbare Deals gevonden.'];
        if(getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')==='enabled'){
            $q=$db->query("SELECT a.opportunity_id,a.contract_amount_ex_vat_cents FROM office_commercial_acceptances a JOIN office_crm_opportunities o ON o.id=a.opportunity_id WHERE o.currency='EUR' AND o.stage='won' ORDER BY a.accepted_at DESC");
            foreach($q as $r){$id=(int)$r['opportunity_id'];$v=(string)$r['contract_amount_ex_vat_cents'];if(isset($matches[$id])&&!isset($amounts[$id])&&preg_match('/^[1-9][0-9]{0,13}$/D',$v)){$amounts[$id]=(int)$v;$source[$id]='contract';}}
            $q=$db->query("SELECT q.opportunity_id,v.snapshot_json,v.snapshot_sha256 FROM office_quotations q JOIN office_crm_opportunities o ON o.id=q.opportunity_id AND o.stage='won' AND o.currency='EUR' JOIN office_quotation_versions v ON v.quotation_id=q.id AND v.version=q.version JOIN office_quotation_budget_bindings b ON b.quotation_id=q.id AND b.quotation_version=v.version AND b.opportunity_id=q.opportunity_id WHERE q.status='accepted' AND q.approved_by IS NOT NULL AND q.approved_at IS NOT NULL ORDER BY q.id DESC");
            foreach($q as $r){$id=(int)$r['opportunity_id'];if(!isset($matches[$id])||isset($amounts[$id]))continue;
                $raw=(string)$r['snapshot_json'];if(!hash_equals(hash('sha256',$raw),(string)$r['snapshot_sha256']))continue;
                $s=json_decode($raw,true);$v=(string)($s['amount_ex_vat_cents']??'');if(($s['currency']??'')==='EUR'&&preg_match('/^[1-9][0-9]{0,13}$/D',$v)){$amounts[$id]=(int)$v;$source[$id]='calc';}
            }
        }
        if (getenv('OFFICE_CALC_EXTERNAL_HISTORY_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_TEST_CALC_EXTERNAL_CONFIRM_ENABLED')==='enabled'
            &&getenv('OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED')==='enabled') {
            require_once __DIR__.'/../Calculation/OfficeCalcExternalHistoryStore.php';
            $acl="(d.project_id IS NULL AND c.office_project_id IS NULL AND (d.created_by=? OR EXISTS (SELECT 1 FROM office_calc_crm_draft_collaborators k WHERE k.draft_id=d.id AND k.operator_id=?)))";
            $params=[$actor,$actor];
            if (getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')==='enabled') {
                $acl.=" OR (d.project_id IS NOT NULL AND (c.office_project_id IS NULL OR c.office_project_id=d.project_id) AND EXISTS (SELECT 1 FROM office_calc_crm_acceptance_transfers t WHERE t.office_project_id=d.project_id AND t.crm_opportunity_id=d.opportunity_id AND t.calculation_id=d.calculation_id) AND EXISTS (SELECT 1 FROM office_project_memberships m WHERE m.project_id=d.project_id AND m.operator_id=? AND m.permission IN ('read','manage')))";
                $params[]=$actor;
            }
            $q=$db->prepare("SELECT d.opportunity_id,s.version_id FROM office_calc_crm_drafts d JOIN office_crm_opportunities o ON o.id=d.opportunity_id AND o.stage='won' AND o.currency='EUR' JOIN calculations c ON c.office_calculation_id=d.calculation_id JOIN office_calc_external_version_sources s ON s.calculation_id=c.id WHERE s.confirmed_by IS NOT NULL AND (".$acl.") ORDER BY s.modified_at_utc DESC,s.version_id DESC");
            $q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
            $db->beginTransaction();
            try {
                foreach($rows as $r){
                    $id=(int)$r['opportunity_id'];if(!isset($matches[$id])||isset($amounts[$id]))continue;
                    try {$price=\Brebo\Office\Calculation\OfficeCalcExternalHistoryStore::confirmedCommercialSnapshot($db,(int)$r['version_id']);}
                    catch (DomainException $e) {continue;}
                    $v=$price['amount_ex_vat_cents'];
                    if(is_int($v)&&$v>0){$amounts[$id]=$v;$source[$id]='calc';}
                }
                $db->commit();
            } catch (\Throwable $e) {if($db->inTransaction())$db->rollBack();throw $e;}
        }
        $count=count($amounts); if($count<3)return ['count'=>$count,'reason'=>'Minder dan drie bruikbare vergelijkingen; geen bedrag getoond.'];
        sort($amounts,SORT_NUMERIC);
        return ['count'=>$count,'low'=>$amounts[0],'high'=>$amounts[$count-1],'median'=>(int)round(($amounts[intdiv($count-1,2)]+$amounts[intdiv($count,2)])/2),'contract'=>count(array_filter($source,fn($s)=>$s==='contract')),'calc'=>count(array_filter($source,fn($s)=>$s==='calc'))];
    }
}
