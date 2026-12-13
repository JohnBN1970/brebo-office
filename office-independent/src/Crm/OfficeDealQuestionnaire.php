<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

use DomainException;

/** Service-dependent Deal questions; no internal credit/risk data in customer projection. */
final class OfficeDealQuestionnaire
{
    private const ANSWERS=['unknown'=>'Nog onbekend','yes'=>'Ja','no'=>'Nee','na'=>'Niet van toepassing'];
    private const TECHNICAL=['montage','kozijnen','glas','onderhoud'];
    private const SITE=['montage','kozijnen','glas','onderhoud','inspectie','mjop'];

    /** Public question text is explicitly authored; no arbitrary internal labels or values exported. */
    private const DOCUMENTS=[
        'drawings'=>'Beschikt u over tekeningen?',
        'spec'=>'Is er een bestek beschikbaar?',
        'workdesc'=>'Is er een werkomschrijving beschikbaar?',
        'photos'=>'Beschikt u over foto’s van de situatie?',
        'otherdocs'=>'Zijn er andere relevante stukken?',
        'window_schedule'=>'Is er een kozijn- of elementenstaat?',
        'reports'=>'Zijn er bestaande inspectie-, advies- of onderzoeksrapporten?',
        'mjop_existing'=>'Is er een bestaand MJOP beschikbaar?',
        'energy_docs'=>'Zijn er energielabels of energieadviezen beschikbaar?',
        'depreciation'=>'Is er afschrijvings- of reserveringsbeleid beschikbaar?',
        'tender'=>'Zijn er aanbestedingsstukken of aannemersoffertes?',
        'project_plan'=>'Is er een projectplanning of projectplan?',
    ];
    private const TEXTS=[
        'mjop_horizon'=>'Welke planhorizon wenst u (aantal jaren)?',
        'mjop_goal'=>'Wat is het doel van het MJOP?',
        'mjop_subsidy'=>'Wilt u relevante subsidies laten onderzoeken?',
        'materials_detail'=>'Welke materiaal-, glas- of uitvoeringsspecificaties zijn van belang?',
        'site_conditions'=>'Welke montage- of uitvoeringsomstandigheden zijn bekend?',
        'inspection_goal'=>'Wat wilt u laten onderzoeken of beoordelen?',
        'management_role'=>'Welke begeleiding, directievoering of toezicht wenst u?',
        'management_roles'=>'Hoe zijn de taken en verantwoordelijkheden verdeeld?',
    ];

    /** @return array<string,array{label:string,type:string,options?:array<string,string>,reference?:string}> */
    public static function fields(array $categories,array $data=[]): array
    {
        if ($categories===[]) return [];
        $out=[];
        $doc=static function(string $key) use (&$out):void {
            $out['q_'.$key]=['label'=>self::DOCUMENTS[$key],'type'=>'choice','options'=>self::ANSWERS,'reference'=>'q_'.$key.'_ref'];
        };
        $choice=static function(string $key,string $label,array $options=self::ANSWERS) use (&$out):void {
            $out['q_'.$key]=['label'=>$label,'type'=>'choice','options'=>$options];
        };
        $text=static function(string $key) use (&$out):void {
            $out['q_'.$key]=['label'=>self::TEXTS[$key],'type'=>'text'];
        };
        $doc('workdesc');$doc('otherdocs');
        if (array_intersect($categories,self::SITE)!==[]) {
            $doc('drawings');$doc('photos');
            $choice('survey','Is een opname op locatie nodig?');
        }
        if (array_intersect($categories,self::TECHNICAL)!==[]) {
            $doc('spec');
            $choice('measurements','Is betrouwbare maatvoering beschikbaar?');
            $text('materials_detail');$text('site_conditions');
        }
        if (in_array('kozijnen',$categories,true)||in_array('glas',$categories,true)) $doc('window_schedule');
        if (array_intersect($categories,['inspectie','advies','mjop','projectmanagement'])!==[]) $doc('reports');
        if (array_intersect($categories,['inspectie','advies'])!==[]) $text('inspection_goal');
        if (in_array('mjop',$categories,true)) {
            $doc('mjop_existing');
            $choice('mjop_depth','Hoe gedetailleerd wilt u het MJOP laten uitwerken?',[
                'unknown'=>'Nog afstemmen','global'=>'Globale inventarisatie / raming','element'=>'Per bouwdeel',
                'detailed'=>'Gedetailleerd: gebreken, maatregelen en onderbouwing','other'=>'Anders, toelichten bij scope',
            ]);
            $text('mjop_horizon');$text('mjop_goal');
            $choice('mjop_sustainability','Wilt u duurzaamheidsmaatregelen laten onderzoeken en opnemen?');
            $doc('depreciation');
            if (($data['q_mjop_sustainability']??'')==='yes') {
                $doc('energy_docs');$text('mjop_subsidy');
            }
        }
        if (in_array('projectmanagement',$categories,true)) {
            $doc('spec');$doc('tender');$doc('project_plan');$text('management_role');$text('management_roles');
        }
        return $out;
    }

