<?php

declare(strict_types=1);

namespace Brebo\Office\Finance;

/**
 * BREBO Office bank evidence projection. Never imports invoice documents.
 * No Drupal dependency and no implicit invoice/payment matching.
 */
final class OfficeMoneybirdBankSnapshot {

  private static function stringValue(mixed $value): string {
    return is_string($value)||is_int($value)?(string)$value:'';
  }

  /**
   * @param array<string,mixed> $payload
   * @return array{provider:string,accounts:list<array<string,string>>,transactions:list<array<string,string>>,balances_available:bool,period:string,booked_balances?:array}
   */
  public static function fromIntegrationApi(array $payload): array {
    if (($payload['status'] ?? null) !== 'ok' || ($payload['provider'] ?? null) !== 'moneybird') {
      throw new \InvalidArgumentException('Invalid bank snapshot provider');
    }
    $bank = $payload['bank'] ?? null;
    if (!is_array($bank) || ($bank['balances_available'] ?? null) !== false
      || !is_array($bank['accounts'] ?? null) || !is_array($bank['transactions'] ?? null)) {
      throw new \InvalidArgumentException('Incomplete bank snapshot');
    }
    $accounts = [];$accountOccurrences=[];
    foreach ($bank['accounts'] as $account) {
      if (!is_array($account)) continue;
      $id = trim(self::stringValue($account['id'] ?? null));
      if ($id==='') continue;
      $accountOccurrences[$id]=($accountOccurrences[$id]??0)+1;
      $currency = strtoupper(trim(self::stringValue($account['currency'] ?? null)));
      if (!preg_match('/^[A-Z]{3}$/D', $currency) || isset($accounts[$id])) continue;
      $accounts[$id] = ['id'=>$id,'name'=>self::stringValue($account['name'] ?? null),'identifier'=>self::stringValue($account['identifier'] ?? null),'currency'=>$currency];
    }
    $transactions = [];$mutationOccurrences=[];
    foreach ($bank['transactions'] as $mutation) {
      if (!is_array($mutation)) continue;
      $id = trim(self::stringValue($mutation['id'] ?? null));
      $accountId = trim(self::stringValue($mutation['financial_account_id'] ?? null));
      if ($id===''||$accountId==='') continue;
      $key = 'moneybird:' . $accountId . ':' . $id;
      $mutationOccurrences[$key]=($mutationOccurrences[$key]??0)+1;
      // Do not turn a binary floating-point value into exact payment evidence.
      // Keep the readable row if possible, but mark it ineligible for comparison.
      $rawAmount=$mutation['amount']??null;
      $amount=trim(is_float($rawAmount)?(string)$rawAmount:self::stringValue($rawAmount));
      if (!isset($accounts[$accountId]) || !preg_match('/^-?\d+(?:\.\d{1,4})?$/D', $amount) || isset($transactions[$key])) continue;
      $transactions[$key] = [
        'provider'=>'moneybird','transaction_id'=>$key,'source_mutation_id'=>$id,
        'financial_account_id'=>$accountId,'amount'=>$amount,
        'currency'=>$accounts[$accountId]['currency'],
        'booking_date'=>self::stringValue($mutation['date'] ?? null),
        'description'=>self::stringValue($mutation['message'] ?? null),
        'end_to_end_id'=>'','counterparty_iban'=>'',
        'matching_status'=>is_float($rawAmount)?'invalid_source_amount':'unverified',
      ];
    }
    // The old projection deduplicated by overwriting. Preserve the first readable
    // occurrence and mark ambiguity even if a duplicate row itself was malformed.
    foreach($transactions as $key=>&$row)if($mutationOccurrences[$key]!==1
        ||($accountOccurrences[$row['financial_account_id']]??0)!==1)$row['matching_status']='ambiguous_source';
    unset($row);
    $snapshot=['provider'=>'moneybird','accounts'=>array_values($accounts),'transactions'=>array_values($transactions),'balances_available'=>false,'period'=>in_array($bank['period']??null,['this_month','this_week'],true)?$bank['period']:'unknown'];
    // Preserve the existing Finance dashboard's separate accounting-report
    // contract; absence or invalidity cannot be replaced with a guessed zero.
    $report=$bank['booked_balances']??null;
    $stamp=is_array($report)?($report['retrieved_at']??null):null;
    if(is_array($report)&&($report['source']??null)==='moneybird_bank_balance_report'
      &&($report['period']??null)==='this_month'&&is_array($report['accounts']??null)
      &&is_string($stamp)&&preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D',$stamp)
      &&count(array_unique(array_column($accounts,'currency')))===1){
      $date=\DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s.v\\Z',$stamp,new \DateTimeZone('UTC'));
      if($date!==false&&$date->format('Y-m-d\\TH:i:s.v\\Z')===$stamp){
        $rows=[];$valid=true;
        foreach($report['accounts'] as $row){
          $id=is_array($row)?($row['financial_account_id']??null):null;
          $amount=is_array($row)?($row['amount']??null):null;
          if(!is_string($id)||!isset($accounts[$id])||($accountOccurrences[$id]??0)!==1||isset($rows[$id])
            ||!is_string($amount)||!preg_match('/^-?\d{1,10}(?:\.\d{1,4})?$/D',$amount)){
            $valid=false;break;
          }
          $rows[$id]=['financial_account_id'=>$id,'amount'=>$amount];
        }
        if($valid&&$rows)$snapshot['booked_balances']=['source'=>'moneybird_bank_balance_report',
          'period'=>'this_month','retrieved_at'=>$stamp,'accounts'=>array_values($rows)];
      }
    }
    return $snapshot;
  }
}
