<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use DomainException;
use PDO;

require_once __DIR__.'/OfficeCalcCommercialCalculator.php';
require_once __DIR__.'/OfficeCalcDraftCollaboration.php';
require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
require_once __DIR__.'/OfficeCalcLineRules.php';

/** Version-bound commercial metadata over the existing canonical cost rows. */
final class OfficeCalcCommercialRepository
{
    private const FIELDS = ['ak'=>'general_cost_pct','risk'=>'risk_pct','profit'=>'profit_pct'];
    private const COSTS = ['labour_unit_cost','material_unit_cost','equipment_unit_cost','subcontracting_unit_cost','other_unit_cost'];

    /** An independent schema gate preserves the existing live tail-cost method. */
    public static function marginAvailable(): bool
    {
        return self::available() && getenv('OFFICE_CALC_MARGIN_METHOD_SCHEMA_VERIFIED') === 'enabled';
    }

    private static function method(mixed $value): string
    {
        if (!is_string($value) || !in_array($value,['tail_costs','single_margin'],true))
            throw new DomainException('Kies Staartkosten of Enkele marge.');
        return $value;
    }

    public function __construct(private readonly PDO $db) {}

    public static function available(): bool
    {
        return getenv('OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED') === 'enabled'
            && getenv('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED') === 'enabled'
            && getenv('OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED') === 'enabled';
    }

    private static function percentage(mixed $value): string
    {
        if (!is_string($value) && !is_int($value)) throw new DomainException('Vul een percentage van 0 tot en met 100 in.');
        $text = str_replace(',', '.', trim((string)$value));
        // Existing DECIMAL(10,4) storage may append zeroes; never silently round a rate.
        if (str_contains($text, '.')) $text = rtrim(rtrim($text, '0'), '.');
        if (!preg_match('/^(?:0|[1-9][0-9]{0,2})(?:\.[0-9]{1,2})?$/D', $text)
            || bccomp($text, '100', 2) > 0) {
            throw new DomainException('Vul een percentage van 0 tot en met 100 in met maximaal twee decimalen.');
        }
        return bcadd($text, '0', 2);
    }

    private static function adjustment(mixed $value): string
    {
        if (!is_string($value) && !is_int($value)) throw new DomainException('Ongeldige commerciële correctie.');
        $text = str_replace(',', '.', trim((string)$value));
        if (str_contains($text, '.')) $text = rtrim(rtrim($text, '0'), '.');
        if (!preg_match('/^-?(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/D', $text)) {
            throw new DomainException('Vul de commerciële correctie in euro in met maximaal twee decimalen.');
        }
        return bcadd($text, '0', 2);
    }

    private static function cents(string $amount): int
    {
        $negative = str_starts_with($amount, '-');
        $absolute = $negative ? substr($amount, 1) : $amount;
        if (!preg_match('/^[0-9]+(?:\.[0-9]{1,8})?$/D', $absolute)) throw new DomainException('Ongeldige kostengrondslag.');
        $rounded = bcmul(bcadd($absolute, '0.005', 8), '100', 0);
        if (bccomp($rounded, '999999999999', 0) > 0) throw new DomainException('Het calculatiebedrag valt buiten het ondersteunde bereik.');
        return ($negative ? -1 : 1) * (int)$rounded;
    }

    public static function money(int $cents): string { return bcdiv((string)$cents, '100', 2); }

    public static function orderedTailStorageAvailable(): bool
    {
        return self::available() && getenv('OFFICE_CALC_ORDERED_TAIL_SCHEMA_VERIFIED')==='enabled';
    }

