<?php
declare(strict_types=1);
namespace Brebo\Office\Sales;

require_once __DIR__.'/OfficeSalesBilling.php';

/** Plain UBL 2.1 invoice export. No network, Peppol profile or transport. */
final class OfficeSalesUbl {
  private const NS='urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
  private const CBC='urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';
  private const CAC='urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';

  public static function eligible(array $row): bool {
    return ($row['status']??null)==='sent'&&trim((string)($row['invoice_number']??''))!=='';
  }

  private static function add(\DOMElement $parent,string $name,?string $value=null,array $attrs=[]): \DOMElement {
    $doc=$parent->ownerDocument;
    $node=$doc->createElementNS(str_starts_with($name,'cbc:')?self::CBC:self::CAC,$name);
    if($value!==null){
      if(!preg_match('//u',$value)||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]|\x{FFFE}|\x{FFFF}/u',$value))throw new \DomainException('Factuur bevat ongeldige XML-tekst.');
      $node->appendChild($doc->createTextNode($value));
    }
    foreach($attrs as $key=>$v)$node->setAttribute($key,$v);
    $parent->appendChild($node);return $node;
  }
  private static function amount(\DOMElement $parent,string $name,int $cents): void {
    if($cents<0)throw new \DomainException('Negatieve bedragen vereisen een afzonderlijk creditnotacontract.');
    self::add($parent,'cbc:'.$name,OfficeSalesBilling::decimal($cents),['currencyID'=>'EUR']);
  }
  private static function taxCategory(\DOMElement $parent,string $name,string $rate): void {
    if(!in_array($rate,['0','9','21'],true))throw new \DomainException('Niet ondersteund btw-tarief.');
    $category=self::add($parent,'cac:'.$name);
    // Office explicitly defines 0 as the ordinary zero rate, not exempt/reverse charge.
    self::add($category,'cbc:ID',$rate==='0'?'Z':'S');
    self::add($category,'cbc:Percent',$rate);
    self::add(self::add($category,'cac:TaxScheme'),'cbc:ID','VAT');
  }
  private static function party(\DOMElement $root,string $role,array $data): void {
    $name=trim((string)($data['legal_name']??''))?:trim((string)($data['display_name']??''));
    $country=(string)($data['country_code']??'');
    if($name===''||!preg_match('/^[A-Z]{2}$/D',$country)||trim((string)($data['street']??''))===''||trim((string)($data['city']??''))===''||trim((string)($data['postal_code']??''))==='')throw new \DomainException('Volledige vastgelegde factuuradresgegevens ontbreken voor UBL.');
    $party=self::add(self::add($root,'cac:'.$role),'cac:Party');
    self::add(self::add($party,'cac:PartyName'),'cbc:Name',$name);
    $address=self::add($party,'cac:PostalAddress');
    self::add($address,'cbc:StreetName',(string)$data['street']);
    self::add($address,'cbc:CityName',(string)$data['city']);
    self::add($address,'cbc:PostalZone',(string)$data['postal_code']);
    self::add(self::add($address,'cac:Country'),'cbc:IdentificationCode',$country);
    if(trim((string)($data['vat_number']??''))!==''){
      $tax=self::add($party,'cac:PartyTaxScheme');
      self::add($tax,'cbc:CompanyID',(string)$data['vat_number']);
      self::add(self::add($tax,'cac:TaxScheme'),'cbc:ID','VAT');
    }
    $entity=self::add($party,'cac:PartyLegalEntity');
    self::add($entity,'cbc:RegistrationName',$name);
    if(!empty($data['kvk']))self::add($entity,'cbc:CompanyID',(string)$data['kvk'],['schemeID'=>'0106']);
    if(!empty($data['contact_name'])||!empty($data['email'])){
      $contact=self::add($party,'cac:Contact');
      if(!empty($data['contact_name']))self::add($contact,'cbc:Name',(string)$data['contact_name']);
      if(!empty($data['email']))self::add($contact,'cbc:ElectronicMail',(string)$data['email']);
    }
  }

