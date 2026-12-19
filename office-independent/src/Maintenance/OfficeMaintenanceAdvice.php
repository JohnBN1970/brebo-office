<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use DomainException;

require_once __DIR__.'/OfficeMaintenanceInput.php';

/** Read-only, deterministic proposal from an explicitly selected approved knowledge revision.
 * No generated prices, condition scores, invented service lives or automatic dossier mutation.
 */
final class OfficeMaintenanceAdvice
{
    public const PRICE_KINDS = ['estimate'=>'Onderhoudsraming','cost'=>'Kostprijs','offer'=>'Offerteprijs','actual'=>'Werkelijk gerealiseerde kosten'];

    /** A deliberately small versioned contract, not an official norm or a second catalogue. */
    public static function rule(array $source): ?array
    {
        try {$r=json_decode((string)($source['content']??''),true,16,JSON_THROW_ON_ERROR);}
        catch (\JsonException $e) {return null;}
        if (!is_array($r)||($r['schema']??null)!=='mjop_advice_v1') return null;
        $text=static fn(mixed $v,int $max):bool=>is_string($v)&&trim($v)!==''&&strlen($v)<=$max;
        foreach(['classification'=>100,'material'=>180,'description'=>2000,'unit'=>30] as $key=>$max) {
            if (!$text($r[$key]??null,$max)) throw new DomainException('Onderhoudsregel bevat ongeldige tekstvelden.');
        }
        if (!array_key_exists('defect_code',$r)||($r['defect_code']!==null&&!$text($r['defect_code'],100))
            || !in_array($r['kind']??null,['herstel','vervanging','preventief','verbetering'],true)
            || !is_int($r['cycle_years']??null)||$r['cycle_years']<0||$r['cycle_years']>100
            || !in_array($r['cycle_basis']??null,['maintenance','installation'],true)
            || !is_bool($r['building_year_fallback']??null)) throw new DomainException('Onderhoudsregel bevat ongeldige toepassings- of cyclusgegevens.');
        if ($r['defect_code']===null && $r['kind']==='herstel') throw new DomainException('Herstelregel vereist een gebrekcode.');
        if ($r['cycle_years']===0 && $r['defect_code']===null) throw new DomainException('Een eenmalige regel vereist een gebrekcode.');
        $price=$r['unit_cost_cents']??null;$priceYear=$r['price_year']??null;
        if (($price===null)!==($priceYear===null)
            || ($price!==null&&(!is_int($price)||$price<=0||$price>OfficeMaintenanceInput::MAX_CENTS
                ||!is_int($priceYear)||$priceYear<1900||$priceYear>2260))) throw new DomainException('Ongeldige bronraming of prijspeil.');
        if (array_key_exists('price_kind',$r) && ($price===null || !is_string($r['price_kind']) || !array_key_exists($r['price_kind'],self::PRICE_KINDS))) {
            throw new DomainException('Ongeldige herkomstsoort van de bronprijs.');
        }
        $r['unit_cost_cents']=$price;$r['price_year']=$priceYear;
        return $r;
    }

    public static function target(array $dossier,string $edit): array
    {
        if (!preg_match('/^(new-measure|new-measure-for-defect):([a-zA-Z0-9_-]{1,64})$/D',$edit,$m)) {
            throw new DomainException('Open een nieuwe maatregel vanuit de inspectiematrix.');
        }
        $elements=array_column($dossier['elements'],null,'id');
        $defects=array_column($dossier['defects'],null,'id');
        $defect=$m[1]==='new-measure-for-defect'?($defects[$m[2]]??null):null;
        if ($m[1]==='new-measure-for-defect' && $defect===null) throw new DomainException('Gebrek niet gevonden.');
        $element=$elements[$defect['element_id']??$m[2]]??null;
        if ($element===null) throw new DomainException('Bouwdeel niet gevonden.');
        return [$element,$defect];
    }

