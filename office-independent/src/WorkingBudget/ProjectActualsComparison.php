<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;

use DomainException;

require_once dirname(__DIR__).'/Project/OfficeProjectDashboardSources.php';

/**
 * Project-wide position at a date, not a finished-project performance measure.
 * The caller resolves the verified locked baseline and authorized approved-hour
 * ledger; presence, material orders and deliveries are not actual consumption.
 * Preserve exact seconds and decimal budget hours, without pricing presence.
 */
final class ProjectActualsComparison
{
    public static function build(array $view,?array $approved,?array $posted,string $date):array
    {
        $day=\DateTimeImmutable::createFromFormat('!Y-m-d',$date,new \DateTimeZone('UTC'));
        if(!$day||$day->format('Y-m-d')!==$date||!is_int($view['project_id']??null)||$view['project_id']<1)
            throw new DomainException('Ongeldige nacalculatiebron.');
        $baseline=$view['baseline_id']??null;
        $version=$view['baseline_version']??null;
        $snapshot=$view['execution_snapshot']??null;
        if($baseline!==null&&(!is_int($baseline)||$baseline<1||!is_int($version)||$version<1))
            throw new DomainException('Ongeldige vastgelegde werkbegroting.');
        if($snapshot!==null&&($baseline===null||!is_array($snapshot)
            ||!is_string($snapshot['source_hash']??null)||preg_match('/^[a-f0-9]{64}$/D',$snapshot['source_hash'])!==1))
            throw new DomainException('Ongeldige geaccepteerde uitvoeringsbron.');
        $hours=\Brebo\Office\Project\OfficeProjectDashboardSources::budgetHours($snapshot);
        $budgetSeconds=$hours===null?null:bcmul($hours,'3600',4);
        $actualSeconds=null;$approvalCount=null;$historyHash=null;
        if($approved!==null){
            if(($approved['as_of']??null)!==$date||!is_array($approved['months']??null))
                throw new DomainException('Goedgekeurde uren hebben een andere peildatum.');
            $approvalCount=self::nonnegative($approved['entries']??null);
            $total=self::nonnegative($approved['seconds']??null);
            if($approvalCount===0&&$total!==0)throw new DomainException('Uren zonder goedgekeurde boeking.');
            $actualSeconds=$approvalCount===0?null:$total;
            $historyHash=hash('sha256',json_encode([$date,$approvalCount,$total,$approved['months']],JSON_THROW_ON_ERROR));
        }
        $difference=$budgetSeconds!==null&&$actualSeconds!==null?bcsub((string)$actualSeconds,$budgetSeconds,4):null;
        $budgetLabor=null;
        if($baseline!==null){
            $budgetLabor=0;
            if(!is_array($view['cost_lines']??null))throw new DomainException('Begrotingsregels ontbreken.');
            foreach($view['cost_lines'] as $line)if(($line['cost_type']??null)==='labor'){
                $cents=self::nonnegative($line['baseline_cents']??null);
                if($budgetLabor>PHP_INT_MAX-$cents)throw new DomainException('Arbeidsbudget buiten bereik.');
                $budgetLabor+=$cents;
            }
        }
        $postedCents=null;$postedSeconds=null;$postedCount=null;
        if($posted!==null){
            $postedCount=self::nonnegative($posted['entries']??null);
            $cents=self::nonnegative($posted['actual_cost_cents']??null);
            $seconds=self::nonnegative($posted['approved_seconds']??null);
            if($postedCount===0&&($seconds!==0||$cents!==0))throw new DomainException('Arbeidskosten zonder boeking.');
            // Both queries must cover the same date; discrepancies are not
            // converted into full coverage or added to a second cost source.
            if($approvalCount!==null&&($postedCount>$approvalCount||$seconds>($approved['seconds']??0))){
                $postedCount=null;
            }elseif($postedCount>0){
                $postedCents=$cents;$postedSeconds=$seconds;
            }
        }
        return ['project_id'=>$view['project_id'],'as_of'=>$date,'baseline_id'=>$baseline,'baseline_version'=>$version,
            'source_sha256'=>$snapshot['source_hash']??null,'budget_hours'=>$hours,'budget_seconds'=>$budgetSeconds,
            'approved_entries'=>$approvalCount,'approved_seconds'=>$actualSeconds,'approved_summary_sha256'=>$historyHash,
            'difference_seconds'=>$difference,'budget_labor_cents'=>$budgetLabor,
            'posted_labor_entries'=>$postedCount,'posted_labor_cents'=>$postedCents,'posted_labor_seconds'=>$postedSeconds,
            'material_consumption_quantity'=>null,'material_consumption_cost_cents'=>null,
            'scope'=>'whole_project_to_date','final_performance_proven'=>false,'norm_change_permitted'=>false];
    }

