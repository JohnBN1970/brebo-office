<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use DomainException;
use PDO;

require_once __DIR__.'/OfficeCalcDraftCollaboration.php';
require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
require_once __DIR__.'/OfficeCalcHeadingCode.php';

/**
 * Append-only, editable workbooks on the existing CRM draft. A workbook
 * checkpoint alone never changes a quote, a project or a confirmed source.
 */
final class OfficeCalcWorksheet
{
    private OfficeCalcDraftCollaboration $audit;

    public function __construct(private readonly PDO $db)
    {
        $this->audit = new OfficeCalcDraftCollaboration($db);
    }

    private function access(int $draft, int $actor, callable $rights): void
    {
        if (getenv('OFFICE_BASE_PATH') !== '/office-test'
            || getenv('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED') !== 'enabled'
            || getenv('OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED') !== 'enabled'
            || !$this->audit->canEdit($actor, $draft)) {
            throw new DomainException('Werkblad niet toegankelijk.');
        }
        (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor, $draft, $rights);
    }

    public function index(int $draft, int $actor, callable $rights): array
    {
        $this->access($draft, $actor, $rights);
        $q = $this->db->prepare("SELECT id, json_extract(after_json,'$.worksheet.c') AS meta
            FROM office_calc_crm_draft_changes WHERE draft_id=? AND event_kind='worksheet_saved' ORDER BY id DESC LIMIT 250");
        $q->execute([$draft]);
        $out = [];
        while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
            $head = json_decode((string)$row['meta'], true, 8, JSON_THROW_ON_ERROR);
            $out[] = ['ID'=>(string)$row['id']] + $head;
        }
        return $out;
    }

    public function open(int $draft, int $actor, callable $rights, int $id): array
    {
        $this->access($draft, $actor, $rights);
        $event = $this->audit->detail($draft, $actor, $id, $rights);
        if (!$event || $event['event_kind'] !== 'worksheet_saved'
            || !hash_equals((string)$event['content_hash'], hash('sha256', $event['after_json']))) {
            throw new DomainException('Werkbladrevisie ontbreekt of is beschadigd.');
        }
        $state = json_decode($event['after_json'], true, 64, JSON_THROW_ON_ERROR);
        return $state['worksheet'] ?? throw new DomainException('Werkblad ontbreekt.');
    }

