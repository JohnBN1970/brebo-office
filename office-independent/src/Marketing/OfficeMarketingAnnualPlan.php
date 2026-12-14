<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

use InvalidArgumentException;

/** Internal plans share the editorial revision ledger, not the public publication contract. */
final class OfficeMarketingAnnualPlan
{
    public const TYPE = 'annual_plan';
    public const FIELDS = [
        'plan_brand'=>120, 'plan_year'=>4, 'plan_kpis'=>6000, 'plan_channels'=>12000,
        'plan_owners'=>6000, 'plan_budget'=>12000, 'plan_campaigns'=>12000,
    ];

    public static function normalize(array $input): array
    {
        $result = [];
        foreach (self::FIELDS as $key=>$max) {
            $value = $input[$key] ?? '';
            if (!is_string($value) || !mb_check_encoding($value,'UTF-8') || mb_strlen($value,'UTF-8') > $max
                || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
                throw new InvalidArgumentException('Ongeldig jaarplanveld: '.$key.'.');
            }
            $result[$key] = trim(str_replace(["\r\n","\r"], "\n", $value));
        }
        if (preg_match('/[\n\t]/',$result['plan_brand'])) throw new InvalidArgumentException('Gebruik één merknaam.');
        if ($result['plan_year'] !== '' && !preg_match('/^(?:19[0-9]{2}|20[0-9]{2}|21[0-9]{2})$/D',$result['plan_year'])) {
            throw new InvalidArgumentException('Gebruik een geldig planjaar (1900–2199).');
        }
        self::summary($result);
        return $result;
    }

    /** All arithmetic is integer cents; campaign allocations are part of media, not additional expense. */
    public static function summary(array $plan): array
    {
        $budget = []; $campaigns = []; $seen = []; $media = 0; $work = 0; $allocated = 0;
        foreach (self::rows($plan['plan_budget'] ?? '',3,'begroting') as [$category,$label,$amount]) {
            if (!in_array($category,['media','werkzaamheden'],true) || $label === '' || mb_strlen($label)>160) {
                throw new InvalidArgumentException('Begrotingsregel: media of werkzaamheden | omschrijving | bedrag in euro.');
            }
            $key = $category.'|'.mb_strtolower($label);
            if (isset($seen[$key])) throw new InvalidArgumentException('Dubbele begrotingsregel: '.$label.'.');
            $seen[$key]=true; $cents=self::cents($amount);
            $budget[]=['category'=>$category,'label'=>$label,'cents'=>$cents];
            if ($category==='media') $media+=$cents; else $work+=$cents;
        }
        $seen=[]; $seenIds=[];
        foreach (self::rows($plan['plan_campaigns'] ?? '',5,'campagnes',6) as $columns) {
            [$start,$end,$label,$amount,$note]=$columns;
            $reference=$columns[5]??'';
            $campaignId=null;
            if ($reference!=='') {
                $campaignId=filter_var($reference,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if (!preg_match('/^[1-9][0-9]{0,18}$/D',$reference) || !is_int($campaignId) || isset($seenIds[$campaignId])) {
                    throw new InvalidArgumentException('Gebruik een uniek, positief bestaand intake-campagne-ID per campagneregel, of laat het leeg.');
                }
                $seenIds[$campaignId]=true;
            }
            if (($plan['plan_year'] ?? '') === '' || !self::validDate($start,$plan['plan_year'])
                || !self::validDate($end,$plan['plan_year']) || $start>$end || $label==='' || mb_strlen($label)>160 || mb_strlen($note)>500) {
                throw new InvalidArgumentException('Campagne: geldige begin- en einddatum binnen het planjaar | naam | mediabudget | toelichting.');
            }
            $key=mb_strtolower($label);
            if(isset($seen[$key])) throw new InvalidArgumentException('Dubbele campagnenaam: '.$label.'.');
            $seen[$key]=true; $cents=self::cents($amount); $allocated+=$cents;
            $campaigns[]=['start'=>$start,'end'=>$end,'label'=>$label,'cents'=>$cents,'note'=>$note,'campaign_id'=>$campaignId];
        }
        usort($campaigns,static fn(array $a,array $b):int=>[$a['start'],$a['end'],$a['label']]<=>[$b['start'],$b['end'],$b['label']]);
        return ['budget'=>$budget,'campaigns'=>$campaigns,'media'=>$media,'work'=>$work,
            'total'=>$media+$work,'allocated'=>$allocated,'unallocated'=>$media-$allocated];
    }

    public static function reviewErrors(array $draft): array
    {
        $errors=[];
        foreach (['plan_brand'=>'merk','plan_year'=>'planjaar','audience'=>'doelgroep','goal'=>'doelstellingen',
            'plan_kpis'=>'KPI’s','plan_channels'=>'kanaalstrategie','plan_owners'=>'verantwoordelijkheden','body'=>'strategie en uitvoering',
            'plan_budget'=>'begroting','plan_campaigns'=>'campagneplanning'] as $key=>$label) {
            if (trim($draft[$key]??'')==='') $errors[]='Vul '.$label.' in.';
        }
        $s=self::summary($draft);
        if ($s['unallocated']<0) $errors[]='De campagneallocaties overschrijden het geplande mediabudget.';
        return $errors;
    }

    private static function rows(string $text,int $columns,string $label,?int $alternative=null): array
    {
        $rows=[];
        foreach (preg_split('/\r\n|\r|\n/',$text) ?: [] as $line) {
            if(trim($line)==='') continue;
            $row=array_map('trim',explode('|',$line));
            if((count($row)!==$columns && count($row)!==$alternative) || count($rows)>=100) throw new InvalidArgumentException('Controleer het formaat en maximum van 100 regels voor '.$label.'.');
            $rows[]=$row;
        }
        return $rows;
    }

    private static function cents(string $value): int
    {
        if(!preg_match('/^[0-9]{1,9}(?:[.,][0-9]{1,2})?$/D',$value)) {
            throw new InvalidArgumentException('Gebruik een niet-negatief eurobedrag zonder duizendtalscheiding (maximaal twee decimalen).');
        }
        $parts=explode('.',str_replace(',','.',$value),2);
        return (int)$parts[0]*100+(int)str_pad($parts[1]??'',2,'0');
    }

    private static function validDate(string $value,string $year): bool
    {
        return preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$value,$m)===1
            && $m[1]===$year && checkdate((int)$m[2],(int)$m[3],(int)$m[1]);
    }

    public static function euro(int $cents): string
    {
        $absolute=abs($cents);
        return ($cents<0?'-':'').'€ '.number_format(intdiv($absolute,100),0,',','.').','.str_pad((string)($absolute%100),2,'0',STR_PAD_LEFT);
    }
}