    /** Factual project observation only: not a proposed productivity norm or financial disclosure. */
    public static function knowledgeDraft(array $comparison):?array
    {
        if(($comparison['scope']??null)!=='whole_project_to_date'||$comparison['budget_hours']===null
            ||$comparison['approved_seconds']===null||$comparison['difference_seconds']===null
            ||$comparison['source_sha256']===null||$comparison['approved_summary_sha256']===null)return null;
        $evidence=['project_id'=>$comparison['project_id'],'baseline_id'=>$comparison['baseline_id'],
            'baseline_version'=>$comparison['baseline_version'],'source_sha256'=>$comparison['source_sha256'],
            'as_of'=>$comparison['as_of'],'budget_hours'=>$comparison['budget_hours'],
            'approved_seconds'=>$comparison['approved_seconds'],'approved_entries'=>$comparison['approved_entries'],
            'approved_summary_sha256'=>$comparison['approved_summary_sha256'],'difference_seconds'=>$comparison['difference_seconds']];
        $hash=hash('sha256',json_encode($evidence,JSON_THROW_ON_ERROR));
        $source='office:nacalculatie:project:'.$evidence['project_id'].':baseline:'.$evidence['baseline_id'].':'.$evidence['as_of'].':'.$hash;
        $content="Projectgebonden waarneming ter beoordeling; GEEN arbeidsnorm of prijscorrectie.\n"
            ."Peildatum ".$evidence['as_of'].". Vergrendelde werkbegroting #".$evidence['baseline_id']." versie ".$evidence['baseline_version'].".\n"
            ."Begroot voor het volledige project: ".$evidence['budget_hours']." arbeidsuren. "
            ."Tot de peildatum geregistreerd in het goedgekeurde urenregister: ".$evidence['approved_seconds']." seconden in ".$evidence['approved_entries']." boekingen. "
            ."Verschil goedgekeurde seconden minus volledige begroting: ".$evidence['difference_seconds']." seconden.\n"
            ."Dit is geen eindnacalculatie. Resterend werk, gerealiseerde productie per werkzaamheid, taaktoedeling, volledigheid van registraties en materiaalverbruik zijn geen vastgestelde onderdelen van deze urenwaarneming. "
            ."Leid hieruit geen arbeidsnorm, materiaalverlies, prijs, rendement of automatische calculatiewijziging af. Beoordeel eerst de oorzaken en vergelijkbare productiegrondslag.\n"
            ."Geaccepteerde bron SHA-256: ".$evidence['source_sha256'].".\n"
            ."Hash van de goedgekeurde projecturensamenvatting: ".$evidence['approved_summary_sha256'].".";
        return ['hash'=>$hash,'title'=>'Nacalculatie · projectwaarneming '.$evidence['as_of'],
            'content'=>$content,'source'=>$source];
    }

    public static function render(array $data,callable $money,bool $mayPrepareKnowledge=false):string
    {
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $hours=static fn(?int $seconds):string=>$seconds===null?'Niet vastgesteld':intdiv($seconds,3600).':'.str_pad((string)(intdiv($seconds%3600,60)),2,'0',STR_PAD_LEFT).':'.str_pad((string)($seconds%60),2,'0',STR_PAD_LEFT).' uur';
        $known=static fn(?int $cents):string=>$cents===null?'Niet vastgesteld':$money($cents);
        $position='Niet vastgesteld';
        if($data['difference_seconds']!==null){
            $sign=bccomp($data['difference_seconds'],'0',4);
            $absolute=$sign<0?bcsub('0',$data['difference_seconds'],4):$data['difference_seconds'];
            $position=($sign>0?'Boven totaalbudget: ':($sign<0?'Onder totaalbudget: ':'Gelijk aan totaalbudget: '))
                .str_replace('.',',',rtrim(rtrim($absolute,'0'),'.')).' seconden';
        }
        $html='<section class="office-budget-execution" aria-label="Nacalculatie"><h3>Nacalculatie tot '.$e($data['as_of']).'</h3>'
            .'<p>Vergelijking met het volledige projectbudget, geen voortgangspercentage of definitieve prestatiemeting. Alleen goedgekeurde uren, nooit ongecontroleerde aanwezigheid.</p><dl>'
            .'<dt>Begrote arbeidsuren</dt><dd>'.($data['budget_hours']===null?'Niet volledig vastgesteld':$e(str_replace('.',',',$data['budget_hours'])).' uur').'</dd>'
            .'<dt>Goedgekeurd geregistreerd (uren:minuten:seconden)</dt><dd>'.$e($data['approved_entries']===0?'Geen goedgekeurde boekingen':$hours($data['approved_seconds'])).'</dd>'
            .'<dt>Positie tegenover het volledige urenbudget</dt><dd>'.$e($position).'</dd>'
            .'<dt>Begrote arbeidskosten</dt><dd>'.$e($known($data['budget_labor_cents'])).'</dd>'
            .'<dt>Geboekte arbeidskosten uit goedgekeurde uren</dt><dd>'.$e($known($data['posted_labor_cents'])).'</dd>'
            .'<dt>Uren in geboekte arbeidskosten (uren:minuten:seconden)</dt><dd>'.$e($hours($data['posted_labor_seconds'])).'</dd>'
            .'<dt>Werkelijk materiaalverbruik en verbruikskosten</dt><dd>Verbruik per artikel en bron wordt afzonderlijk geregistreerd indien vrijgegeven; verbruikskosten niet vastgesteld.</dd></dl>'
            .'<p>Geboekte arbeidskosten kunnen onvolledig zijn; geen dubbele optelling bij Finance. Besteld en ontvangen materiaal staan apart in Materiaal &amp; Inkoop en bewijzen geen verbruik.</p>';
        if($mayPrepareKnowledge&&self::knowledgeDraft($data)!==null)
            $html.='<p><a href="/office-test/beheer/ai-kennis?'. $e(http_build_query(['project_id'=>$data['project_id'],'domain'=>'calculation','actuals'=>'1'])).'">Projectwaarneming voorbereiden voor het kennismodel</a> · alleen als concept; afzonderlijke beoordeling vereist.</p>';
        return $html.'</section>';
    }

    private static function nonnegative(mixed $value):int
    {
        if(!is_int($value)||$value<0)throw new DomainException('Ongeldige geregistreerde bronwaarde.');
        return $value;
    }
}
