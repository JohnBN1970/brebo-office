<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

require_once __DIR__.'/OfficeMarketReview.php';
require_once __DIR__.'/OfficeReportTemplates.php';
require_once __DIR__.'/OfficeReportDraftValidator.php';

/** Adapter to the existing report contract and PDF renderer; concept, never an issued report. */
final class OfficeMarketWeekReport
{
    public static function build(array $snapshot):array{
        $meta=$snapshot['metadata'];$data=$snapshot['data'];
        $serial=0;$chapters=[];
        $block=static function(string $text,string $style='normal')use(&$serial):array{
            return ['id'=>'market-block-'.(++$serial),'type'=>'text','data'=>['text'=>$text,'style'=>$style]];
        };
        $chapter=static function(string $title,array $blocks)use(&$chapters,&$serial):void{$chapters[]=['id'=>'market-chapter-'.(++$serial),'title'=>$title,'blocks'=>$blocks];};
        $reviewed=count(array_filter($data['rows'],static fn($r)=>is_array($r['assessment']??null)));
        $incomplete=count(array_filter($data['sources'],static fn($s)=>$s['status']!=='ok'||($s['scheduled']['status']??null)!=='ok'));
        $chapter('Managementsamenvatting',[
            $block('CONCEPT - geen definitieve juridische, technische of financiële vrijgave. Week eindigend '.$data['week_end'].' 08:00 Europe/Amsterdam.'),
            $block('Vastlegging '.$meta['id'].' · '.$meta['created_at'].' UTC · SHA-256 '.$meta['content_sha256']),
            $block(($data['origin']??null)==='scheduled'?'Automatisch bronconcept. AI-inhoudsanalyse nog niet uitgevoerd; alleen bronselectie en eventuele reeds onafhankelijk beoordeelde notities.':'Handmatige vastlegging van bronselectie en beoordelingen.'),
            $block(count($data['rows']).' bronkandidaten; '.$reviewed.' onafhankelijk beoordeeld. '.$incomplete.' bronnen niet volledig opgehaald of geconfigureerd. Ontbrekend bewijs is geen nulontwikkeling.'),
            $block('Controleer bronuitval, toepasselijkheid en eventuele inwerkingtreding. Geen automatische prijs-, MJOP-, calculatie- of werkbegrotingswijziging.'),
        ]);
        $items=[];$actions=[];
        foreach($data['rows'] as $row){
            $items[]=$block($row['title'],'heading');
            $items[]=$block($row['category'].' · '.$row['publisher'].' · bronrevisie '.$row['id'].' · '.$row['content_sha256']);
            $manual=($row['import_status']??null)==='manual';
            $items[]=$block($manual?'Publicatiedatum (tijd onbekend): '.substr($row['published_at'],0,10).' · handmatig geregistreerd '.$row['retrieved_at'].' UTC · operator '.$row['import_actor']:
                (($row['source_code']==='rvo'?'Bron-datering (created): ':'Publicatie UTC: ').$row['published_at']
                .($row['source_changed_at']!==null?' · wijzigingsdatum bron UTC: '.$row['source_changed_at']:'')
                .' · opgehaald '.$row['retrieved_at'].' UTC'));
            $items[]=$block('Bron: '.$row['url']);
            $a=$row['assessment']??null;
            if($a!==null){
                $items[]=$block('Onafhankelijk beoordeelde notitie '.$a['id'].': '.OfficeMarketReview::CLASSES[$a['classification']].'. '.$a['summary']);
                $items[]=$block('Praktische consequentie: '.$a['consequence']);
                if($a['official_url']!==null)$items[]=$block('Officiële referentie: '.$a['official_url']);
                $items[]=$block('Beoordeling '.$a['reviewed_at'].' UTC · auteur '.$a['author_id'].' · beoordelaar '.$a['reviewer_id'].' · bewijs '.$a['content_sha256']);
                $actions[]=$block($row['title'].': '.$a['action_text']);
            }else{
                $items[]=$block('Inhoud niet onafhankelijk beoordeeld. Geen vastgestelde juridische status, financiële of technische impact.');
                $actions[]=$block('Beoordeel oorspronkelijke bron: '.$row['title']);
            }
        }
        if(!$items)$items[]=$block('Geen relevante kandidaten vastgelegd; controleer de bronstatus.');
        $chapter('Ontwikkelingen en consequenties',$items);
        if(!$actions)$actions[]=$block('Herstel ontbrekende bronnen en beoordeel nieuwe publicaties.');
        $chapter('Aanbevolen vervolgstappen',$actions);
        $sources=[];
        foreach($data['sources'] as $source){
            $run=$source['run'];
            $sources[]=$block($source['publisher'].' · '.$source['label'].' · '.$source['status']
                .($run?' · '.$run['retrieved_at'].' UTC · '.$run['item_count'].' geldige en '.$run['invalid_count'].' ongeldige records':' · geen importbewijs')
                .($run&&$run['error_message']!==null?' · '.$run['error_message']:'')
                .(!empty($source['scheduled'])?' · geplande week '.$source['scheduled']['week_end'].' '.$source['scheduled']['status']:' · geen gepland importbewijs voor deze week')."\n".$source['documentation']);
        }
        $chapter('Bronnenstatus bij vastlegging',$sources);
        $report=['schema_version'=>1,'status'=>'draft','title'=>'Markt- & Kennismonitor · '.$data['week_end'],'report_type'=>'free','chapters'=>$chapters];
        OfficeReportDraftValidator::validate($report);return $report;
    }
}