    /** Deterministically distribute fractional cents across the canonical
     * cost categories, never round the component totals independently.
     * The sum equals the one rounded canonical direct cost. */
    public static function orderedTailBasis(array $rows, string $direct): array
    {
        $summary=OfficeCalcLineRules::summarize($rows);
        if(bccomp($summary['direct_total'],$direct,8)!==0)
            throw new DomainException('De kostensoorten wijken af van de directe kosten.');
        $components=[];$remainders=[];$floorSum=0;
        $directCents=self::cents($summary['direct_total']);
        foreach($summary['component_totals'] as $kind=>$amount){
            if(bccomp($amount,'0',8)<0)throw new DomainException('Negatieve kostengrondslag.');
            $scaled=bcmul($amount,'100',8);
            $components[$kind]=(int)bcadd($scaled,'0',0);
            $floorSum+=$components[$kind];
            $remainders[$kind]=bcsub($scaled,(string)$components[$kind],8);
        }
        uksort($remainders,static function(string $a,string $b)use($remainders):int{
            $cmp=bccomp($remainders[$b],$remainders[$a],8);
            return $cmp!==0?$cmp:strcmp($a,$b);
        });
        $left=$directCents-$floorSum;
        if($left<0||$left>count($components))throw new DomainException('Onjuiste centenverdeling.');
        foreach($remainders as $kind=>$_){if($left===0)break;$components[$kind]++;$left--;}
        return ['components'=>$components,'exact_components'=>$summary['component_totals'],
            'direct_cents'=>$directCents,'direct_decimal'=>$summary['direct_total']];
    }

    /** Preview only: read the current authorized canonical draft under the
     * same lock and optimistic revision check as commercial saves.
     * No commercial state or sales price is written by this method. */
    public function previewOrderedTail(int $draft,int $actor,array $rules,callable $rights,string $expected):array
    {
        return $this->locked($draft,$actor,$rights,function()use($draft,$rules,$expected):array{
            $audit=new OfficeCalcDraftCollaboration($this->db);
            $state=$audit->state($draft);
            $audit->expect($expected,$state);
            if($state['version']===null||($state['calculation']['status']??null)!=='draft')
                throw new DomainException('Maak eerst een bewerkbaar calculatieconcept.');
            $this->assertMutable($state['version']);
            $rows=array_values(array_filter($state['lines'],static fn(array $row):bool=>($row['line_type']??null)==='item'));
            $basis=self::orderedTailBasis($rows,(string)$state['version']['direct_cost']);
            try{
                $result=(new OfficeCalcCommercialCalculator())->calculateOrderedTail($basis['components'],$rules);
            }catch(\InvalidArgumentException $e){throw new DomainException($e->getMessage(),0,$e);}
            if($result['sale_cents']>999999999999)throw new DomainException('De verkoopprijs valt buiten het ondersteunde bereik.');
            return $result+['version_id'=>(int)$state['version']['id'],'token'=>$audit->token($state),
                'exact_components'=>$basis['exact_components']];
        });
    }


