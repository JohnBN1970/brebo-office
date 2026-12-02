<?php
declare(strict_types=1);
namespace Brebo\Office\Quotation;

use Brebo\Office\Documents\OfficePdfWriter;
use Brebo\Office\Documents\OfficePrivateFileStorage;
use DomainException;
use PDO;

require_once dirname(__DIR__).'/Documents/OfficePdfWriter.php';
require_once dirname(__DIR__).'/Documents/OfficePrivateFileStorage.php';
require_once __DIR__.'/OfficeIssuedQuotationDocumentRegister.php';
require_once __DIR__.'/OfficeIssuedQuotationOutputSource.php';

final class OfficeIssuedQuotationPdf
{
    public function __construct(private PDO $db,private OfficePrivateFileStorage $storage) {}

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

    private static function render(array $data): string
    {
        $snapshot=$data['snapshot'];
        $cents=$snapshot['amount_ex_vat_cents']??null;
        $currency=$snapshot['currency']??null;
        if (!is_string($snapshot['title']??null) || trim($snapshot['title'])===''
            || !is_array($snapshot['sections']??null) || !$snapshot['sections']
            || (!is_int($cents) && !is_string($cents)) || !preg_match('/^[0-9]{1,14}$/D',(string)$cents)
            || !is_string($currency) || !preg_match('/^[A-Z]{3}$/D',$currency)) {
            throw new DomainException('Volledige vastgelegde klantofferte vereist.');
        }
        // Never omit commercial conditions or annexes that this output model cannot render.
        if (array_diff(array_keys($snapshot),['title','sections','amount_ex_vat_cents','currency'])) {
            throw new DomainException('Offertemodel bevat niet-ondersteunde onderdelen.');
        }
        $pdf=new OfficePdfWriter();
        $heading='Offerte '.$data['document_number'];
        $sub='Offerteversie '.$data['quotation_version'];
        $pdf->heading($heading,$sub);
        $y=172;
        $line=static function(string $value) use ($pdf,$heading,$sub,&$y): void {
            foreach (explode("\n",str_replace(["\r\n","\r"],"\n",$value)) as $paragraph) {
                foreach (mb_str_split($paragraph===''?' ':$paragraph,50) as $text) {
                    if ($y>774) {$pdf->finishPage();$pdf->heading($heading,$sub);$y=172;}
                    $pdf->text(42,$y,$text);
                    $y+=15;
                }
            }
        };
        $line($snapshot['title']);
        foreach ($snapshot['sections'] as $label=>$body) {
            if (!is_string($label) || !is_string($body)) throw new DomainException('Onbekend offertehoofdstuk.');
            $line('');$line($label);$line($body);
        }
        $line('');
        $line('Totaal exclusief btw: '.$currency.' '.number_format(intdiv((int)$cents,100),0,',','.').','.sprintf('%02d',(int)$cents%100));
        return $pdf->render();
    }
}