    private static function matches(array $element,?array $defect,array $r): bool
    {
        return ($element['classification']??'')===$r['classification']
            && ($defect===null ? $r['defect_code']===null
                : (($defect['code']??'')!=='' && $defect['code']===$r['defect_code']));
    }

    /** Catalogue summaries never contain raw content or amounts. */
    public static function suggestion(array $target,array $source): ?array
    {
        try { $rule=self::rule($source); }
        catch (DomainException $e) { return null; }
        if ($rule===null || !self::matches($target[0],$target[1],$rule)) return null;
        return array_intersect_key($rule,array_flip(['description','material','kind','cycle_years','unit','price_year','price_kind']));
    }

    /** The caller supplies only the server-validated selected source and current building dossier. */
    public static function preview(array $dossier,array $source,string $edit,array $query,int $currentYear): array
    {
        [$element,$defect]=self::target($dossier,$edit);
        $r=self::rule($source);
        if ($r===null) return ['available'=>false,'message'=>'Deze bron bevat geen gestructureerde onderhoudsregel. Raadpleeg de tekst handmatig.'];
        if (!self::matches($element,$defect,$r)) {
            return ['available'=>false,'message'=>'Classificatie of gebrekcode komt niet overeen met de gekozen onderhoudsregel.'];
        }
        $result=['available'=>true,'calculated'=>false,'description'=>$r['description'],'material'=>$r['material'],
            'kind'=>$r['kind'],'cycle_years'=>$r['cycle_years'],'cycle_basis'=>$r['cycle_basis'],
            'building_year_fallback'=>$r['building_year_fallback'],'unit'=>$r['unit'],
            'element_name'=>$element['name'],'condition'=>($element['condition_verified']??false)?$element['condition_score']:null,
            'risk'=>$defect['risk']??null,'technical_latest'=>$defect['latest_year']??null,
            'reference_year'=>null,'reference_basis'=>'','recommended_year'=>null,'cycle_due'=>null,
            'unit_cost_cents'=>null,'price_year'=>$r['price_year'],'price_kind'=>$r['price_kind']??null,'warnings'=>[],
            'source'=>['id'=>$source['id'],'revision'=>$source['revision'],'sha256'=>$source['sha256'],'reference'=>$source['source']]];
        if (($query['advice_preview']??null)!=='1') return $result;
        if (($query['advice_material_confirm']??null)!=='1') throw new DomainException('Bevestig eerst materiaal en toepasselijkheid van de bron.');
        $basis=$query['advice_basis']??'';$year=$query['advice_year']??'';
        if (!is_string($basis)||!is_string($year)) throw new DomainException('Ongeldige onderhoudshistorie.');
        if ($year!=='') {
            if (!preg_match('/^[0-9]{4}$/D',$year)||(int)$year<1900||(int)$year>$currentYear
                || ($basis!==$r['cycle_basis'] && !($basis==='building'&&$r['building_year_fallback']))) {
                throw new DomainException('Kies een passend, bekend referentiejaar.');
            }
            $result['reference_year']=(int)$year;$result['reference_basis']=$basis;
            if ($basis==='building') $result['warnings'][]='Bouwjaar is uitsluitend een expliciete terugval; controleer of het bouwdeel niet later is vervangen.';
        } elseif ($basis!=='') throw new DomainException('Vul het gekozen referentiejaar in.');
        $due=$r['cycle_years']>0 && $result['reference_year']!==null?$result['reference_year']+$r['cycle_years']:null;
        $result['cycle_due']=$due;$latest=$result['technical_latest'];
        $candidates=array_values(array_filter([$due,$latest],static fn($n)=>$n!==null));
        if ($result['risk']==='critical') {
            $candidates[]=$currentYear;
            $result['warnings'][]='Kritiek risico: direct deskundig beoordelen en zo nodig veiligstellen; wacht niet op het planjaar.';
        } elseif ($result['risk']==='high') $result['warnings'][]='Hoog risico: beoordeel of uitvoering eerder noodzakelijk is.';
        if ($candidates!==[]) {
            $result['recommended_year']=min($candidates);
            if ($result['recommended_year']<$currentYear) $result['warnings'][]='Termijn verstreken: achterstand, direct beoordelen.';
            if ($result['recommended_year']<$dossier['settings']['start_year']) $result['warnings'][]='Advies ligt vóór de planhorizon; stel startjaar of achterstand bewust vast.';
            if ($result['recommended_year']>2260) {$result['recommended_year']=null;$result['warnings'][]='Advies valt buiten het toegestane jaarbereik.';}
            elseif ($result['recommended_year']>=$dossier['settings']['start_year']+$dossier['settings']['horizon']) $result['warnings'][]='Advies ligt buiten de huidige planhorizon.';
        } else $result['warnings'][]='Geen bekend onderhoudsjaar of technische uiterste termijn: geen planjaar afgeleid.';
        if ($r['cycle_years']>0&&$result['reference_year']===null) $result['warnings'][]='Onderhoudscyclus niet doorgerekend wegens ontbrekend referentiejaar.';
        if ($result['condition']===null) $result['warnings'][]='Conditie is niet bevestigd; geen normscore afgeleid.';
        $priceKind=$r['price_kind']??null;
        if ($priceKind!==null) $result['warnings'][]='Herkomstsoort bronprijs: '.self::PRICE_KINDS[$priceKind].'.';
        if ($priceKind===null && $r['unit_cost_cents']!==null) {
            $result['warnings'][]='Oude bronprijs heeft geen herkomstclassificatie en wordt daarom niet als onderhoudsraming overgenomen.';
        } elseif ($priceKind!==null && $priceKind!=='estimate') {
            $result['warnings'][]='Historische prijs is bewijsmateriaal, geen vrijgegeven onderhoudsraming. Bepaal de raming afzonderlijk.';
        } elseif ($priceKind==='estimate' && $r['unit_cost_cents']!==null && $r['price_year']===$dossier['settings']['price_year']) {
            $result['unit_cost_cents']=$r['unit_cost_cents'];
        } else $result['warnings'][]='Geen passende bronraming op het dossierprijspeil; bepaal de raming afzonderlijk.';
        $result['warnings'][]='Hoeveelheid, btw, factoren en definitieve maatregel blijven te bevestigen in het bestaande formulier.';
        $result['calculated']=true;
        return $result;
    }