    /** Validate all known answer types independently of visibility, then restrict writes to active questions. */
    public static function validate(array $categories,array $data,array $changes): void
    {
        // Existing visible answers may be saved while a controlling answer hides them.
        $fields=array_replace(self::fields($categories,$data),self::fields($categories,array_replace($data,$changes)));
        foreach ($changes as $key=>$value) {
            if (!str_starts_with($key,'q_')) continue;
            $field=$fields[$key]??null;
            if ($field!==null) {
                if ($field['type']==='choice'&&!isset($field['options'][$value])) throw new DomainException('Ongeldig antwoord');
                if (strlen($value)>2000) throw new DomainException('Antwoord te lang');
                continue;
            }
            $ref=false;
            foreach ($fields as $definition) if (($definition['reference']??null)===$key) {$ref=true;break;}
            if (!$ref||strlen($value)>2000) throw new DomainException('Vraag of bronverwijzing niet van toepassing');
        }
    }

    private static function present(array $data,string $key): bool
    {
        return is_string($data[$key]??null)&&trim($data[$key])!=='';
    }

    public static function surveyRequired(array $categories,array $data): bool
    {
        return (array_intersect($categories,self::SITE)!==[]&&($data['q_survey']??'')==='yes')
            || (array_intersect($categories,self::TECHNICAL)!==[]&&(
                ($data['q_drawings']??'')==='no'||($data['q_measurements']??'')==='no'
            ));
    }

    /** Derived actions, references are declarations only, never automatic release. */
    public static function actions(array $categories,array $data): array
    {
        $actions=[];
        if ($categories===[]) return ['service'=>'Kies eerst de bestaande Deal-categorieën.'];
        foreach (self::fields($categories,$data) as $key=>$field) {
            $value=$data[$key]??'';
            if ($value===''||$value==='unknown') $actions[$key]=$field['label'];
            elseif ($value==='yes'&&isset($field['reference'])&&!self::present($data,$field['reference'])) $actions[$key]='Bestand toevoegen of koppelen: '.$field['label'];
        }
        if (self::surveyRequired($categories,$data)) $actions['survey_required']='Verplichte opname: plan en controleer CL-204/Measure-bewijs voordat de technische scope wordt vrijgegeven.';
        if (($data['q_photos']??'')==='no'&&isset(self::fields($categories,$data)['q_photos'])) $actions['photos']='Foto’s opvragen of tijdens opname maken.';
        return $actions;
    }

    /** Customer projection contains question IDs, fixed wording and options only. Never returns private data or refs. */
    public static function customerQuestions(array $categories,array $data): array
    {
        $out=[];
        foreach (self::fields($categories,$data) as $key=>$field) {
            $value=$data[$key]??'';
            if ($value!==''&&$value!=='unknown'&&!($value==='yes'&&isset($field['reference'])&&!self::present($data,$field['reference']))) continue;
            $out[$key]=['label'=>$field['label'],'type'=>$field['type'],'options'=>$field['options']??[],'file_requested'=>isset($field['reference'])];
        }
        return $out;
    }

    public static function render(array $categories,array $data,bool $editable): string
    {
        $h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<fieldset><legend>Dienstgerichte vragen en bewijsstukken</legend>';
        if ($categories===[]) return $html.'<p>Kies en bewaar eerst de Deal-categorieën.</p></fieldset>';
        $html.='<p>Ja: voeg het bestand via de bestaande documentroute toe en noteer de bron. Nee: ga verder; benodigde opname blijft zichtbaar. Een verwijzing is nog geen gecontroleerd bewijs.</p>';
        foreach (self::fields($categories,$data) as $key=>$field) {
            $value=is_string($data[$key]??null)?$data[$key]:'';
            $html.='<label>'.$h($field['label']);
            if ($editable&&$field['type']==='choice') {
                $html.='<select name="intake['.$h($key).']">';
                foreach ($field['options'] as $code=>$label) $html.='<option value="'.$h($code).'"'.(($value===''?'unknown':$value)===$code?' selected':'').'>'.$h($label).'</option>';
                $html.='</select>';
            } elseif ($editable) $html.='<textarea name="intake['.$h($key).']" maxlength="2000" rows="2">'.$h($value).'</textarea>';
            else $html.='<span>'.$h($field['options'][$value]??($value===''?'Nog niet ingevuld':$value)).'</span>';
            $html.='</label>';
            if (isset($field['reference'])&&($value==='yes'||self::present($data,$field['reference']))) {
                $ref=$field['reference'];$refValue=$data[$ref]??'';
                $html.='<label>Dossier- of bronverwijzing'.($editable?'<input name="intake['.$h($ref).']" maxlength="2000" value="'.$h($refValue).'">':'<span>'.$h($refValue).'</span>').'</label>';
            }
        }
        $html.='<p>Na opslaan worden de vervolgvragen en acties opnieuw bepaald.</p><h4>Openstaande acties</h4>';
        $actions=self::actions($categories,$data);
        if ($actions===[]) $html.='<p>Geen open vragen volgens de huidige antwoorden. Dit is geen vrijgave.</p>';
        else { $html.='<ul>';foreach ($actions as $action) $html.='<li>'.$h($action).'</li>';$html.='</ul>'; }
        return $html.'</fieldset>';
    }
}