  public static function render(array $invoice): string {
    $invoice=OfficeSalesBilling::defaults($invoice);
    if(!self::eligible($invoice))throw new \DomainException('UBL is alleen beschikbaar na bevestigde factuuruitgifte.');
    if(!class_exists(\DOMDocument::class))throw new \RuntimeException('XML-export niet beschikbaar.');
    $date=OfficeSalesBilling::dueDate((string)$invoice['invoice_date'],'0');
    $due=OfficeSalesBilling::dueDate((string)$invoice['due_date'],'0');
    if($due<$date)throw new \DomainException('Ongeldige vervaldatum.');
    $number=(string)$invoice['invoice_number'];
    $customer=json_decode((string)$invoice['customer_json'],true,32,JSON_THROW_ON_ERROR);
    $lines=json_decode((string)$invoice['lines_json'],true,32,JSON_THROW_ON_ERROR);
    if(!is_array($customer)||!is_array($lines)||!array_is_list($lines))throw new \DomainException('Ongeldige factuursnapshot.');
    $calculated=OfficeSalesBilling::totals($lines,(string)$invoice['price_mode']);
    // Verify, never overwrite the existing integer-cent source of truth.
    foreach(['net_cents','vat_cents','gross_cents'] as $key)if((int)$invoice[$key]!==$calculated[$key])throw new \DomainException('Factuurtotalen sluiten niet aan.');
    foreach($lines as $i=>$line)foreach(['net_cents','vat_cents','gross_cents'] as $key)if(!isset($line[$key])||(int)$line[$key]!==$calculated['lines'][$i][$key])throw new \DomainException('Factuurregelbedragen sluiten niet aan.');
    $net=(int)$invoice['net_cents'];$vat=(int)$invoice['vat_cents'];$gross=(int)$invoice['gross_cents'];$g=(int)$invoice['g_cents'];
    if($gross<=0||$g<0||$g>$net||($g>0&&!OfficeSalesBilling::validGiban((string)$invoice['g_iban'])))throw new \DomainException('Ongeldige betaalverdeling.');
    $allocation=OfficeSalesBilling::allocation(['labor_amount'=>OfficeSalesBilling::decimal((int)$invoice['labor_cents']),'g_percent'=>OfficeSalesBilling::percentText((int)$invoice['g_rate_units']),'g_iban'=>(string)$invoice['g_iban']],$net,$gross);
    if($allocation['g_cents']!==$g)throw new \DomainException('G-rekeningverdeling sluit niet aan.');
    $doc=new \DOMDocument('1.0','UTF-8');$doc->formatOutput=true;
    $root=$doc->createElementNS(self::NS,'Invoice');$doc->appendChild($root);
    $root->setAttributeNS('http://www.w3.org/2000/xmlns/','xmlns:cbc',self::CBC);
    $root->setAttributeNS('http://www.w3.org/2000/xmlns/','xmlns:cac',self::CAC);
    self::add($root,'cbc:UBLVersionID','2.1');
    self::add($root,'cbc:ID',$number);
    self::add($root,'cbc:IssueDate',$date);
    self::add($root,'cbc:DueDate',$due);
    self::add($root,'cbc:InvoiceTypeCode','380');
    $context=OfficeSalesBilling::documentContext($invoice);
    if($context['project']!=='')self::add($root,'cbc:Note','Project: '.$context['project']);
    if($context['contract']!=='')self::add($root,'cbc:Note','Contract: '.$context['contract']);
    if($g>0)self::add($root,'cbc:Note','Gesplitste betaling: EUR '.OfficeSalesBilling::decimal($g).' naar de G-rekening; EUR '.OfficeSalesBilling::decimal($gross-$g).' naar de gewone rekening. Zie PDF en betalingscondities.');
    self::add($root,'cbc:DocumentCurrencyCode','EUR');
    self::add($root,'cbc:LineCountNumeric',(string)count($lines));
    if(trim((string)($invoice['reference']??''))!=='')self::add($root,'cbc:BuyerReference',(string)$invoice['reference']);
    if($context['contract']!=='')self::add(self::add($root,'cac:ContractDocumentReference'),'cbc:ID',$context['contract']);
    // Same issuer as the current native Office PDF. Centralize both on a
    // future shared immutable issuer snapshot before enabling other issuers.
    self::party($root,'AccountingSupplierParty',['legal_name'=>'BREBO Bouw en Advies B.V.','street'=>'Plaza 25A','postal_code'=>'4782 SL','city'=>'Moerdijk','country_code'=>'NL','vat_number'=>'NL865894607B01','kvk'=>'92123139','email'=>'info@brebobv.nl']);
    self::party($root,'AccountingCustomerParty',$customer);
    $accounts=['BENEFICIARY'=>['iban'=>'NL19ABNA0894351567','cents'=>$gross-$g]];
    if($g>0)$accounts['GACCOUNT']=['iban'=>(string)$invoice['g_iban'],'cents'=>$g];
    foreach($accounts as $id=>$account){
      $means=self::add($root,'cac:PaymentMeans');
      self::add($means,'cbc:ID',$id);
      self::add($means,'cbc:PaymentMeansCode','58');
      self::add($means,'cbc:PaymentID',$number);
      self::add(self::add($means,'cac:PayeeFinancialAccount'),'cbc:ID',$account['iban']);
    }
    foreach($accounts as $id=>$account){
      $terms=self::add($root,'cac:PaymentTerms');
      self::add($terms,'cbc:PaymentMeansID',$id);
      self::add($terms,'cbc:Note',$id==='GACCOUNT'?'G-rekening':'Gewone rekening');
      self::amount($terms,'Amount',$account['cents']);
      self::add($terms,'cbc:PaymentDueDate',$due);
    }
    $taxTotal=self::add($root,'cac:TaxTotal');self::amount($taxTotal,'TaxAmount',$vat);
    foreach(OfficeSalesBilling::taxes($lines) as $rate=>$total){
      $sub=self::add($taxTotal,'cac:TaxSubtotal');
      self::amount($sub,'TaxableAmount',$total['net_cents']);self::amount($sub,'TaxAmount',$total['vat_cents']);
      self::taxCategory($sub,'TaxCategory',(string)$rate);
    }
    $total=self::add($root,'cac:LegalMonetaryTotal');
    self::amount($total,'LineExtensionAmount',$net);self::amount($total,'TaxExclusiveAmount',$net);
    self::amount($total,'TaxInclusiveAmount',$gross);
    // The original issued invoice is not a live payment statement.
    self::amount($total,'PayableAmount',$gross);
    foreach($lines as $i=>$line){
      $itemLine=self::add($root,'cac:InvoiceLine');
      self::add($itemLine,'cbc:ID',(string)($i+1));
      self::add($itemLine,'cbc:InvoicedQuantity',(string)$line['quantity']);
      self::amount($itemLine,'LineExtensionAmount',(int)$line['net_cents']);
      $lineTax=self::add($itemLine,'cac:TaxTotal');self::amount($lineTax,'TaxAmount',(int)$line['vat_cents']);
      $item=self::add($itemLine,'cac:Item');self::add($item,'cbc:Name',(string)$line['description']);
      self::taxCategory($item,'ClassifiedTaxCategory',(string)$line['vat']);
      $price=self::add($itemLine,'cac:Price');
      if($invoice['price_mode']==='incl'){
        // A net price per actual invoiced base quantity preserves the exact
        // rounded net line amount; never invent a two-decimal net unit price.
        self::amount($price,'PriceAmount',(int)$line['net_cents']);
        self::add($price,'cbc:BaseQuantity',(string)$line['quantity']);
      }else{
        self::amount($price,'PriceAmount',OfficeSalesBilling::cents((string)$line['price'],7));
        self::add($price,'cbc:BaseQuantity','1');
      }
    }
    $bytes=$doc->saveXML();
    if($bytes===false)throw new \RuntimeException('UBL-export mislukt.');
    return $bytes;
  }
}
