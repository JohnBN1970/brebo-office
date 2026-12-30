<?php
declare(strict_types=1);
namespace Brebo\Office\Quotation;

use Brebo\Office\Documents\OfficePdfWriter;
use Brebo\Office\Documents\OfficePrivateFileStorage;
use DomainException;
use PDO;

require_once __DIR__.'/OfficeQuotationTermSchedule.php';
require_once __DIR__.'/OfficeCalculationQuotationDraft.php';
require_once __DIR__.'/../Calculation/OfficeCalcLineRules.php';

require_once dirname(__DIR__).'/Documents/OfficePdfWriter.php';
require_once dirname(__DIR__).'/Documents/OfficePrivateFileStorage.php';
require_once __DIR__.'/OfficeIssuedQuotationDocumentRegister.php';
require_once __DIR__.'/OfficeIssuedQuotationOutputSource.php';

final class OfficeIssuedQuotationPdf
{
    public function __construct(private PDO $db,private OfficePrivateFileStorage $storage) {}

    /** Render a current authorized draft without assigning an O-number or persisting a PDF. */
    public static function previewDraft(PDO $db,int $deal,int $quotation,int $version,int $actor): string
    {
        require_once __DIR__.'/OfficeCalculationQuotationDraft.php';
        $source=OfficeCalculationQuotationDraft::previewSource($db,$deal,$quotation,$version,$actor);
        return self::render([
            'snapshot'=>$source['snapshot'],
            'deal_id'=>$deal,
            'calculation_version'=>$source['calculation_version'],
            'quotation_version'=>$version,
            'document_number'=>'CONCEPT-DEAL-'.$deal,
        ]);
    }

    /** Caller owns the transaction and authorizes the exact source before issue. */
    public function issue(int $deal,int $quotation,int $version): array
    {
        if (!$this->db->inTransaction()) throw new DomainException('Uitgiftetransactie vereist.');
        $source=new OfficeIssuedQuotationOutputSource($this->db);
        $data=$source->read($deal,$quotation,$version);
        $q=$this->db->prepare('SELECT document_reference FROM office_issued_quotation_documents WHERE quotation_id=? AND quotation_version=?');
        $q->execute([$quotation,$version]);
        $reference=$q->fetchColumn();
        if ($reference!==false) {
            $bytes=file_get_contents($this->storage->authorizedPath($reference));
            if ($bytes===false) throw new DomainException('Geregistreerde PDF ontbreekt.');
        } else {
            $bytes=self::render($data);
            $tmp=tmpfile();
            if (!$tmp) throw new DomainException('Tijdelijke PDF-opslag niet beschikbaar.');
            try {
                if (fwrite($tmp,$bytes)!==strlen($bytes) || !fflush($tmp)) throw new DomainException('PDF opslaan mislukt.');
                $stored=$this->storage->put(stream_get_meta_data($tmp)['uri']);
            } finally { fclose($tmp); }
            (new OfficeIssuedQuotationDocumentRegister($this->db))->record($deal,$quotation,$version,$stored['storage_key'],$stored['sha256']);
        }
        $dispatch=$source->registeredPdfForDispatch($deal,$quotation,$version,$bytes);
        if (!is_string($reference) || $reference==='') {
            $lookup=$this->db->prepare('SELECT document_reference FROM office_issued_quotation_documents WHERE quotation_id=? AND quotation_version=?');
            $lookup->execute([$quotation,$version]);
            $reference=$lookup->fetchColumn();
        }
        if (!is_string($reference) || $reference==='') throw new DomainException('Geregistreerde documentreferentie ontbreekt.');
        return $dispatch + ['document_reference'=>$reference,
            'deal_id'=>$deal,'quotation_id'=>$quotation,'quotation_version'=>$version];
    }