    /** Saved version-local draft definition. It does not activate a commercial
     * method. Existing quotation prices and historical snapshots stay intact. */
    public function saveOrderedTailDraft(int $draft,int $actor,array $rules,callable $rights,string $expected):array
    {
        if(!self::orderedTailStorageAvailable())throw new DomainException('Opslag van het vrije staartblad is nog niet vrijgegeven.');
        return $this->locked($draft,$actor,$rights,function()use($draft,$actor,$rules,$expected):array{
            $audit=new OfficeCalcDraftCollaboration($this->db);
            $before=$audit->state($draft);
            $audit->expect($expected,$before);
            if($before['version']===null||($before['calculation']['status']??null)!=='draft')
                throw new DomainException('Maak eerst een bewerkbaar calculatieconcept.');
            $this->assertMutable($before['version']);
            if(!array_key_exists('ordered_tail_draft_json',$before['version']))
                throw new DomainException('De vereiste staartbladopslag ontbreekt.');
            $rows=array_values(array_filter($before['lines'],static fn(array $row):bool=>($row['line_type']??null)==='item'));
            $basis=self::orderedTailBasis($rows,(string)$before['version']['direct_cost']);
            try{
                $result=(new OfficeCalcCommercialCalculator())->calculateOrderedTail($basis['components'],$rules);
            }catch(\InvalidArgumentException $e){throw new DomainException($e->getMessage(),0,$e);}
            if($result['sale_cents']>999999999999)throw new DomainException('De verkoopprijs valt buiten het ondersteunde bereik.');
            $json=json_encode(['contract'=>'office-ordered-tail-draft-v1','rules'=>$rules],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            if(strlen($json)>65536)throw new DomainException('Het staartblad is te groot.');
            $version=(int)$before['version']['id'];
            $q=$this->db->prepare("UPDATE calculation_versions SET ordered_tail_draft_json=? WHERE id=? AND status='draft'");
            $q->execute([$json,$version]);
            $after=$audit->state($draft);
            if(($after['version']['ordered_tail_draft_json']??null)!==$json
                ||($after['version']['sales_price']??null)!==($before['version']['sales_price']??null))
                throw new DomainException('De staartbladopslag kon niet worden bevestigd.');
            $audit->record($draft,$actor,'revision_saved','Vrij staartblad als concept opgeslagen; verkoopprijs ongewijzigd',$before,$after);
            return $result+['version_id'=>$version,'token'=>$audit->token($audit->state($draft)),
                'exact_components'=>$basis['exact_components']];
        });
    }

    private static function storedOrderedTailDraft(array $version):?array
    {
        if(!self::orderedTailStorageAvailable())return null;
        if(!array_key_exists('ordered_tail_draft_json',$version))
            throw new DomainException('De vereiste staartbladopslag ontbreekt.');
        $raw=$version['ordered_tail_draft_json'];
        if($raw===null)return null;
        if(!is_string($raw)||strlen($raw)>65536)throw new DomainException('Ongeldig opgeslagen staartbladconcept.');
        try{$value=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}
        catch(\JsonException $error){throw new DomainException('Ongeldig opgeslagen staartbladconcept.',0,$error);}
        if(!is_array($value)||($value['contract']??null)!=='office-ordered-tail-draft-v1'
            ||!is_array($value['rules']??null)||!array_is_list($value['rules'])||count($value['rules'])>50)
            throw new DomainException('Ongeldig opgeslagen staartbladconcept.');
        return $value['rules'];
    }

    private static function reason(string $reason): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) > 1000) throw new DomainException('De toelichting mag maximaal 1000 tekens bevatten.');
        return $reason;
    }

    private function locked(int $draft, int $actor, callable $rights, callable $operation): array
    {
        if (!self::available() || min($draft, $actor) < 1 || $this->db->inTransaction()) {
            throw new DomainException('Commerciële instellingen zijn niet beschikbaar.');
        }
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT id FROM office_calc_crm_drafts WHERE id=?'.($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
            $q->execute([$draft]);
            if ($q->fetchColumn() === false) throw new DomainException('Calculatie ontbreekt.');
            (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor, $draft, $rights);
            $result = $operation();
            $this->db->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    public function read(int $draft, int $actor, callable $rights): array
    {
        return $this->locked($draft, $actor, $rights, fn():array => $this->readLocked($draft));
    }

    private function readLocked(int $draft): array
    {
        $audit = new OfficeCalcDraftCollaboration($this->db);
        $state = $audit->state($draft);
        if ($state['version'] === null) {
            $model = ['version_id'=>null,'version_no'=>1,'defaults'=>['ak'=>'0.00','risk'=>'0.00','profit'=>'0.00'],
                'adjustment'=>'0.00','method'=>'tail_costs','single_margin'=>'0.00','recipes'=>[],'non_recipe_lines'=>[],
                'totals'=>(new OfficeCalcCommercialCalculator())->calculate(['ak'=>0,'risk'=>0,'profit'=>0],[])['totals'],
                'direct_decimal'=>'0.00000000','sales_price'=>'0.00','persisted_sales_price'=>null];
        } else {
            $model = $this->model((int)$state['version']['id']);
        }
        $model['ordered_tail_draft']=is_array($state['version'])?self::storedOrderedTailDraft($state['version']):null;
        $model['token'] = $audit->token($state);
        return $model;
    }

    /** Caller holds the canonical draft lock. Creates only the existing identity/version rows. */
    private function ensureVersion(int $draft, array $state): int
    {
        if ($state['calculation'] !== null && $state['calculation']['status'] !== 'draft') throw new DomainException('De calculatie is vergrendeld.');
        if ($state['version'] !== null) {
            $this->assertMutable($state['version']);
            return (int)$state['version']['id'];
        }
        $calculation = $state['calculation'];
        if ($calculation === null) {
            $q = $this->db->prepare('SELECT calculation_id FROM office_calc_crm_drafts WHERE id=? AND project_id IS NULL');
            $q->execute([$draft]);
            $identity = (int)$q->fetchColumn();
            if ($identity < 1) throw new DomainException('De Office-calculatie-identiteit ontbreekt.');
            $q = $this->db->prepare("INSERT INTO calculations(office_project_id,office_calculation_id,code,title,status) VALUES(NULL,?,?,?,'draft')");
            $q->execute([$identity,'CRM-DRAFT-'.$draft,'CRM calculatie #'.$draft]);
            $calculation = ['id'=>(int)$this->db->lastInsertId()];
        }
        require_once __DIR__.'/OfficeCalcVersionSelection.php';
        OfficeCalcVersionSelection::initialNumber($this->db,(int)$calculation['id']);
        $q = $this->db->prepare("INSERT INTO calculation_versions(calculation_id,version_no,status) VALUES(?,1,'draft')");
        $q->execute([$calculation['id']]);
        return (int)$this->db->lastInsertId();
    }

    private function assertMutable(array $version): void
    {
        if (($version['status'] ?? null) !== 'draft' || !empty($version['locked_at'])
            || (isset($version['calculation_status']) && $version['calculation_status'] !== 'draft')) {
            throw new DomainException('Een vastgestelde of vergrendelde calculatie kan niet worden gewijzigd.');
        }
        if (isset($version['commercial_method']) && $version['commercial_method'] !== 'tail_costs' && !self::marginAvailable()) {
            throw new DomainException('Deze versie gebruikt een andere bestaande commerciële berekeningswijze.');
        }
    }

    public function saveDefaults(int $draft, int $actor, array $input, callable $rights, string $expected, string $reason = ''): array
    {
        $allowed=['ak','risk','profit','adjustment'];
        if (self::marginAvailable()) array_push($allowed,'method','margin');
        if (array_diff(array_keys($input), $allowed) !== []
            || count(array_intersect(array_keys($input), ['ak','risk','profit'])) !== 3) throw new DomainException('Vul AK, risico en winst in.');
        $values = [];
        foreach (self::FIELDS as $field => $_) $values[$field] = self::percentage($input[$field]);
        $adjustment = array_key_exists('adjustment', $input) ? self::adjustment($input['adjustment']) : null;
        $method = array_key_exists('method',$input) ? self::method($input['method']) : null;
        $margin = array_key_exists('margin',$input) ? self::percentage($input['margin']) : null;
        $reason = self::reason($reason);
        return $this->locked($draft, $actor, $rights, function() use ($draft,$actor,$expected,$values,$adjustment,$method,$margin,$reason):array {
            $audit = new OfficeCalcDraftCollaboration($this->db);
            $before = $audit->state($draft);
            $audit->expect($expected, $before);
            $version = $this->ensureVersion($draft, $before);
            $previous = $this->model($version);
            $nextAdjustment = $adjustment ?? $previous['adjustment'];
            $nextMethod = $method ?? $previous['method'];
            $nextMargin = $margin ?? $previous['single_margin'];
            $changes = [];
            if ($previous['method'] !== $nextMethod) $changes[]=['recipe_instance_id'=>null,'field'=>'method','old'=>$previous['method'],'new'=>$nextMethod];
            if ($previous['single_margin'] !== $nextMargin) $changes[]=['recipe_instance_id'=>null,'field'=>'margin','old'=>$previous['single_margin'],'new'=>$nextMargin];
            foreach ($values as $field => $value) {
                if ($previous['defaults'][$field] !== $value) $changes[] = ['recipe_instance_id'=>null,'field'=>$field,'old'=>$previous['defaults'][$field],'new'=>$value];
            }
            if ($previous['adjustment'] !== $nextAdjustment) $changes[] = ['recipe_instance_id'=>null,'field'=>'adjustment','old'=>$previous['adjustment'],'new'=>$nextAdjustment];
            if (self::marginAvailable()) {
                $q=$this->db->prepare("UPDATE calculation_versions SET general_cost_pct=?,risk_pct=?,profit_pct=?,commercial_adjustment=?,commercial_method=?,single_margin_pct=? WHERE id=? AND status='draft'");
                $q->execute([$values['ak'],$values['risk'],$values['profit'],$nextAdjustment,$nextMethod,$nextMargin,$version]);
            } else {
                $q=$this->db->prepare("UPDATE calculation_versions SET general_cost_pct=?,risk_pct=?,profit_pct=?,commercial_adjustment=? WHERE id=? AND status='draft'");
                $q->execute([$values['ak'],$values['risk'],$values['profit'],$nextAdjustment,$version]);
            }
            $this->refreshVersion($version);
            $this->record($audit, $draft, $actor, $version, $changes, $reason, $before);
            return $this->readLocked($draft);
        });
    }

    /** A null or empty percentage resets that field to its central default. */
    public function saveRecipeOverrides(int $draft, int $actor, string $instance, array $input, callable $rights, string $expected, string $reason = ''): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $instance) || $input === []
            || array_diff(array_keys($input), self::marginAvailable() ? ['ak','risk','profit','margin'] : ['ak','risk','profit']) !== []) throw new DomainException('Ongeldige receptinstelling.');
        $values = [];
        foreach ($input as $key => $value) $values[$key] = $value === null || (is_string($value) && trim($value) === '') ? null : self::percentage($value);
        $reason = self::reason($reason);
        return $this->locked($draft, $actor, $rights, function() use ($draft,$actor,$instance,$values,$expected,$reason):array {
            $audit = new OfficeCalcDraftCollaboration($this->db);
            $before = $audit->state($draft);
            $audit->expect($expected, $before);
            if ($before['version'] === null) throw new DomainException('Het recept ontbreekt in deze calculatie.');
            $version = $this->ensureVersion($draft, $before);
            $previous = $this->model($version);
            if (!isset($previous['recipes'][$instance])) throw new DomainException('Het recept hoort niet bij deze calculatieversie.');
            $overrides = $previous['recipes'][$instance]['override_percentages'];
            $changes = [];
            foreach ($values as $key => $value) {
                if ($overrides[$key] !== $value) $changes[] = ['recipe_instance_id'=>$instance,'field'=>$key,'old'=>$overrides[$key],'new'=>$value];
                $overrides[$key] = $value;
            }
            $q = $this->db->prepare('DELETE FROM office_calc_recipe_commercial_overrides WHERE version_id=? AND recipe_instance_id=?');
            $q->execute([$version,$instance]);
            if (array_filter($overrides, static fn($value):bool => $value !== null) !== []) {
                if (self::marginAvailable()) {
                    $q=$this->db->prepare('INSERT INTO office_calc_recipe_commercial_overrides(version_id,recipe_instance_id,ak_pct,risk_pct,profit_pct,margin_pct,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?)');
                    $q->execute([$version,$instance,$overrides['ak'],$overrides['risk'],$overrides['profit'],$overrides['margin'],$actor,gmdate('Y-m-d H:i:s')]);
                } else {
                    $q=$this->db->prepare('INSERT INTO office_calc_recipe_commercial_overrides(version_id,recipe_instance_id,ak_pct,risk_pct,profit_pct,updated_by,updated_at) VALUES(?,?,?,?,?,?,?)');
                    $q->execute([$version,$instance,$overrides['ak'],$overrides['risk'],$overrides['profit'],$actor,gmdate('Y-m-d H:i:s')]);
                }
            }
            $this->refreshVersion($version);
            $this->record($audit, $draft, $actor, $version, $changes, $reason, $before);
            return $this->readLocked($draft);
        });
    }

    /** A loose canonical line is just as configurable as a grouped recipe. */
    public function saveLineOverrides(int $draft, int $actor, int $lineId, array $input, callable $rights, string $expected, string $reason = ''): array
    {
        if (!self::marginAvailable() || $lineId < 1 || $input === []
            || array_diff(array_keys($input), ['ak','risk','profit','margin']) !== []) {
            throw new DomainException('Ongeldige instelling voor de calculatieregel.');
        }
        $values=[];
        foreach ($input as $key=>$value) {
            $values[$key]=$value===null || (is_string($value)&&trim($value)==='')
                ? null : self::percentage($value);
        }
        $reason=self::reason($reason);
        return $this->locked($draft,$actor,$rights,function()use($draft,$actor,$lineId,$values,$expected,$reason):array {
            $audit=new OfficeCalcDraftCollaboration($this->db);
            $before=$audit->state($draft);
            $audit->expect($expected,$before);
            if ($before['version']===null) throw new DomainException('De regel ontbreekt in de calculatie.');
            $version=$this->ensureVersion($draft,$before);
            $previous=$this->model($version);
            if (!isset($previous['non_recipe_lines'][$lineId])) {
                throw new DomainException('De losse regel hoort niet bij deze actieve calculatie.');
            }
            $overrides=$previous['non_recipe_lines'][$lineId]['override_percentages'];
            $changes=[];
            foreach ($values as $key=>$value) {
                if ($overrides[$key]!==$value) {
                    $changes[]=['calculation_line_id'=>$lineId,'field'=>$key,'old'=>$overrides[$key],'new'=>$value];
                }
                $overrides[$key]=$value;
            }
            $q=$this->db->prepare('DELETE FROM office_calc_line_commercial_overrides WHERE version_id=? AND calculation_line_id=?');
            $q->execute([$version,$lineId]);
            if (array_filter($overrides,static fn($value):bool=>$value!==null)!==[]) {
                $q=$this->db->prepare('INSERT INTO office_calc_line_commercial_overrides(version_id,calculation_line_id,ak_pct,risk_pct,profit_pct,margin_pct,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?)');
                $q->execute([$version,$lineId,$overrides['ak'],$overrides['risk'],$overrides['profit'],$overrides['margin'],$actor,gmdate('Y-m-d H:i:s')]);
            }
            $this->refreshVersion($version);
            $this->record($audit,$draft,$actor,$version,$changes,$reason,$before);
            return $this->readLocked($draft);
        });
    }

    private function record(OfficeCalcDraftCollaboration $audit, int $draft, int $actor, int $version, array $changes, string $reason, array $before): void
    {
        $after = $audit->state($draft);
        $after['commercial_change'] = ['version_id'=>$version,'version_no'=>(int)$after['version']['version_no'], 'fields'=>$changes];
        if ($reason !== '') $after['commercial_change']['comment'] = $reason;
        // Existing history records own actor/time/hash and advance the shared revision token.
        $audit->record($draft, $actor, 'revision_saved', 'Commerciële instellingen gewijzigd', $before, $after);
    }

    /** Internal hook: call after direct-cost refresh, inside its authorized draft transaction. */
    public function refreshVersion(int $version): array
    {
        if (!self::available() || !$this->db->inTransaction()) throw new DomainException('Commerciële herberekening vereist de beveiligde calculatietransactie.');
        $model = $this->model($version);
        $q = $this->db->prepare('SELECT v.*,c.status AS calculation_status FROM calculation_versions v JOIN calculations c ON c.id=v.calculation_id WHERE v.id=?');
        $q->execute([$version]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new DomainException('Calculatieversie ontbreekt.');
        $this->assertMutable($row);
        $q = $this->db->prepare("UPDATE calculation_versions SET sales_price=? WHERE id=? AND status='draft'");
        $q->execute([$model['sales_price'],$version]);
        return $model;
    }

    /** Authenticated quotation callers already own the source row lock/transaction. */
    public function snapshotForVersion(int $version): array
    {
        if (!self::available() || !$this->db->inTransaction()) throw new DomainException('Offerteoverdracht vereist de beveiligde brontransactie.');
        $model = $this->model($version);
        if ($model['persisted_sales_price'] !== null
            && bccomp($model['persisted_sales_price'], $model['sales_price'], 2) !== 0) {
            throw new DomainException('De opgeslagen verkoopprijs wijkt af van de actuele calculatie. Bereken de calculatie opnieuw.');
        }
        $recipes=$model['recipes'];$nonRecipe=$model['non_recipe_lines'];
        if ($model['method']==='tail_costs') {
            // Keep the historical tail-cost snapshot byte-identical where
            // there are no new active line overrides. Previously issued
            // quotations must not be invalidated by merely adding schema.
            foreach ($recipes as &$part) {
                unset($part['override_percentages']['margin'],$part['inherited']['margin']);
            }
            unset($part);
            foreach ($nonRecipe as &$part) {
                unset($part['override_percentages']['margin'],$part['inherited']['margin']);
            }
            unset($part);
        }
        $snapshot=['calculation_version_id'=>$version,'calculation_version'=>$model['version_no'],
            'method'=>$model['method']==='single_margin'?'single_margin':'recipe_tail_costs',
            'basis'=>$model['method']==='single_margin'
                ? 'Enkele commerciële opslag op directe kostprijs per onderdeel; geen AK/risico/winst erbovenop; afronding op centen'
                : 'AK op directe kosten; risico op direct + AK; winst op direct + AK + risico; afronding per stap op centen',
            'defaults'=>$model['defaults'],'recipes'=>$recipes,'non_recipe_lines'=>$nonRecipe,
            'totals'=>$model['totals'],'sales_price_ex_vat'=>$model['sales_price'],
            'amount_ex_vat_cents'=>$model['totals']['sale_cents'],'direct_cost_ex_vat'=>$model['direct_decimal'],
            'source_hash'=>$model['source_hash']];
        if ($model['method']==='single_margin') $snapshot['single_margin_pct']=$model['single_margin'];
        return $snapshot;
    }

    private function model(int $versionId): array
    {
        $q = $this->db->prepare('SELECT * FROM calculation_versions WHERE id=?');
        $q->execute([$versionId]);
        $version = $q->fetch(PDO::FETCH_ASSOC);
        if (!$version) throw new DomainException('Calculatieversie ontbreekt.');
        $method=isset($version['commercial_method']) ? self::method((string)$version['commercial_method']) : 'tail_costs';
        if ($method==='single_margin' && !self::marginAvailable()) {
            throw new DomainException('Marge is nog niet vrijgegeven op deze omgeving.');
        }
        $singleMargin=self::marginAvailable() ? self::percentage((string)($version['single_margin_pct']??'0')) : '0.00';
        $defaults = [];
        $basisPoints = [];
        foreach (self::FIELDS as $key => $field) {
            $defaults[$key] = self::percentage((string)($version[$field] ?? '0'));
            $basisPoints[$key] = (int)bcmul($defaults[$key], '100', 0);
        }
        $adjustment = self::adjustment((string)($version['commercial_adjustment'] ?? '0'));
        $recipeColumns=self::marginAvailable()
            ? 'recipe_instance_id,ak_pct,risk_pct,profit_pct,margin_pct'
            : 'recipe_instance_id,ak_pct,risk_pct,profit_pct';
        $q=$this->db->prepare('SELECT '.$recipeColumns.' FROM office_calc_recipe_commercial_overrides WHERE version_id=? ORDER BY recipe_instance_id');
        $q->execute([$versionId]);
        $storedOverrides=[];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $override) $storedOverrides[(string)$override['recipe_instance_id']]=$override;
        $storedLines=[];
        if (self::marginAvailable()) {
            $q=$this->db->prepare('SELECT calculation_line_id,ak_pct,risk_pct,profit_pct,margin_pct FROM office_calc_line_commercial_overrides WHERE version_id=? ORDER BY calculation_line_id');
            $q->execute([$versionId]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $override) $storedLines[(int)$override['calculation_line_id']]=$override;
        }
        $q = $this->db->prepare("SELECT * FROM calculation_lines WHERE version_id=? AND line_type='item' ORDER BY sort_order,id");
        $q->execute([$versionId]);
        $groups = [];
        $exactTotal = '0.00000000';
        $sourceRows = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($sourceRows as $line) {
            $projection = OfficeCalcLineRules::project($line);
            // Options and notes retain their canonical source, but never attract
            // markups or become part of the current priced scope.
            if (!$projection['included']) continue;
            $cost = $projection['direct_total'];
            $exactTotal = bcadd($exactTotal, $cost, 8);
            $meta = null;
            if (is_string($line['source_details'] ?? null) && $line['source_details'] !== '') {
                $details = json_decode($line['source_details'], true);
                if (is_array($details) && is_array($details['_office_recipe_v1'] ?? null)) $meta = $details['_office_recipe_v1'];
            }
            $instance = is_string($meta['instance_id'] ?? null) ? $meta['instance_id'] : null;
            if ($instance !== null && !preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $instance)) throw new DomainException('Ongeldige receptidentiteit in de calculatie.');
            $key = $instance === null ? 'line:'.$line['id'] : 'recipe:'.$instance;
            if (!isset($groups[$key])) $groups[$key] = ['id'=>$instance ?? (string)$line['id'], 'recipe_instance_id'=>$instance,
                'name'=>$instance === null ? (string)$line['description'] : (string)($meta['name'] ?? $line['description']),
                'direct_decimal'=>'0.00000000','line_ids'=>[]];
            $groups[$key]['direct_decimal'] = bcadd($groups[$key]['direct_decimal'], $cost, 8);
            $groups[$key]['line_ids'][] = (int)$line['id'];
        }
        if (bccomp($exactTotal, (string)$version['direct_cost'], 8) !== 0) throw new DomainException('De directe kosten wijken af van de opgeslagen calculatieregels.');
        // Allocate fractions of a cent deterministically so the group sum equals
        // the rounded canonical direct cost, without changing any source quantity/price.
        $directCents = self::cents($exactTotal);
        $floorSum = 0;
        $remainders = [];
        foreach ($groups as $key => &$group) {
            $scaled = bcmul($group['direct_decimal'], '100', 8);
            $group['direct_cents'] = (int)bcadd($scaled, '0', 0);
            $floorSum += $group['direct_cents'];
            $remainders[$key] = bcsub($scaled, (string)$group['direct_cents'], 8);
        }
        unset($group);
        uksort($remainders, static function(string $a, string $b) use ($remainders):int {
            $compare = bccomp($remainders[$b], $remainders[$a], 8);
            return $compare !== 0 ? $compare : strcmp($a, $b);
        });
        $remainder = $directCents - $floorSum;
        foreach ($remainders as $key => $_) { if ($remainder-- <= 0) break; $groups[$key]['direct_cents']++; }
        $inputs = [];
        foreach ($groups as $key => &$group) {
            $percentages=['ak'=>null,'risk'=>null,'profit'=>null];
            if (self::marginAvailable()) $percentages['margin']=null;
            $overrides=[];
            $stored=$group['recipe_instance_id']===null
                ? ($storedLines[(int)$group['id']]??[])
                : ($storedOverrides[$group['recipe_instance_id']]??[]);
            foreach (array_keys($percentages) as $rate) {
                if (isset($stored[$rate.'_pct'])) {
                    $percentages[$rate] = self::percentage((string)$stored[$rate.'_pct']);
                    $overrides[$rate] = (int)bcmul($percentages[$rate], '100', 0);
                }
            }
            $group['override_percentages'] = $percentages;
            $group['inherited'] = array_map(static fn($value):bool => $value === null, $percentages);
            $inputs[] = ['id'=>$key,'direct_cents'=>$group['direct_cents'],'overrides'=>$overrides];
        }
        unset($group);
        try {
            $result=(new OfficeCalcCommercialCalculator())->calculate(
                $basisPoints,$inputs,self::cents($adjustment),$method,(int)bcmul($singleMargin,'100',0));
        }
        catch (\InvalidArgumentException $error) { throw new DomainException('De commerciële berekening valt buiten het ondersteunde bereik.', 0, $error); }
        if ($result['totals']['sale_cents'] < 0 || $result['totals']['sale_cents'] > 999999999999) throw new DomainException('De commerciële correctie geeft een ongeldige verkoopprijs.');
        $recipes = [];
        $other = [];
        foreach ($groups as $key => $group) {
            $row = array_merge($group, $result['recipes'][$key]);
            if ($group['recipe_instance_id'] === null) $other[$group['id']] = $row;
            else $recipes[$group['recipe_instance_id']] = $row;
        }
        $legacyOverrides=$storedOverrides;
        if (self::marginAvailable() && $method==='tail_costs') {
            foreach ($legacyOverrides as &$rates) unset($rates['margin_pct']);
            unset($rates);
        }
        $hashSource=['version'=>$versionId,'defaults'=>$defaults,'adjustment'=>$adjustment,
            'lines'=>$sourceRows,'overrides'=>$legacyOverrides];
        if (self::marginAvailable()) {
            if ($method==='single_margin') {
                $hashSource['commercial_method']=$method;
                $hashSource['single_margin_pct']=$singleMargin;
            }
            if ($storedLines!==[]) $hashSource['line_overrides']=$storedLines;
        }
        return ['version_id'=>$versionId,'version_no'=>(int)$version['version_no'],'defaults'=>$defaults,
            'method'=>$method,'single_margin'=>$singleMargin,
            'adjustment'=>$adjustment,'recipes'=>$recipes,'non_recipe_lines'=>$other,'totals'=>$result['totals'],
            'direct_decimal'=>$exactTotal,'sales_price'=>self::money($result['totals']['sale_cents']),
            'persisted_sales_price'=>isset($version['sales_price']) ? (string)$version['sales_price'] : null,
            'source_hash'=>hash('sha256', json_encode($hashSource, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))];
    }
}
