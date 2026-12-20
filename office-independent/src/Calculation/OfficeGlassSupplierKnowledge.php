<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

/** Versioned, reference-only supplier knowledge. Not a current price calculator. */
final class OfficeGlassSupplierKnowledge
{
    public const SUPPLIER='Vandaglas';
    public const REVISION='vandaglas-2024-03-reference-v1';
    public const TITLE='Vandaglas – glasmodellen en leveranciersvoorwaarden (historische bron)';
    public const SOURCE='Vandaglas | overzicht modellen SHA256 3be85a77e72655a4ee4d3d7ac2535ddb0345c114d86ce5a31b04b5a8c93a59d0 | services/emballage maart 2024 SHA256 2f69e1ab9a8e148ecfe8748f2cc33ee32b908996c03e9c06ecc6d3f7cdf94288 | '.self::REVISION;

    /** Supplier model numbers with dimension labels, not geometric formulas. */
    public static function models():array
    {
        $groups=[
            40=>[1,2,3,4],
            80=>[5,6,7,8,9,10,11,12,13,14,15,16,17,18,20,33,34,37,38,40,41,42,43,44,45,46],
            100=>[19,21,22,23],120=>[47,49],150=>[29,59],
            160=>[25,26,27,28,48,50,51,55],200=>[53,54],
        ];
        $dimensions=[
            1=>'L H H1',2=>'L H H1',3=>'L L1 H H1',4=>'L L1 H H1',
            5=>'L L1 L2 H',6=>'L L1 L2 H',7=>'L L1 L2 H H1',8=>'L L1 L2 H H1',
            9=>'L L1 L2 H H1 H2',10=>'L L1 L2 H H1 H2',11=>'L L1 H H1',12=>'L L1 H H1',
            13=>'L L1 H H1',14=>'L L1 H H1',15=>'L L1 H H1',16=>'L L1 H H1',
            17=>'L L1 H H1',18=>'L L1 H H1',19=>'L L1 H H1',20=>'L H',
            21=>'L1 L2 H H1',22=>'L1 L2 H H1',23=>'L1 L2 L3 L4 H1 H2 H3',
            25=>'L H R',26=>'L H R',27=>'L H H1 R',28=>'L H H1 R',29=>'R',
            33=>'L H',34=>'L H',37=>'L L1 H',38=>'L L1 H',40=>'L L1 H H1 H2',
            41=>'L L1 L2 H',42=>'L L1 L2 H H2',43=>'L L1 H',44=>'L L1 L2',
            45=>'L L1 L2 H',46=>'L L1 L2 H',47=>'L L1 L2 H H1',
            48=>'L L1 L2 H H1 H2',49=>'L1 L2 H H1',50=>'L H',51=>'L R',
            53=>'L H',54=>'L1 L2 H1 H2',55=>'L H R R1 R2 R3',59=>'L H',
        ];
        $models=[];
        foreach($groups as $percent=>$codes)foreach($codes as $code){
            $models[$code]=['code'=>$code,'dimensions_mm'=>explode(' ',$dimensions[$code]),'historical_surcharge_percent'=>$percent,
                'source_page'=>$code<=25?1:2,'technical_approval_required'=>true,'quote_if_any_side_gt_mm'=>1500,
                'conflicting_source'=>$percent===200,'auto_price'=>false];
            if($code===20)$models[$code]['source_angle_degrees']=60;
            if(in_array($code,[19,21,22,23,25,26],true))$models[$code]['repeated_labels_check_drawing']=true;
        }
        ksort($models);return $models;
    }