    /** A single net sale cannot be allocated across mixed rates without taxable bases.
     * @return array{vat:int,inclusive:int}|null
     */
    public static function nativeVat(array $snapshot): ?array
    {
        $net=$snapshot['amount_ex_vat_cents']??null;
        if (!isset($snapshot['source']) || !is_array($snapshot['lines']??null)
            || ($snapshot['commercial_breakdown']['method']??null)==='external_confirmed_source'
            || !is_int($net) || $net<0 || $net>99999999999999) return null;
        $rate=null;
        foreach ($snapshot['lines'] as $entry) {
            if (!is_array($entry)) return null;
            if (in_array($entry['rule_type']??null,['option','note'],true)) continue;
            $value=$entry['vat_percent']??null;
            if (!is_string($value) || !preg_match('/^(?:0|[1-9][0-9]{0,2})(?:\.[0-9]{1,2})?$/D',$value)) return null;
            $bps=(int)bcmul($value,'100',0);
            if ($bps>10000 || ($rate!==null && $rate!==$bps)) return null;
            $rate=$bps;
        }
        if ($rate===null) return null;
        $vat=intdiv($net*$rate+5000,10000);
        return ['vat'=>$vat,'inclusive'=>$net+$vat];
    }

    private static function render(array $data): string
    {
        $snapshot=$data['snapshot'];
        $cents=$snapshot['amount_ex_vat_cents']??null;
        $currency=$snapshot['currency']??null;
        if (!is_string($snapshot['title']??null) || trim($snapshot['title'])===''
            || (!is_int($cents) && !is_string($cents)) || !preg_match('/^[0-9]{1,14}$/D',(string)$cents)
            || !is_string($currency) || !preg_match('/^[A-Z]{3}$/D',$currency)) {
            throw new DomainException('Volledige vastgelegde klantofferte vereist.');
        }
        // There are two existing canonical snapshot shapes: the Offertestudio
        // sections and the native calculation-to-quotation draft. Render every
        // customer-facing field explicitly; never silently drop unknown fields.
        $calculationSource=array_key_exists('source',$snapshot);
        $vatSummary=null;
        $allowed=$calculationSource
            ? ['source','title','currency','direct_cost_ex_vat','commercial_sale_price_ex_vat',
                'status','lines','amount_ex_vat_cents','term_schedule','commercial_breakdown','execution_snapshot_schema','customer_text']
            : ['title','sections','amount_ex_vat_cents','currency'];
        if (array_diff(array_keys($snapshot),$allowed)) {
            throw new DomainException('Offertemodel bevat niet-ondersteunde onderdelen.');
        }
        if ($calculationSource) {
            // Version marker only. Private physical/price evidence stays in the internal cost binding.
            if (array_key_exists('execution_snapshot_schema',$snapshot) && $snapshot['execution_snapshot_schema']!==1)
                throw new DomainException('Onbekende uitvoeringsgrondslag van de calculatie-offerte.');
            $source=$snapshot['source'];
            if (!is_array($source) || (int)($source['deal_id']??0)!==(int)$data['deal_id']
                || (int)($source['calculation_version']??0)!==(int)$data['calculation_version']
                || !is_array($snapshot['lines']??null) || !$snapshot['lines']
                || !is_string($snapshot['direct_cost_ex_vat']??null)
                || !is_string($snapshot['commercial_sale_price_ex_vat']??null)
                || !preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\\.[0-9]{1,2})?$/D',$snapshot['commercial_sale_price_ex_vat'])
                || !in_array($snapshot['status']??null,['draft','ready','approved'],true)) {
                throw new DomainException('Onvolledige calculatie-offerteversie.');
            }
            foreach ($snapshot['lines'] as $entry) {
                if (!is_array($entry) || array_diff(array_keys($entry),['description','quantity','contract_quantity','rule_type','vat_percent'])
                    || !is_string($entry['description']??null) || trim($entry['description'])===''
                    || !is_string($entry['quantity']??null)
                    || !preg_match('/^(?:0|[1-9][0-9]{0,7})(?:\\.[0-9]{1,4})?$/D',$entry['quantity'])) {
                    throw new DomainException('Ongeldige offertecalculatieregel.');
                }
                if (array_intersect(['rule_type','vat_percent','contract_quantity'],array_keys($entry))
                    && (!in_array($entry['rule_type']??null,\Brebo\Office\Calculation\OfficeCalcLineRules::TYPES,true)
                    || !is_string($entry['contract_quantity']??null)
                    || !preg_match('/^(?:0|[1-9][0-9]{0,7})(?:\\.[0-9]{1,4})?$/D',$entry['contract_quantity'])
                    || !is_string($entry['vat_percent']??null)
                    || !preg_match('/^(?:0|[1-9][0-9]{0,2})(?:\\.[0-9]{1,2})?$/D',$entry['vat_percent'])
                    || bccomp($entry['vat_percent'],'100',2)>0)) {
                    throw new DomainException('Ongeldige vastgelegde regeleigenschappen in de offerte.');
                }
            }
            // Version-bound internal price evidence is explicitly recognized;
            // customer PDFs show its agreed sale total, never internal margins.
            if (isset($snapshot['commercial_breakdown'])) {
                $commercial = $snapshot['commercial_breakdown'];
                if (!is_array($commercial) || !in_array($commercial['method']??null,['recipe_tail_costs','single_margin','external_confirmed_source'],true)
                    || ($commercial['calculation_version']??null)!==(int)$data['calculation_version']
                    || !is_int($commercial['amount_ex_vat_cents']??null)
                    || $commercial['amount_ex_vat_cents']!==(int)$cents
                    || ($commercial['sales_price_ex_vat']??null)!==$snapshot['commercial_sale_price_ex_vat']
                    || !is_string($commercial['source_hash']??null)
                    || !preg_match('/^[a-f0-9]{64}$/D',$commercial['source_hash'])) {
                    throw new DomainException('Commerciële berekening wijkt af van de vastgelegde offerte.');
                }
                if ($commercial['method']==='external_confirmed_source') {
                    // Only the confirmed original VAT amounts are eligible, never a guessed rate.
                    $vat=$commercial['vat_amount']??null;$inclusive=$commercial['sale_incl_vat']??null;
                    if (!is_string($vat)||!is_string($inclusive)
                        || !preg_match('/^(?:0|[1-9][0-9]{0,11})\.[0-9]{2}$/D',$vat)
                        || !preg_match('/^(?:0|[1-9][0-9]{0,11})\.[0-9]{2}$/D',$inclusive)
                        || bccomp(bcmul($commercial['sales_price_ex_vat'],'100',0),(string)$cents,0)!==0
                        || bccomp(bcadd($commercial['sales_price_ex_vat'],$vat,2),$inclusive,2)!==0)
                        throw new DomainException('De bevestigde btw en het totaalbedrag sluiten niet aan.');
                    $vatSummary=['vat'=>(int)bcmul($vat,'100',0),'inclusive'=>(int)bcmul($inclusive,'100',0)];
                }
            }
            $vatSummary??=self::nativeVat($snapshot);
        } elseif (!is_array($snapshot['sections']??null) || !$snapshot['sections']) {
            throw new DomainException('Volledige vastgelegde klantofferte vereist.');
        }
        $pdf=new OfficePdfWriter();
        $heading='Offerte '.$data['document_number'];
        $sub='Offerteversie '.$data['quotation_version'];
        $pdf->heading($heading,$sub);
        $y=172;
        $ensureSpace=static function(int $height) use ($pdf,$heading,$sub,&$y): void {
            if ($y+$height>774) {$pdf->finishPage();$pdf->heading($heading,$sub);$y=172;}
        };
        $line=static function(string $value,bool $bold=false) use ($pdf,$ensureSpace,&$y): void {
            $limit=$bold?42:50;
            foreach (explode("\n",str_replace(["\r\n","\r"],"\n",$value)) as $paragraph) {
                $remaining=$paragraph===''?' ':$paragraph;
                while (mb_strlen($remaining)>$limit) {
                    $chunk=mb_substr($remaining,0,$limit);
                    $space=mb_strrpos($chunk,' ');
                    $length=$space!==false && $space>0?$space:$limit;
                    $ensureSpace(15);
                    $pdf->text(42,$y,mb_substr($remaining,0,$length),$bold?12:10,$bold);
                    $y+=15;
                    $remaining=mb_substr($remaining,$length);
                    if ($space!==false && $space>0) $remaining=ltrim($remaining,' ');
                }
                $ensureSpace(15);
                $pdf->text(42,$y,$remaining,$bold?12:10,$bold);
                $y+=15;
            }
        };
        $section=static function(string $label) use ($line,$ensureSpace,&$y): void {
            $ensureSpace(45);
            $y+=8;
            $line($label,true);
        };
        $line($snapshot['title'],true);
        if ($calculationSource) {
            $customerText=$snapshot['customer_text']??[];
            if (!is_array($customerText) || OfficeCalculationQuotationDraft::customerText($customerText)!==$customerText)
                throw new DomainException('Ongeldige vastgelegde offertetekst.');
            foreach (['introduction','scope'] as $key) {
                if (isset($customerText[$key])) {
                    $section(OfficeCalculationQuotationDraft::CUSTOMER_TEXT_LABELS[$key]);
                    $line($customerText[$key]);
                }
            }
            $section('Werkzaamheden');
            foreach ($snapshot['lines'] as $entry) {
                $type=$entry['rule_type']??'normal';
                if ($type==='note') {$line('Toelichting: '.$entry['description']);continue;}
                $prefix=match($type) {
                    'option'=>'Optie (niet inbegrepen): ',
                    'allowance'=>'Stelpost: ',
                    'distributed'=>'Verdisconteerd: ',
                    'adjustable'=>'Verrekenbaar: ',
                    default=>'',
                };
                $text=$prefix.$entry['quantity'].' x '.$entry['description'];
                if ($type==='adjustable' && bccomp($entry['quantity'],$entry['contract_quantity'],4)!==0)
                    $text.=' (contracthoeveelheid '.$entry['contract_quantity'].')';
                if (isset($entry['vat_percent'])) $text.=' · btw '.str_replace('.',',',$entry['vat_percent']).'%';
                $line($text);
            }
        } else {
            foreach ($snapshot['sections'] as $label=>$body) {
                if (!is_string($label) || !is_string($body)) throw new DomainException('Onbekend offertehoofdstuk.');
                $section($label);$line($body);
            }
        }
        if ($calculationSource) {
            foreach (['technical','exclusions','planning'] as $key) {
                if (isset($customerText[$key])) {
                    $section(OfficeCalculationQuotationDraft::CUSTOMER_TEXT_LABELS[$key]);
                    $line($customerText[$key]);
                }
            }
        }
        $formatCents=static fn(int $value):string=>number_format(intdiv($value,100),0,',','.').','.sprintf('%02d',$value%100);
        $ensureSpace($vatSummary===null?45:75);
        $section('Investering');
        $line('Totaal exclusief btw: '.$currency.' '.$formatCents((int)$cents));
        if ($vatSummary!==null) {
            $line('Btw: '.$currency.' '.$formatCents($vatSummary['vat']));
            $line('Totaal inclusief btw: '.$currency.' '.$formatCents($vatSummary['inclusive']),true);
        }
        $schedule = $snapshot['term_schedule'] ?? [];
        $amounts = OfficeQuotationTermSchedule::amounts($schedule, (int)$cents);
        if ($schedule) $section('Termijnschema exclusief btw');
        foreach ($schedule as $index => $term) {
            $line(($index + 1).'. '.$term['description'].' - '.OfficeQuotationTermSchedule::percentage($term['basis_points']).'% - '.$currency.' '.$amounts[$index]);
        }
        if ($calculationSource) {
            foreach (['validity','warranty','acceptance'] as $key) {
                if (isset($customerText[$key])) {
                    $section(OfficeCalculationQuotationDraft::CUSTOMER_TEXT_LABELS[$key]);
                    $line($customerText[$key]);
                }
            }
        }
        return $pdf->render();
    }
}