    public function save(int $draft, int $actor, callable $rights, string $expected, string $json): array
    {
        if ($this->db->inTransaction() || strlen($json)>1400000) {
            throw new DomainException('Werkblad te groot of opslag niet beschikbaar.');
        }
        $data = json_decode($json, true, 24, JSON_THROW_ON_ERROR);
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT opportunity_id FROM office_calc_crm_drafts WHERE id=?'.
                ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
            $q->execute([$draft]);
            $deal = (int)$q->fetchColumn();
            $this->access($draft, $actor, $rights);
            $before = $this->audit->state($draft);
            $this->audit->expect($expected, $before);
            foreach (['version','calculation'] as $name) {
                if ($before[$name] !== null && $before[$name]['status'] !== 'draft') {
                    throw new DomainException('Deze versie is vergrendeld.');
                }
            }
            $q = $this->db->prepare("SELECT COUNT(*) FROM office_calc_crm_draft_changes
                WHERE draft_id=? AND event_kind='worksheet_saved'");
            $q->execute([$draft]);
            $revision = 1 + (int)$q->fetchColumn();
            $data = self::validate($data, $deal, $revision);
            $after = $before;
            $after['worksheet'] = $data;
            $this->audit->record($draft, $actor, 'worksheet_saved', 'BouwCalc werkblad R'.$revision, $before, $after);
            $current = $this->audit->state($draft);
            $id = (int)$current['sequence'];
            $stored = $this->open($draft, $actor, $rights, $id);
            if ($stored != $data) throw new DomainException('De teruggelezen revisie wijkt af.');
            $this->db->commit();
            return ['id'=>(string)$id,'token'=>$this->audit->token($current),'data'=>$stored];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private static function number(mixed $v, float $min=0.0, float $max=100000000.0): float
    {
        if ((!is_float($v) && !is_int($v)) || !is_finite($v) || $v<$min || $v>$max) {
            throw new DomainException('Getal buiten bereik.');
        }
        return (float)$v;
    }

    private static function text(mixed $value, int $length, bool $required=false): string
    {
        if (!is_string($value) || mb_strlen($value)>$length || ($required && trim($value)==='')) {
            throw new DomainException('Ongeldige tekst in werkblad.');
        }
        return $value;
    }

    private static function money(float $v): float
    {
        return ($v<0?-1:1)*round((abs($v)+1e-9)*100)/100;
    }

    /** Independently recalculate header totals before persisting a revision. */
    public static function validate(array $data, int $deal, int $revision): array
    {
        $c = $data['c']??null;
        $d = $data['packet']??null;
        if ($deal<1 || !in_array($data['schema']??null,[1,2],true) || ($c['Deal_ID']??null)!==(string)$deal
            || ($c['Revisie']??null)!==$revision || ($d['v']??null)!==29 || !is_array($d['rows']??null)
            || !array_is_list($d['rows']) || !count($d['rows']) || count($d['rows'])>250
            || !is_array($d['tail']??null) || !array_is_list($d['tail']) || count($d['tail'])>250
            || !is_array($d['tariefkaart']??null) || count($d['tariefkaart'])>256) {
            throw new DomainException('Controleer de deal, het revisienummer en de regels.');
        }
        if (array_key_exists('printCustomer',$d)) {
            $customer=$d['printCustomer'];
            $limits=['street'=>255,'zip'=>32,'city'=>128,'logo'=>100000];
            if (!is_array($customer) || array_diff_key($customer,$limits)) {
                throw new DomainException('Ongeldige adresgegevens.');
            }
            foreach ($customer as $key=>$value) self::text($value,$limits[$key]);
            $logo=$customer['logo']??'';
            if ($logo!=='' && !preg_match('~^data:image/png;base64,iVBORw0KGgo[A-Za-z0-9+/]+=*$~D',$logo)) {
                throw new DomainException('Ongeldig klantlogo.');
            }
        }
        $wp = ($d['herkomst']??null)!=='Handmatig';
        if ($wp) {
            self::number($d['doc']??null);
            self::number($d['e']??null,0,1e15);
            if (!is_array($d['wp']??null) || ($d['wp']['schema']??null)!==1 || ($d['wp']['format']??null)!=='gzip+base64'
                || !is_string($d['wp']['content']??null) || strlen($d['wp']['content'])>=60000) {
                throw new DomainException('Onvolledige bron.');
            }
        }
        foreach ($d['tariefkaart'] as $code=>$rate) {
            if (!preg_match('/^[A-Za-z0-9_-]{1,16}$/D',(string)$code) || in_array($code,['__proto__','prototype','constructor'],true)) {
                throw new DomainException('Ongeldige tariefcode.');
            }
            self::number($rate);
        }
        $sums = [0.0,0.0,0.0,0.0,0.0,0.0];
        $hours = 0.0;
        $net = [0=>0.0,9=>0.0,21=>0.0];
        $ids = $codes = [];
        $priced = 0;
        foreach ($d['rows'] as $r) {
            $kind = $r['k']??null;
            if (!is_int($r['id']??null) || isset($ids[$r['id']]) || !in_array($kind,[
                'Hoofdstuk','Paragraaf','Subtotaal','Tekst','Notitie','Verdisconteerd','Normaal','Stelpost','Minderwerk','Meerwerk'
            ],true)) throw new DomainException('Ongeldige of dubbele regel.');
            $ids[$r['id']] = true;
            $g = self::text($r['g']??null,80);
            $b = self::text($r['b']??null,100);
            $s = self::text($r['s']??null,4000,!$wp);
            self::text($r['code']??null,32);
            self::text($r['u']??null,32);
            if (!$wp && in_array($kind,['Hoofdstuk','Paragraaf'],true)) {
                $heading = OfficeCalcHeadingCode::normalize($r['system']??'free',$r['classCode']??($g.($b!==''?'.'.$b:'')),$s);
                $key = OfficeCalcHeadingCode::key($heading);
                if (isset($codes[$key])) throw new DomainException('Dubbele classificatie.');
                $codes[$key] = true;
            }
            $isCost = in_array($kind,['Normaal','Stelpost','Minderwerk','Meerwerk'],true);
            $mixed = array_key_exists('costs',$r);
            $hasFlag = array_key_exists('flag',$r);
            if (($mixed || $hasFlag) && (!$isCost || $data['schema']!==2)) {
                throw new DomainException('Onjuiste versie of kostenregel.');
            }
            if ($hasFlag && !in_array($r['flag'],['Verdisconteren','Stelpost','Notitie'],true)) {
                throw new DomainException('Onbekend regelkenmerk.');
            }
            if (!$isCost) continue;
            $factor = $wp?1:self::number($r['f']??1,0.01);
            $q = self::number($r['q']??null,-1e8)*$factor;
            $n = self::number($r['n']??null);
            $t = self::number($r['t']??null);
            $p = self::number($r['p']??null);
            $k = $r['c']??null;
            $v = $r['vat']??21;
            if (!in_array($k,[1,2,3,4],true) || !in_array($v,[0,9,21],true) || ($wp && ($v!==21 || $kind==='Meerwerk'))) {
                throw new DomainException('Ongeldige kostensoort of btw.');
            }
            // WpCalc uses a separate surcharge basis for the original allowance unit price.
            if ($mixed) {
                if ($p!==0.0 || !is_array($r['costs']) || !array_is_list($r['costs']) || count($r['costs'])!==4) {
                    throw new DomainException('Ongeldige eenheidsprijzen.');
                }
                $prices = array_map(static fn($price)=>self::number($price),$r['costs']);
            } else {
                $prices = [0.0,0.0,0.0,0.0];
                $prices[$k===4?0:$k-1] = $p;
            }
            // Notes keep the input for later editing. All other flags count exactly once.
            if (($r['flag']??'')==='Notitie') continue;
            $priced++;
            if (trim($s)==='' || ($kind==='Minderwerk'?$q>=0:$q<=0) || ($n>0 && $t<=0)) {
                throw new DomainException('Onvolledige kostenregel.');
            }
            $amount = $q;
            if (!$wp) {
                $amount *= self::number($r['mult']??1)*(1+self::number($r['waste']??0)/100);
                $pack = self::number($r['pack']??0);
                if ($pack>0) $amount = ($amount<0?-1:1)*ceil(abs($amount)/$pack)*$pack;
            }
            $hours += $wp?$q*$n:round($q*$n,4);
            $labor = $wp?$q*$n*$t:self::money($q*$n*$t);
            $line = $labor;
            $sums[0] += $labor;
            $buckets = [$k===4?4:1,2,3,5];
            foreach ($prices as $i=>$unitPrice) {
                $value = ($i===0?$amount:$q)*$unitPrice;
                $price = $wp?$value:self::money($value);
                $line += $price;
                $sums[$buckets[$i]] += $price;
            }
            $net[$v] += self::money($line);
        }
        $direct = self::money(array_sum($sums));
        $total = $wp?array_sum($sums):$direct;
        foreach ($d['tail'] as $post) {
            $keys = $post['keys']??null;
            if (!in_array($post['type']??null,[1,8],true) || !is_array($keys) || count($keys)>5) {
                throw new DomainException('Ongeldige opslag.');
            }
            self::text($post['s']??null,300);
            $base = 0.0;
            foreach ($keys as $key) {
                if (!is_int($key) || $key>4 || !isset($sums[$key])) throw new DomainException('Ongeldige grondslag.');
                $base += $sums[$key];
            }
            if (!$wp || $post['type']!==1) $base = $total;
            $fee = $base*self::number($post['p']??null,$wp?-1:0,1);
            $total = $wp?$total+$fee:self::money($total+self::money($fee));
        }
        $ratio = $direct!=0.0?$total/$direct:1.0;
        $vat = $wp?self::money($total*.21):self::money(self::money($net[9]*$ratio*.09)+self::money($net[21]*$ratio*.21));
        if (!$priced || $direct<0 || $total<0) throw new DomainException('Ongeldig totaal.');
        $summary = [
            'Calculatienummer'=>self::text($c['Calculatienummer']??null,60,true),
            'Projectnaam'=>self::text($c['Projectnaam']??null,240,true),
            'Opdrachtgever'=>self::text($c['Opdrachtgever']??null,240),
            'Deal_ID'=>(string)$deal,'Revisie'=>$revision,'Status'=>'Concept','Calc_herkomst'=>$wp?'WpCalc 29':'Handmatig'
        ];
        foreach (['Arbeidsuren'=>$wp?self::money($hours):round($hours,4),'Directe_kosten'=>$direct,
            'Verkoopprijs'=>self::money($total),'BTW_bedrag'=>$vat,'Inclusief_BTW'=>self::money(self::money($total)+$vat)] as $key=>$value) {
            if (!is_finite($value) || abs($value-self::number($c[$key]??null,-1e15,1e15))>0.00001) {
                throw new DomainException('De berekende bedragen of uren wijken af.');
            }
            $summary[$key] = $value;
        }
        return ['schema'=>$data['schema'],'c'=>$summary,'packet'=>$d];
    }
}