    /** Amounts and units transcribed from the March 2024 reference; no current effective-date claim. */
    public static function terms():array
    {
        return [
            ['minimum_insulated','Minimale berekening isolatieruit','0.65','m²/ruit','Per isolatieruit; geen fysieke oppervlaktecorrectie'],
            ['minimum_single','Minimale berekening enkel/speciale glassoorten','0.50','m²/ruit','Float, figuur, verzilverd, lak, gelaagd, gehard'],
            ['fire_glass','Brandwerend glas',null,'offerte','Op aanvraag'],
            ['small_order','Kleine order','25.00','EUR/order','Orderwaarde < EUR 50'],
            ['insurance','Transportverzekering','1.5','%/order','Standaard op orderwaarde; afwijking bevestigen'],
            ['route_delivery','Routeauto','45.00','EUR/adres','Order < 15 m²; franco vanaf EUR 250 excl. btw; loshulp bij 25–50 kg, kraan boven 50 kg'],
            ['rack_delivery','Levering op bok','80.00','EUR/adres','Order > 15 m² en < 25 m²; op routedag; adres bereikbaar voor trekker-oplegger'],
            ['delivery_boundary','Order precies 15 m²',null,'offerte','Bron noemt alleen < en > 15 m²'],
            ['calloff','Boklevering op afroep','95.00','EUR/bok','Aanvullend transport mogelijk'],
            ['storage_first','Opslag eerste week','55.00','EUR/eerste week','Eenheidsbasis eerste week bevestigen'],
            ['storage_later','Opslag volgende weken','10.00','EUR/bok/week','Na eerste week'],
            ['truck','Bakwagen vereist','200.00','EUR/adres','Door klant bij opdracht aangeven'],
            ['failed_unload','Vergeefse lospoging','95.00','EUR/adres','Onbereikbaarheid of benodigde loshulp ontbreekt'],
            ['delivery_time','Specifieke bezorgtijd','95.00','EUR/bok','Op aanvraag'],
            ['long_rack','Langlader','85.00','EUR/bok','Hoogte < 2055 mm, lengte ≥ 2550 mm'],
            ['mega_rack','Megabok','95.00','EUR/megabok','2055 < hoogte < 2680 mm; tabel lengte ≥ 2055 mm, schema lengte > 2055 mm; grens bevestigen'],
            ['standard_rack','Standaard bok',null,'n.v.t.','Hoogte < 2055 mm, lengte < 2550 mm; geen specifiek tarief vermeld'],
            ['inloader','Inloader',null,'offerte/adres','Hoogte ≥ 2680 mm, lengte ≥ 2080 mm'],
            ['rack_boundary','Overige bokmaatgrenzen',null,'offerte','Niet eenduidig ingedeelde afmetingen toetsen bij leverancier'],
            ['rack_rental','Bokkenhuur','4.50','EUR/bok/kalenderdag','Na dag 28; stopt op dag leegmelding'],
            ['container_rental','10-ft containerhuur','10.00','EUR/container/kalenderdag','Vanaf dag één'],
            ['container_shortfall','Container onderbelading','2.00','EUR/ontbrekende m²','Minimale belading 85 m²'],
            ['wrap','Folie','45.00','EUR/bok','Optioneel'],
            ['failed_pickup_rack','Vergeefse ophaalpoging bok','95.00','EUR/eerste bok','Extra bok EUR 20'],
            ['failed_pickup_rack_extra','Extra bok vergeefse ophaalpoging','20.00','EUR/bok','Na eerste bok'],
            ['failed_pickup_container','Vergeefse ophaalpoging container','275.00','EUR/container','Ook per extra container'],
            ['lost_rack','Vervanging verloren (mega)bok','730.00','EUR/bok','Na 180 kalenderdagen of eerder bij vermissing; eventuele creditering minus kosten'],
            ['lost_container','Vervanging verloren container','3650.00','EUR/container','Na 180 kalenderdagen of eerder bij vermissing'],
            ['rush','Spoed','50','%/ruit','Minimaal EUR 30 per ruit; op aanvraag'],
            ['template','Aangeleverde mal','150.00','EUR/mal','Bij zijde > 1500 mm offerte'],
            ['template_glass','Modelglas volgens mal','150','%/ruit','Bij zijde > 1500 mm offerte'],
            ['drawing_glass','Modelglas volgens tekening','40–160','%/ruit','Modelbijlage noemt ook 200% voor 53/54: tegenstrijdigheid; bij zijde > 1500 mm offerte'],
            ['cancel','Annulering',null,'order','Voorwaarden en productie-/reserveringsstatus bevestigen'],
            ['old_glass','Oud glas',null,'n.v.t.','Niet afvoeren door chauffeur; vestigingsrecycling volgens voorwaarden'],
            ['edi','EDI',null,'order','Elektronische bestelling of digitaal bestelformulier; geen tarief vermeld'],
        ];
    }

    public static function content():string
    {
        return json_encode(['contract'=>'office-glass-supplier-reference-v1','revision'=>self::REVISION,
            'supplier'=>self::SUPPLIER,'source_reference'=>self::SOURCE,'status'=>'historical_review_only',
            'currency'=>'EUR','tax'=>'excl_btw','auto_price'=>false,
            'notes'=>['Modelbijlage is niet gedateerd; dienstenblad maart 2024. Tarieven en uitzonderingen opnieuw opvragen.',
                'Modelnummers en maatlabels zijn geen geometrische formules. Technisch bevestigde werkelijke ruitoppervlakte én ordermaten vereist.',
                'Minimum factureerbaar oppervlak per ruit is niet hetzelfde als werkelijk oppervlak of montagebasis.',
                'Toeslagen per order/adres/bok/week nooit per glaspositie herhalen. Geen automatische stapeling.',
                '200% voor modellen 53/54 conflicteert met 40–160% op dienstenblad.'],
            'models'=>array_values(self::models()),'terms'=>self::terms()],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
    }

    public static function token(string $session,string $secret,string $project):string
    {
        return hash_hmac('sha256','glass-supplier-reference:'.self::REVISION.':'.$session.':'.$project,$secret);
    }

    /** Reference render shared by the accessible project knowledge and glass workbench. */
    public static function render():string
    {
        $h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<details><summary>Vandaglas – 48 glasmodellen en leveranciersvoorwaarden</summary><p><strong>Historische kennisbron, geen actuele prijslijst.</strong> Maatlabels in mm; modeloppervlakte en maatvoering moeten technisch worden bevestigd. Voorwaarden uit maart 2024. Alle toeslagen exclusief btw; geen automatische verrekening.</p>';
        $html.='<table><thead><tr><th>Model</th><th>Maatlabels (mm)</th><th>Historische toeslag per ruit</th></tr></thead><tbody>';
        foreach(self::models() as $m)$html.='<tr><td>'.$h($m['code']).'</td><td>'.$h(implode(', ',$m['dimensions_mm'])).'</td><td>'.$h($m['historical_surcharge_percent']).'%'.($m['conflicting_source']?' (tegenstrijdige bron; offerte vereist)':'').'</td></tr>';
        $html.='</tbody></table><p>Modellen met een zijde boven 1500 mm: altijd offerte. Technische tekening vereist; niet afleiden uit omhullende rechthoek.</p><table><thead><tr><th>Voorwaarde</th><th>Historische waarde</th><th>Eenheid</th><th>Afspraak</th></tr></thead><tbody>';
        foreach(self::terms() as $t)$html.='<tr><td>'.$h($t[1]).'</td><td>'.$h($t[2]??'Bevestigen').'</td><td>'.$h($t[3]).'</td><td>'.$h($t[4]).'</td></tr>';
        return $html.'</tbody></table><p>Bronrevisie: '.$h(self::REVISION).'.</p></details>';
    }

    public static function appliesTo(string $supplier):bool
    {
        return in_array(mb_strtolower(trim($supplier)),['vandaglas','vandaglas bv','vandaglas b.v.'],true);
    }
}