    /** Only an already validated, explicitly calculated proposal can fill a new draft.
     * Unknown quantities, tax, prices and years are deliberately empty, never fabricated.
     * This is display data for the existing editor, not a save operation.
     */
    public static function draftFields(array $advice,int $startYear,int $currentYear): array
    {
        if (($advice['available']??false)!==true || ($advice['calculated']??false)!==true)
            throw new DomainException('Bereken eerst een geldig conceptadvies.');
        $s=$advice['source'];
        $trace='Kennisbron '.$s['id'].' · revisie '.$s['revision'].' · SHA-256 '.$s['sha256'];
        $year=$advice['recommended_year'];
        $price=$advice['unit_cost_cents'];
        $notes=$trace."\nBron: ".$s['reference']."\nMateriaal: ".$advice['material']
            ."\nReferentiejaar: ".($advice['reference_year']??'onbekend')." (".$advice['reference_basis'].")"
            ."\nGeadviseerd jaar: ".($year??'onbekend')."\n".implode("\n",$advice['warnings']);
        return [
            'description'=>$advice['description'],'kind'=>$advice['kind'],'unit'=>$advice['unit'],
            'quantity'=>'','vat_percent'=>'','cycle_years'=>$advice['cycle_years'],
            'unit_cost_euros'=>$price===null?'':intdiv($price,100).'.'.str_pad((string)($price%100),2,'0',STR_PAD_LEFT),
            'first_year'=>$year!==null&&$year>=max($startYear,$currentYear)?$year:'',
            'latest_year'=>$advice['technical_latest']??'',
            'source'=>$price===null?'':$trace.' · prijspeil '.$advice['price_year'],
            'notes'=>mb_substr($notes,0,4000,'UTF-8'),
        ];
    }
}
