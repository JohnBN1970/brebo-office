<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use Brebo\Office\Approval\OfficeInnovationIdea;
use Brebo\Office\Approval\OfficeInnovationFeasibility;
use InvalidArgumentException;

require_once __DIR__.'/../Approval/OfficeInnovationFeasibility.php';
require_once __DIR__.'/OfficeReportTemplates.php';
require_once __DIR__.'/OfficeReportDraftValidator.php';

/** Adapter from an already authorized current innovation snapshot to the existing report renderers.
 * No draft-store insertion, new report context, external provider, approval or issuance.
 */
final class OfficeInnovationReport
{
    public static function build(array $idea,array $archive,?array $scenario): array
    {
        $labels=OfficeInnovationFeasibility::webCriteria();
        $revision=(int)($idea['revision']??0);
        if($revision<1||!isset(OfficeInnovationIdea::STATES[$idea['status']??''])
            ||!isset(OfficeInnovationIdea::CATEGORIES[$idea['category']??''])
            ||!isset(OfficeInnovationIdea::PRIORITIES[$idea['priority']??''])
            ||!is_string($idea['title']??null)||strlen($idea['title'])>160||trim($idea['title'])===''
            ||array_diff_key($archive,$labels)!==[])throw new InvalidArgumentException('invalid_innovation_report_context');
        foreach($archive as $key=>$entry){
            if(!is_array($entry)||!self::validSnapshot($entry,$revision)
                ||!str_starts_with($entry['assessment'],"WEBONDERZOEK — concept; bronnen nog niet onafhankelijk gecontroleerd\n")
                ||(explode("\n",$entry['assessment'],4)[2]??'')!=='Criterium: '.$labels[$key]){
                throw new InvalidArgumentException('invalid_innovation_research_snapshot');
            }
        }
        if($scenario!==null&&(!self::validSnapshot($scenario,$revision)
            ||!str_starts_with($scenario['assessment'],OfficeInnovationIdea::BUSINESSCASE_HEADER."\n"))){
            throw new InvalidArgumentException('invalid_innovation_businesscase_snapshot');
        }
        $serial=0;$chapters=[];
        $block=static function(string $text,string $style='normal')use(&$serial):array{
            return ['id'=>'innovation-block-'.(++$serial),'type'=>'text','data'=>['text'=>$text,'style'=>$style]];
        };
        $chapter=static function(string $title,array $blocks)use(&$chapters,&$serial):void{
            $chapters[]=['id'=>'innovation-chapter-'.(++$serial),'title'=>$title,'blocks'=>$blocks];
        };
        $snapshot=static fn(array $entry):string=>'Handmatig opgeslagen notitie — revisie '.$entry['revision'].' · '.$entry['created'].' (servertijd). Niet onafhankelijk geverifieerd.';
        $targeted=count(array_intersect_key($archive,OfficeInnovationFeasibility::CRITERIA));
        $open=array_diff_key(OfficeInnovationFeasibility::CRITERIA,$archive);
        $status=OfficeInnovationIdea::STATES[$idea['status']];
        $chapter('Managementsamenvatting',[
            $block('INTERN VERTROUWELIJK — CONCEPT. Geen technische vrijgave, investering of automatisch GO/NO-GO-besluit.'),
            $block('Idee: '.$idea['title']."\nDossierrevisie: ".$revision."\nStatus: ".$status
                ."\nCategorie: ".OfficeInnovationIdea::CATEGORIES[$idea['category']]
                ."\nPrioriteit: ".OfficeInnovationIdea::PRIORITIES[$idea['priority']]),
            $block('Brede scan: '.(isset($archive['overview'])?'opgeslagen':'niet opgeslagen')
                .".\nGerichte webnotities: ".$targeted." van 10 criteria opgeslagen. Dit is geen bewijs van volledige onderzoeksdekking of juistheid."
                ."\nHandmatig scenario: ".($scenario===null?'niet opgeslagen':'opgeslagen; niet financieel geverifieerd').'.'),
            $block('Vervolg: '.($open!==[]?'Aanvullend onderzoek en bewijs verzamelen voor de open criteria. ':'Alle notities inhoudelijk en onafhankelijk beoordelen. ')
                .($scenario===null?'Onderbouw en bereken eerst een financieel scenario. ':'Controleer de financiële grondslag en gevoeligheden. ')
                .'Leg een gemotiveerd besluit vast bij de bevoegde beoordelaar.')
        ]);
        $chapter('Aanleiding en oplossing',[
            $block('Probleem of kans','heading'),$block((string)($idea['problem']??'')),
            $block('Voorgestelde oplossing','heading'),$block((string)($idea['proposal']??'')),
            $block('Beoogde opbrengst (verwachting, geen vastgesteld resultaat)','heading'),
            $block(($idea['benefit']??'')!==''?$idea['benefit']:'Nog niet opgegeven.')
        ]);
        $rows=["Onderzoekscriterium;Status notitie;Revisie"];
        foreach($labels as $key=>$label){
            $rows[]=$label.';'.(isset($archive[$key])?'Opgeslagen, niet geverifieerd':'Nog niet opgeslagen').';'.($archive[$key]['revision']??'-');
        }
        $chapter('Onderzoeksdekking',[
            ['id'=>'innovation-block-'.(++$serial),'type'=>'table','data'=>['title'=>'Onderzoeksregister','rows'=>implode("\n",$rows)]],
            $block('Een brede scan vervangt geen gericht onderzoek. Ook een opgeslagen notitie zonder bruikbare bronverwijzing telt alleen als notitie, niet als geverifieerd bewijs.')
        ]);
        $criterionBlocks=static function(string $key)use($archive,$labels,$block,$snapshot):array{
            $result=[$block($labels[$key],'heading')];
            if($key!=='overview')$result[]=$block('Toetsvraag: '.OfficeInnovationFeasibility::CRITERIA[$key][1]);
            if(isset($archive[$key])){
                $result[]=$block($snapshot($archive[$key]));
                $result[]=$block($archive[$key]['assessment']);
            }else{
                $result[]=$block('Open: nog geen herkenbare gerichte webnotitie opgeslagen. Geen conclusie vastgesteld.');
            }
            return $result;
        };
        $chapter('Verkenning, techniek en markt',array_merge(...array_map($criterionBlocks,['overview','technical','alternatives_market'])));
        $chapter('Eisen, duurzaamheid en uitvoerbaarheid',array_merge(...array_map($criterionBlocks,['regulation','ip','subsidy','environment','partners'])));
        $financial=$criterionBlocks('businesscase');
        $financial[]=$block('Handmatig financieel scenario','heading');
        if($scenario!==null){
            $financial[]=$block($snapshot($scenario));
            $financial[]=$block($scenario['assessment']);
            $financial[]=$block('Dit is de bewaarde, bewerkbare scenarionotitie; geen gevalideerde of definitief goedgekeurde begroting. Controleer invoer, berekening en gevoeligheid opnieuw.');
        }else{
            $financial[]=$block('Nog niet berekend. Leg investering, jaarlijkse opbrengsten of besparingen, exploitatiekosten, looptijd en onderbouwde aannames vast. Geen bedragen, rendement of terugverdientijd verondersteld.');
        }
        $chapter('Businesscase',$financial);
        $chapter('Risico, tegenbewijs en proefopzet',array_merge($criterionBlocks('risk'),$criterionBlocks('pilot')));
        $sources=[$block('Bronverwijzingen uit de laatst handmatig opgeslagen webnotities. De links en bronclaims zijn niet onafhankelijk gecontroleerd. De bronnummering hoort bij het afzonderlijke onderzoek; geen samenvoeging van nummering of automatische verificatie.')];
        $found=false;
        foreach($labels as $key=>$label){
            if(!isset($archive[$key]))continue;
            $urls=OfficeInnovationFeasibility::savedSourceUrls($archive[$key]['assessment']);
            if($urls===[])continue;
            $found=true;
            $sources[]=$block($label.' · revisie '.$archive[$key]['revision'],'heading');
            foreach($urls as $n=>$url)$sources[]=$block('Bron '.$n.': '.$url);
        }
        if(!$found)$sources[]=$block('Geen herkenbare veilige bronverwijzingen in de opgeslagen webnotities.');
        $chapter('Bronnen en herleidbaarheid',$sources);
        $decision=[$block('Vastgelegde dossierstatus: '.$status),
            $block('Besluitreden: '.(($idea['decision_reason']??'')!==''?$idea['decision_reason']:'Nog niet vastgelegd.')),
            $block('Laatste opgeslagen beoordeling','heading')];
        $assessment=(string)($idea['assessment']??'');
        $alreadyIncluded=false;
        foreach([...array_values($archive),...($scenario===null?[]:[$scenario])] as $entry){
            if((int)$entry['revision']===$revision&&$entry['assessment']===$assessment)$alreadyIncluded=true;
        }
        $decision[]=$block($assessment===''?'Nog geen beoordeling opgeslagen.':($alreadyIncluded?'Zie de opgenomen notitie van dossierrevisie '.$revision.'.':$assessment));
        $decision[]=$block('Open gerichte onderzoeken: '.($open===[]?'geen ontbrekende herkenbare notities; alle bewijs nog inhoudelijk beoordelen.':implode(', ',array_map(static fn($v)=>$v[0],$open)).'.'));
        $decision[]=$block('Besluitvorming blijft menselijk en afzonderlijk. Dit concept wijzigt geen idee, verplichting, project of investering.');
        $chapter('Besluit en vervolgstappen',$decision);
        $draft=['schema_version'=>1,'status'=>'draft','title'=>'Haalbaarheidsrapport — '.$idea['title'],'report_type'=>'free','chapters'=>$chapters];
        OfficeReportDraftValidator::validate($draft);
        return $draft;
    }

    private static function validSnapshot(array $entry,int $current):bool
    {
        $r=$entry['revision']??null;
        return (is_int($r)||(is_string($r)&&ctype_digit($r)))&&(int)$r>=2&&(int)$r<=$current
            &&is_string($entry['created']??null)&&strlen($entry['created'])<=32
            &&is_string($entry['assessment']??null)&&strlen($entry['assessment'])<=4000
            &&preg_match('//u',$entry['assessment'])===1;
    }
}
