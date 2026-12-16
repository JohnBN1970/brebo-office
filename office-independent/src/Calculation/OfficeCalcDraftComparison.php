<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;
use PDO;
use Throwable;

require_once __DIR__.'/OfficeCalcDraftCollaboration.php';
require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
require_once __DIR__.'/OfficeCalcLineRules.php';
require_once __DIR__.'/OfficeCalcApprovedReferenceReader.php';

/** Read-only comparison of the existing canonical draft and its verified audit snapshots. */
final class OfficeCalcDraftComparison
{
    private const EVENTS = "'line_created','line_deleted','line_saved','revision_saved'";
    private const PAGE_SIZE = 50;
    public const COMPONENTS = ['labor'=>'Arbeid','material'=>'Materiaal','equipment'=>'Materieel','subcontract'=>'Onderaanneming','other'=>'Overig'];

    public function __construct(private readonly PDO $db) {}

    /** Own audit IDs or independently authorized, exact approved quotation versions. */
    public function read(int $draft, int $actor, callable $rights, ?string $from = null, ?string $to = null, int $page = 1, int $referencePage = 1, string $referenceSearch = ''): array
    {
        if (getenv('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED') !== 'enabled'
            || getenv('OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED') !== 'enabled'
            || $draft < 1 || $actor < 1 || $page < 1 || $page > 100000 || $this->db->inTransaction()) {
            throw new DomainException('Revisievergelijking is niet beschikbaar.');
        }
        $this->db->beginTransaction();
        try {
            // The same identity lock as mutations keeps the current view and ACL consistent.
            $q = $this->db->prepare('SELECT id FROM office_calc_crm_drafts WHERE id=?'.($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
            $q->execute([$draft]);
            if ($q->fetchColumn() === false) throw new DomainException('Calculatie niet beschikbaar.');
            (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor, $draft, $rights);
            $audit = new OfficeCalcDraftCollaboration($this->db);
            if (!$audit->canEdit($actor, $draft)) throw new DomainException('Geen toegang tot deze calculatierevisies.');
            $current = $audit->state($draft);
            $calculationId = $current['calculation']['id'] ?? null;
            $references=['options'=>[],'page'=>1,'pages'=>1,'count'=>0,'search'=>$referenceSearch];
            $referenceNotice='Goedgekeurde referenties zijn beschikbaar zodra het bestaande offerte- en uitgifteschema is geverifieerd.';
            if (OfficeCalcApprovedReferenceReader::available()) {
                try {
                    $references=(new OfficeCalcApprovedReferenceReader($this->db))->options($draft,$actor,$rights,$referencePage,$referenceSearch);
                    $referenceNotice='Referenties tonen andere calculaties waarvoor je afzonderlijk toegang hebt. Alleen de exact goedgekeurde actuele offerteversie of een eerder uitgegeven versie is selecteerbaar. Oudere versies zonder bronhash kunnen niet volledig worden vergeleken.';
                } catch (\PDOException) {
                    // A missing optional quotation dependency must not disable existing own-draft comparisons.
                    $referenceNotice='De offertebron voor goedgekeurde referenties is tijdelijk niet beschikbaar.';
                }
            }
            $q = $this->db->prepare('SELECT COUNT(*) FROM office_calc_crm_draft_changes WHERE draft_id=? AND event_kind IN ('.self::EVENTS.')');
            $q->execute([$draft]);
            $count = (int)$q->fetchColumn();
            $pages = max(1, (int)ceil($count / self::PAGE_SIZE));
            $page = min($page, $pages);
            $q = $this->db->prepare('SELECT e.id,e.event_kind,e.reason,e.created_at,e.actor_id,a.username FROM office_calc_crm_draft_changes e LEFT JOIN office_operator_accounts a ON a.id=e.actor_id WHERE e.draft_id=? AND e.event_kind IN ('.self::EVENTS.') ORDER BY e.id DESC LIMIT '.self::PAGE_SIZE.' OFFSET '.(($page-1)*self::PAGE_SIZE));
            $q->execute([$draft]);
            $history = $q->fetchAll(PDO::FETCH_ASSOC);
            $from ??= $history !== [] ? 'revision:'.$history[0]['id'] : 'current';
            $to ??= 'current';
            $old = $this->resolve($draft, $actor, $rights, $from, $current, $calculationId);
            $new = $from === $to ? $old : $this->resolve($draft, $actor, $rights, $to, $current, $calculationId);
            $options = ['current'=>['selector'=>'current','label'=>'Actuele calculatie','event'=>null]];
            foreach ($history as $event) $options['revision:'.$event['id']] = self::option($event);
            foreach ($references['options'] as $option) $options[$option['selector']]=$option;
            foreach ([$old,$new] as $selected) {
                if ($selected['event'] !== null) $options[$selected['selector']] = self::option($selected['event']);
                elseif (isset($selected['reference'])) $options[$selected['selector']]=['selector'=>$selected['selector'],'label'=>$selected['label'],'event'=>null,'kind'=>'reference'];
            }
            $comparison = self::compareStates($old['state'], $new['state']);
            $comparison += ['from'=>$old, 'to'=>$new, 'options'=>array_values($options), 'page'=>$page, 'pages'=>$pages, 'history_count'=>$count,
                'references'=>$references,'reference_notice'=>$referenceNotice,'references_available'=>OfficeCalcApprovedReferenceReader::available()];
            $comparison['scope_notice'] = 'Eigen revisiemomenten zijn geen goedkeuring. Een goedgekeurde referentie gebruikt uitsluitend de exacte offertebron, na controle van je rechten op dat andere dossier. Hoofdgroepen en andere instellingen die daarin niet zijn vastgelegd blijven onbekend.';
            $this->db->commit();
            return $comparison;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function resolve(int $draft, int $actor, callable $rights, string $selector, array $current, mixed $calculationId): array
    {
        if (str_starts_with($selector,'approved:')) return (new OfficeCalcApprovedReferenceReader($this->db))->read($draft,$actor,$rights,$selector);
        if ($selector === 'current') {
            return ['selector'=>'current','label'=>'Actuele calculatie','state'=>$current,'event'=>null,'verified'=>false];
        }
        if (!preg_match('/^revision:([1-9][0-9]{0,17})$/D', $selector, $matches)) throw new DomainException('Kies een geldig revisiemoment.');
        $q = $this->db->prepare('SELECT e.*,a.username FROM office_calc_crm_draft_changes e LEFT JOIN office_operator_accounts a ON a.id=e.actor_id WHERE e.draft_id=? AND e.id=? AND e.event_kind IN ('.self::EVENTS.')');
        $q->execute([$draft, $matches[1]]);
        $event = $q->fetch(PDO::FETCH_ASSOC);
        if ($event === false) throw new DomainException('Dit revisiemoment is niet beschikbaar binnen deze calculatie.');
        $json = (string)$event['after_json'];
        if (strlen($json)>8000000 || !preg_match('/^[a-f0-9]{64}$/D', (string)$event['content_hash'])
            || !hash_equals((string)$event['content_hash'], hash('sha256', $json))) {
            throw new DomainException('De vastgelegde revisie kan niet worden gecontroleerd. Vergelijken is gestopt.');
        }
        try { $state = json_decode($json, true, 64, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new DomainException('De vastgelegde revisie is onleesbaar.'); }
        if (!is_array($state) || !array_key_exists('calculation',$state) || !array_key_exists('version',$state)
            || ($state['calculation']!==null&&!is_array($state['calculation'])) || ($state['version']!==null&&!is_array($state['version']))
            || !is_array($state['lines']??null) || !array_is_list($state['lines']) || count($state['lines'])>10000) throw new DomainException('Deze registratie bevat geen volledige calculatiemomentopname.');
        if ($state['calculation'] !== null && (string)($state['calculation']['id']??'') !== (string)$calculationId) throw new DomainException('Deze revisie hoort niet bij deze calculatie.');
        if ($state['version'] !== null && ($state['calculation'] === null
            || (string)($state['version']['calculation_id']??'') !== (string)$calculationId)) throw new DomainException('De calculatieversie van deze revisie klopt niet.');
        $ids = [];
        foreach ($state['lines'] as $line) {
            if (!is_array($line) || $state['version'] === null || (string)($line['version_id']??'') !== (string)($state['version']['id']??'')
                || !isset($line['id']) || isset($ids[(string)$line['id']])) throw new DomainException('De regels van deze revisie horen niet bij één gecontroleerde versie.');
            $ids[(string)$line['id']] = true;
        }
        unset($event['before_json'], $event['after_json']);
        return ['selector'=>$selector,'label'=>self::option($event)['label'],'state'=>$state,'event'=>$event,'verified'=>true];
    }

    private static function option(array $event): array
    {
        $time = (new \DateTimeImmutable((string)$event['created_at'], new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Amsterdam'))->format('d-m-Y H:i');
        return ['selector'=>'revision:'.$event['id'],'label'=>'#'.$event['id'].' · '.$time.' · '.(string)$event['reason'],'event'=>$event];
    }

    /** Pure projection: uses the captured quantities and prices, never current catalog data. */
    public static function compareStates(array $before, array $after): array
    {
        $crossCalculation=isset($before['calculation']['id'],$after['calculation']['id'])
            && (string)$before['calculation']['id']!==(string)$after['calculation']['id'];
        $sameVersion = !$crossCalculation && (string)($before['version']['id']??'') === (string)($after['version']['id']??'');
        $old = self::lines($before, $sameVersion, 'before', $crossCalculation);
        $new = self::lines($after, $sameVersion, 'after', $crossCalculation);
        $rows = [];
        $counts = ['added'=>0,'removed'=>0,'changed'=>0,'unchanged'=>0];
        foreach (array_unique([...array_keys($new), ...array_keys($old)]) as $key) {
            $a = $old[$key] ?? null;
            $b = $new[$key] ?? null;
            $status = $a === null ? 'added' : ($b === null ? 'removed' : ($a['values']===$b['values'] && $a['costs']===$b['costs'] && $a['source_hash']===$b['source_hash'] ? 'unchanged' : 'changed'));
            ++$counts[$status];
            $fields = [];
            foreach (array_unique([...array_keys($a['values']??[]), ...array_keys($b['values']??[])]) as $field) {
                $left = $a['values'][$field] ?? null; $right = $b['values'][$field] ?? null;
                if ($left !== $right) $fields[] = ['field'=>$field,'before'=>$left,'after'=>$right];
            }
            $rows[] = ['key'=>$key,'status'=>$status,'before'=>$a,'after'=>$b,'fields'=>$fields,
                'difference'=>bcsub($b['total']??'0', $a['total']??'0', 8)];
        }
        $totals = [];
        foreach (self::COMPONENTS as $type=>$label) {
            $a='0.00000000'; $b='0.00000000';
            foreach ($old as $row) $a=bcadd($a,$row['costs'][$type]['total'],8);
            foreach ($new as $row) $b=bcadd($b,$row['costs'][$type]['total'],8);
            $totals[$type]=['label'=>$label,'before'=>$a,'after'=>$b,'difference'=>bcsub($b,$a,8)];
        }
        $commercial = [];
        if (array_key_exists('commercial_method',$before['version']??[]) || array_key_exists('commercial_method',$after['version']??[])) {
            $commercial[]=['label'=>'Commerciële methode','before'=>$before['version']['commercial_method']??'Niet vastgelegd',
                'after'=>$after['version']['commercial_method']??'Niet vastgelegd','difference'=>null];
        }
        foreach (['direct_cost'=>'Vastgelegde directe kosten','general_cost_pct'=>'Algemene kosten (%)','risk_pct'=>'Risico (%)','profit_pct'=>'Winst (%)','single_margin_pct'=>'Enkele marge (%)','commercial_adjustment'=>'Commerciële correctie','sales_price'=>'Vastgelegde verkoopprijs excl. btw'] as $field=>$label) {
            $a=self::decimal($before['version'][$field]??null); $b=self::decimal($after['version'][$field]??null);
            $commercial[]=['label'=>$label,'before'=>$a,'after'=>$b,'difference'=>$a!==null&&$b!==null?bcsub($b,$a,8):null];
        }
        $warnings = [];
        if ($crossCalculation) {
            $warnings[]='Tussen verschillende calculaties worden alleen unieke regels met hetzelfde vastgelegde leverancierartikel en dezelfde eenheid gekoppeld. Andere regels staan afzonderlijk bij Van of Naar; gelijke omschrijvingen of regelcodes bewijzen geen gezamenlijke bron.';
        } elseif (!$sameVersion) {
            foreach ([$before,$after] as $point) {
                $codes=array_map(self::logicalCode(...),$point['lines']??[]);
                if (in_array('',$codes,true)||count($codes)!==count(array_unique($codes))) {
                    $warnings[]='Over deze versiegrens ontbreken unieke regelcodes voor een deel van de regels. Die regels staan als toegevoegd of verwijderd; hun identiteit wordt niet geraden.';
                    break;
                }
            }
        }
        $overrides = self::overrides($before, $after);
        if (!$overrides['complete']) $warnings[]='Een of beide revisies bevatten geen volledige momentopname van de receptpercentages. Ontbrekende percentages zijn onbekend; ze worden niet als nul of als centrale percentages weergegeven.';
        if (!array_key_exists('headings',$before) || !array_key_exists('headings',$after)) $warnings[]='De hoofdgroepindeling is niet in beide momentopnamen vastgelegd. Alleen vastgelegde toewijzingen kunnen worden vergeleken.';
        $units=[];
        if ($crossCalculation) {
            $a=self::unitSummary($before,'before');$b=self::unitSummary($after,'after');
            foreach(array_unique([...array_keys($a),...array_keys($b)]) as $unit) $units[]=['unit'=>$a[$unit]['unit']??$b[$unit]['unit'],'before'=>$a[$unit]??null,'after'=>$b[$unit]??null];
        }
        return ['rows'=>$rows,'counts'=>$counts,'totals'=>$totals,'commercial'=>$commercial,'overrides'=>$overrides['rows'],'warnings'=>$warnings,
            'cross_calculation'=>$crossCalculation,'unit_summary'=>$units];
    }

    private static function lines(array $state, bool $sameVersion, string $side, bool $crossCalculation=false): array
    {
        $counts=[];
        foreach ($state['lines']??[] as $line) { $code=$crossCalculation?self::articleIdentity($line):self::logicalCode($line); $counts[$code]=($counts[$code]??0)+1; }
        $headings=self::headingPaths($state['headings']??[]); $links=[];
        foreach ($state['heading_links']??[] as $link) $links[(string)$link['calculation_line_id']]=$headings[(string)$link['heading_id']]??null;
        $result=[];
        foreach ($state['lines']??[] as $row) {
            $code=self::logicalCode($row);
            $identity=$crossCalculation?self::articleIdentity($row):$code;
            $key=$sameVersion?'id:'.$row['id']:($identity!==''&&$counts[$identity]===1?($crossCalculation?'article:':'code:').$identity:$side.':'.$row['id']);
            $financial=($row['line_type']??'item')==='item';
            $projection=$financial?OfficeCalcLineRules::project($row):OfficeCalcLineRules::project(['quantity'=>'0']);
            if (!$financial) { $projection['included']=false; $projection['rule_type']='structure'; $projection['rule_label']='Structuurregel'; }
            $values=['Omschrijving'=>(string)($row['description']??''),'Code'=>(string)($row['code']??''),'Volgorde'=>isset($row['sort_order'])?(string)$row['sort_order']:null,'Structuurtype'=>(string)($row['line_type']??''),
                'Regeltype'=>$projection['rule_label'],'Contracthoeveelheid'=>$financial?self::decimal($projection['contract_quantity']):null,
                'Berekende hoeveelheid'=>self::decimal($projection['effective_quantity']),'Eenheid'=>(string)($row['unit']??''),
                'Werkelijke hoeveelheid'=>self::decimal($projection['actual_quantity']),
                'Telt mee in basis'=>$projection['included']?'Ja':'Nee','Btw (%)'=>self::decimal($projection['vat_percent']),'Gecontroleerd'=>$projection['reviewed']?'Ja':'Nee',
                'Hoofdgroep'=>array_key_exists('headings',$state)?($links[(string)$row['id']]??'Zonder hoofdgroep'):null];
            if ($projection['rule_type']==='option') $values['Optiebedrag (buiten basis)']=self::decimal($projection['option_total']);
            if (is_array($projection['distribution'])) {
                $distribution=$projection['distribution'];
                $values['Verdelingsgrondslag']=['direct_cost'=>'Directe kosten','labour'=>'Arbeid','material'=>'Materiaal','quantity'=>'Hoeveelheid','equal'=>'Gelijk','manual'=>'Handmatige gewichten'][$distribution['basis']]??$distribution['basis'];
                $values['Doelparagrafen']=implode('; ',array_map(static fn($id):string=>$headings[(string)$id]??('Paragraaf #'.$id),$distribution['targets']));
                $weights=[];
                foreach($distribution['weights'] as $id=>$weight)$weights[]=($headings[(string)$id]??('Paragraaf #'.$id)).': '.$weight;
                $values['Verdeelgewichten']=$weights===[]?null:implode('; ',$weights);
            }
            foreach (['calc_net_quantity'=>'Nettohoeveelheid','calc_material_loss_percent'=>'Materiaalverlies (%)','calc_extra_labor_hours'=>'Extra uren','calc_labor_norm'=>'Arbeidsnorm (uur per eenheid)','calc_labor_hours'=>'Arbeidsuren','calc_labor_hourly_rate'=>'Uurtarief','source_unit_price'=>'Bronprijs'] as $field=>$label) $values[$label]=self::decimal($row[$field]??null);
            foreach (['calc_labor_driver'=>'Leidende arbeidsinvoer','calc_labor_rate_code'=>'Arbeidstariefcode','calc_quantity_source'=>'Hoeveelheidsbron','calc_quantity_source_ref'=>'Hoeveelheidsreferentie','price_source_type'=>'Prijsbron','source_supplier'=>'Leverancier','source_reference'=>'Prijsreferentie','source_price_date'=>'Prijsdatum','source_document_id'=>'Brondocument'] as $field=>$label) $values[$label]=isset($row[$field])?(string)$row[$field]:null;
            $metadata=[];
            if (is_string($row['source_details']??null)&&$row['source_details']!=='') {
                try { $decoded=json_decode($row['source_details'],true,64,JSON_THROW_ON_ERROR); if(is_array($decoded))$metadata=$decoded; }
                catch (\JsonException) { throw new DomainException('De brongegevens van een revisieregel zijn onleesbaar.'); }
            }
            $ruleEvidence=$metadata['_office_rule_v1']??[];
            $values['Gecontroleerd door']=isset($ruleEvidence['reviewed_by'])?'Office-gebruiker #'.$ruleEvidence['reviewed_by']:null;
            $values['Controlemoment']=isset($ruleEvidence['reviewed_at'])?(string)$ruleEvidence['reviewed_at']:null;
            $recipe=$metadata['_office_recipe_v1']??null;
            if (is_array($recipe)) {
                $values['Recept']=(string)($recipe['name']??'');
                $values['Bouwdeelbronhoeveelheid']=self::decimal($recipe['source']['quantity']??null);
                $values['Bouwdeelbronrevisie']=isset($recipe['source']['revision'])?(string)$recipe['source']['revision']:null;
                $values['Receptinvoer hoeveelheid']=self::decimal(($recipe['input']['recipe_quantity']??'')===''?null:$recipe['input']['recipe_quantity']);
                foreach ($recipe['input']['lines']??[] as $input) {
                    if ($code!=='rcp-'.($recipe['instance_id']??'').'-'.($input['key']??'')) continue;
                    foreach (['factor'=>'Receptnorm / factor','manual_quantity'=>'Handmatige recepthoeveelheid','loss_pct'=>'Receptverlies (%)','package_size'=>'Verpakkingsgrootte'] as $field=>$label) $values[$label]=self::decimal(($input[$field]??'')===''?null:$input[$field]);
                    foreach (['parent_line_key'=>'Afhankelijk van receptregel','norm_source'=>'Normbron','rate_code'=>'Recepttariefcode'] as $field=>$label) $values[$label]=isset($input[$field])&&$input[$field]!==''?(string)$input[$field]:null;
                    $values['Normbasis']=['source'=>'Bouwdeelbron','item'=>'Aantal bouwdelen','perimeter_m'=>'Omtrek (m)','area_m2'=>'Oppervlakte (m²)','line'=>'Afhankelijke receptregel'][$input['basis']??'']??(string)($input['basis']??'');
                    $values['Prijsbasis']=['consumption_unit'=>'Verbruikseenheid','package'=>'Verpakking'][$input['price_basis']??'']??(string)($input['price_basis']??'');
                }
            }
            $costs=[];
            foreach (self::COMPONENTS as $type=>$label) $costs[$type]=['unit'=>self::decimal($projection['unit_costs'][$type]),'total'=>self::decimal($projection['component_totals'][$type])];
            $result[$key]=['id'=>(string)$row['id'],'description'=>(string)($row['description']??''),'code'=>(string)($row['code']??''),
                'quantity'=>self::decimal($projection['effective_quantity']),'unit'=>(string)($row['unit']??''),'values'=>$values,'costs'=>$costs,'total'=>self::decimal($projection['direct_total']),
                'source_hash'=>hash('sha256',self::canonicalJson($metadata))];
        }
        return $result;
    }

    /** A catalog article is a canonical business identity; a description or local row code is not. */
    private static function articleIdentity(array $row): string
    {
        $meta=json_decode((string)($row['source_details']??''),true);
        $unit=(string)($row['unit']??'');
        if (!is_array($meta) || ($meta['contract']??null)!=='office-material-price-v1'
            || !is_int($meta['supplier_article_id']??null) || $meta['supplier_article_id']<1 || $unit==='') return '';
        return $meta['supplier_article_id'].':'.$unit;
    }

    /** Sums of included rule quantities, explicitly not a physical building-element count. */
    private static function unitSummary(array $state, string $side): array
    {
        $groups=[];
        foreach ($state['lines']??[] as $row) {
            if (($row['line_type']??'item')!=='item') continue;
            $projection=OfficeCalcLineRules::project($row);
            if (!$projection['included']) continue;
            $unit=(string)($row['unit']??'');$key=$unit===''?'unknown:'.$side:'unit:'.$unit;
            if (!isset($groups[$key])) $groups[$key]=['unit'=>$unit,'line_count'=>0,'quantity'=>'0.00000000','contract_quantity'=>'0.00000000',
                'hours'=>'0.00000000','missing_hours'=>0,'total'=>'0.00000000','components'=>array_fill_keys(array_keys(self::COMPONENTS),'0.00000000')];
            $group=&$groups[$key];++$group['line_count'];
            $group['quantity']=bcadd($group['quantity'],$projection['effective_quantity'],8);
            $group['contract_quantity']=bcadd($group['contract_quantity'],$projection['contract_quantity'],8);
            $hours=self::decimal($row['calc_labor_hours']??null);
            if ($hours!==null) $group['hours']=bcadd($group['hours'],$hours,8);
            elseif (bccomp($projection['unit_costs']['labor'],'0',4)!==0) ++$group['missing_hours'];
            $group['total']=bcadd($group['total'],$projection['direct_total'],8);
            foreach(self::COMPONENTS as $type=>$_) $group['components'][$type]=bcadd($group['components'][$type],$projection['component_totals'][$type],8);
            unset($group);
        }
        foreach ($groups as &$group) {
            $group['average']=$group['unit']!==''&&bccomp($group['quantity'],'0',8)!==0?bcdiv($group['total'],$group['quantity'],8):null;
            $group['component_average']=[];
            foreach(self::COMPONENTS as $type=>$_) $group['component_average'][$type]=$group['average']===null?null:bcdiv($group['components'][$type],$group['quantity'],8);
        }
        unset($group);
        return $groups;
    }

    private static function logicalCode(array $line): string
    {
        return preg_replace('/^[LMEOS]:/', '', (string)($line['code']??''));
    }

    private static function headingPaths(array $headings): array
    {
        $rows=[]; $paths=[];
        foreach($headings as $row)$rows[(string)$row['id']]=$row;
        foreach($rows as $id=>$row){
            $parts=[];$seen=[];$cursor=(string)$id;
            while($cursor!==''){
                if(isset($seen[$cursor])||!isset($rows[$cursor]))throw new DomainException('De hoofdgroephiërarchie van een revisie kan niet worden gecontroleerd.');
                $seen[$cursor]=true;$heading=$rows[$cursor];
                array_unshift($parts,trim(($heading['code_system']??'').' '.($heading['heading_code']??'').' '.($heading['title']??'')));
                $cursor=isset($heading['parent_heading_id'])?(string)$heading['parent_heading_id']:'';
            }
            $paths[(string)$id]=implode(' / ',$parts);
        }
        return $paths;
    }

    private static function decimal(mixed $value): ?string
    {
        if ($value===null || $value==='') return null;
        $value=(string)$value;
        if (!preg_match('/^-?[0-9]{1,22}(?:\.[0-9]{1,8})?$/D',$value)) throw new DomainException('Een revisie bevat een ongeldige decimale waarde.');
        return bcadd($value,'0',8);
    }

    private static function canonicalJson(array $value): string
    {
        $sort=static function(array $input)use(&$sort):array{if(!array_is_list($input))ksort($input);foreach($input as $key=>$part)if(is_array($part))$input[$key]=$sort($part);return $input;};
        return json_encode($sort($value),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    }

    private static function overrides(array $before, array $after): array
    {
        $knownA=array_key_exists('commercial_overrides',$before); $knownB=array_key_exists('commercial_overrides',$after);
        $old=[]; $new=[];
        foreach ($before['commercial_overrides']??[] as $row) $old[(string)$row['recipe_instance_id']]=$row;
        foreach ($after['commercial_overrides']??[] as $row) $new[(string)$row['recipe_instance_id']]=$row;
        $rows=[];
        foreach (array_unique([...array_keys($old),...array_keys($new)]) as $id) {
            foreach (['ak_pct'=>'Algemene kosten (%)','risk_pct'=>'Risico (%)','profit_pct'=>'Winst (%)','margin_pct'=>'Enkele marge (%)'] as $field=>$label) {
                $a=$knownA?self::decimal($old[$id][$field]??null):null; $b=$knownB?self::decimal($new[$id][$field]??null):null;
                $rows[]=['recipe'=>$id,'label'=>$label,'before'=>$knownA?($a??'Centraal percentage'):'Niet vastgelegd','after'=>$knownB?($b??'Centraal percentage'):'Niet vastgelegd'];
            }
        }
        $knownLineA=array_key_exists('commercial_line_overrides',$before);
        $knownLineB=array_key_exists('commercial_line_overrides',$after);
        if ($knownLineA || $knownLineB) {
            $oldLines=[];$newLines=[];
            foreach ($before['commercial_line_overrides']??[] as $line) $oldLines[(string)$line['calculation_line_id']]=$line;
            foreach ($after['commercial_line_overrides']??[] as $line) $newLines[(string)$line['calculation_line_id']]=$line;
            foreach (array_unique([...array_keys($oldLines),...array_keys($newLines)]) as $id) {
                foreach (['ak_pct'=>'Algemene kosten (%)','risk_pct'=>'Risico (%)','profit_pct'=>'Winst (%)','margin_pct'=>'Enkele marge (%)'] as $field=>$label) {
                    $a=$knownLineA?self::decimal($oldLines[$id][$field]??null):null;
                    $b=$knownLineB?self::decimal($newLines[$id][$field]??null):null;
                    $rows[]=['recipe'=>'Losse regel '.$id,'label'=>$label,
                        'before'=>$knownLineA?($a??'Centraal percentage'):'Niet vastgelegd',
                        'after'=>$knownLineB?($b??'Centraal percentage'):'Niet vastgelegd'];
                }
            }
        }
        return ['complete'=>$knownA&&$knownB&&($knownLineA===$knownLineB),'rows'=>$rows];
    }
}
