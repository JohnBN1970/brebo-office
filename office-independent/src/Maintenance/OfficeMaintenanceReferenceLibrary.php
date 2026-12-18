<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use DomainException;
use ZipArchive;
use Brebo\Office\Inzet\OnSiteXlsxCellReader;

require_once dirname(__DIR__).'/Inzet/OnSiteXlsxCellReader.php';

/** Private, version-labelled source catalogues; not physical assets or approved NEN calculations. */
final class OfficeMaintenanceReferenceLibrary
{
    public const FILES=['parts'=>'building-parts.xlsx','defects'=>'defects.xlsx','activities'=>'activities.xlsx'];
    private const MARKERS=['parts'=>'BuildingPartCodeLibraryItem','defects'=>'Category','activities'=>'Activity'];
    private const HEADERS=[
        'parts'=>['A'=>'Code','B'=>'Description:nl','F'=>'DefectLibraryCategoryCodes'],
        'defects'=>['A'=>'Code','B'=>'Description:nl','F'=>'Code','G'=>'Description:nl','O'=>'Severity','P'=>'Intensity','Q'=>'ExtentPercentage'],
        'activities'=>['A'=>'BuildingPartCode','B'=>'Code','C'=>'Description:nl','G'=>'Cycle','H'=>'Unit','I'=>'Rate','J'=>'VATRate'],
    ];

    /** Read fixed file names only from the existing private storage root. No web upload, paths from a request, or writes. */
    public static function load(string $storageRoot):array
    {
        $root=realpath($storageRoot);
        $dir=$root===false?false:realpath($root.'/mjop-reference');
        $public=realpath(dirname(__DIR__,2).'/public');
        $webRoot=realpath((string)($_SERVER['DOCUMENT_ROOT']??'/nonexistent'));
        if($storageRoot===''||$root===false||$dir!==$root.'/mjop-reference'||!is_dir($dir)
            ||($public!==false&&($dir===$public||str_starts_with($dir,$public.'/')))
            ||($webRoot!==false&&($dir===$webRoot||str_starts_with($dir,$webRoot.'/'))))
            throw new DomainException('Private MJOP-bronnen ontbreken.');
        $books=[];$hashes=[];
        foreach(self::FILES as $kind=>$filename){
            $file=$dir.'/'.$filename;
            if(realpath($file)!==$file||!is_file($file)||!is_readable($file)||filesize($file)>3000000)
                throw new DomainException('MJOP-bron ontbreekt of is ongeldig.');
            $hash=hash_file('sha256',$file);
            self::preflight($file);
            $result=(new OnSiteXlsxCellReader())->read($file,100,10000000);
            if(!is_string($hash)||hash_file('sha256',$file)!==$hash||array_keys($result['cells'])!==['sheet1'])
                throw new DomainException('MJOP-bron gewijzigd of onverwachte werkbladen.');
            $books[$kind]=$result['cells']['sheet1'];$hashes[$kind]=$hash;
        }
        return self::compile($books,$hashes);
    }

    private static function preflight(string $file):void
    {
        $zip=new ZipArchive();
        if($zip->open($file)!==true)throw new DomainException('Ongeldig XLSX-archief.');
        try{
            if($zip->numFiles>100)throw new DomainException('Te veel XLSX-onderdelen.');
            $total=0;$seen=[];
            for($i=0;$i<$zip->numFiles;$i++){
                $stat=$zip->statIndex($i);
                $name=(string)$stat['name'];$total+=(int)$stat['size'];
                if($total>10000000||isset($seen[$name])||str_contains($name,'..')||str_contains($name,'\\')
                    ||str_starts_with($name,'/')||preg_match('~(?:vbaProject|externalLinks|embeddings|activeX|macroSheets)~i',$name))
                    throw new DomainException('Onveilig of te groot XLSX-archief.');
                $seen[$name]=true;
                if(str_ends_with($name,'.xml')||str_ends_with($name,'.rels')){
                    $xml=$zip->getFromIndex($i);
                    if(!is_string($xml)||preg_match('~<!DOCTYPE|<!ENTITY|TargetMode\s*=\s*["\']External["\']|<(?:[A-Za-z0-9_]+:)?f(?:\s|/|>)~i',$xml))
                        throw new DomainException('Externe verwijzingen en formules zijn niet toegestaan in bronbibliotheken.');
                }
            }
        }finally{$zip->close();}
    }

    /** Explicit Hobs/My Rev sheet contract. Never convert missing data into a zero or default observation. */
    public static function compile(array $books,array $hashes):array
    {
        foreach(self::FILES as $kind=>$_){
            if(!is_array($books[$kind]??null)||!is_string($hashes[$kind]??null)||!preg_match('/^[a-f0-9]{64}$/D',$hashes[$kind]))
                throw new DomainException('Onvolledige bronbibliotheek.');
        }
        $parts=[];$defects=[];$activities=[];$categories=[];$category=null;
        foreach(self::rows($books['defects'],'defects') as $n=>$row){
            $cat=self::text($row,'A',100,false);
            if($cat!==''){
                if(isset($categories[$cat]))throw new DomainException('Dubbele gebrekencategorie.');
                $categories[$cat]=self::text($row,'B',255);$category=$cat;
            }
            $code=self::text($row,'F',100);
            if($category===null||isset($defects[$code]))throw new DomainException('Gebrek zonder categorie of dubbele code.');
            $defects[$code]=['code'=>$code,'description'=>self::text($row,'G',2000),'category'=>$category,
                'severity'=>self::ordinal($row,'O',3),'intensity'=>self::ordinal($row,'P',3),
                'extent_raw'=>self::decimal($row,'Q',false),'row'=>$n];
        }
        foreach(self::rows($books['parts'],'parts') as $n=>$row){
            $code=self::text($row,'A',100);$normal=self::normalize($code);
            if($normal===''||isset($parts[$normal]))throw new DomainException('Dubbele of ongeldige bouwdeelcode.');
            $raw=self::text($row,'F',4000,false);$refs=$raw===''?[]:json_decode($raw,true,8,JSON_THROW_ON_ERROR);
            if(!is_array($refs)||!array_is_list($refs)||count($refs)>100)throw new DomainException('Ongeldige gebrekencategoriekoppeling.');
            foreach($refs as $cat)if(!is_string($cat)||!isset($categories[$cat]))throw new DomainException('Onbekende gebrekencategorie bij bouwdeel.');
            $parts[$normal]=['code'=>$code,'description'=>self::text($row,'B',255),'categories'=>array_values(array_unique($refs)),'row'=>$n];
        }
        $matched=0;
        foreach(self::rows($books['activities'],'activities') as $n=>$row){
            $code=self::text($row,'B',100);$partCode=self::text($row,'A',100);
            $normal=self::normalize($partCode);
            if(isset($activities[$code])||$normal==='')throw new DomainException('Dubbele activiteit of ongeldige bronbouwdeelcode.');
            $linked=isset($parts[$normal])?$normal:null;
            if($linked!==null)++$matched;
            $activities[$code]=['code'=>$code,'description'=>self::text($row,'C',2000),'part_code'=>$partCode,'matched_part'=>$linked,
                'cycle'=>self::ordinal($row,'G',100),'unit'=>self::text($row,'H',30,false),
                'rate_raw'=>self::decimal($row,'I',false),'vat_code'=>self::text($row,'J',30,false),'row'=>$n];
        }
        return ['parts'=>$parts,'defects'=>$defects,'activities'=>$activities,'categories'=>$categories,'hashes'=>$hashes,
            'counts'=>['parts'=>count($parts),'defects'=>count($defects),'activities'=>count($activities),'categories'=>count($categories),
                'matched_activities'=>$matched,'unmatched_activities'=>count($activities)-$matched]];
    }

    private static function rows(array $cells,string $kind):array
    {
        if(($cells['A1']??null)!==self::MARKERS[$kind]
            ||($kind==='defects'&&($cells['F1']??null)!=='Defect'))throw new DomainException('Onverwacht bronbibliotheektype.');
        foreach(self::HEADERS[$kind] as $col=>$name)if(($cells[$col.'2']??null)!==$name)throw new DomainException('Bronkolommen komen niet overeen.');
        $rows=[];
        foreach($cells as $address=>$value){
            if(!is_string($address)||!is_string($value)||!preg_match('/^([A-Z]{1,3})([1-9][0-9]*)$/D',$address,$m)||(int)$m[2]>10002)
                throw new DomainException('Ongeldige broncel.');
            if((int)$m[2]<3||trim($value)==='')continue;
            $rows[(int)$m[2]][$m[1]]=$value;
        }
        if(!$rows)throw new DomainException('Bronbibliotheek is leeg.');
        ksort($rows,SORT_NUMERIC);return $rows;
    }

    private static function text(array $row,string $col,int $max,bool $required=true):string
    {
        $v=$row[$col]??'';
        if(!is_string($v)||strlen($v)>$max||preg_match('//u',$v)!==1||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$v)
            ||($required&&trim($v)===''))throw new DomainException('Ongeldige of ontbrekende bronwaarde in kolom '.$col.'.');
        return trim($v);
    }

    private static function ordinal(array $row,string $col,int $max):?int
    {
        $v=self::text($row,$col,10,false);
        if($v==='')return null;
        if(!preg_match('/^[1-9][0-9]*$/D',$v)||(int)$v>$max)throw new DomainException('Ongeldige broncodering.');
        return (int)$v;
    }

    private static function decimal(array $row,string $col,bool $required):?string
    {
        $v=self::text($row,$col,30,$required);
        if($v==='')return null;
        if(!preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,10})?$/D',$v))throw new DomainException('Ongeldige bronwaarde.');
        return $v;
    }

    public static function normalize(string $code):string
    {
        // Only explicit digit groups separated by dots; no prefix guesses, no numeric cast, retain leading zeros.
        return preg_match('/^[0-9]+(?:\.[0-9]+)*$/D',$code)?str_replace('.','',$code):'';
    }

    /** Project knowledge is authored explicitly. Never infer defect, material, type or prices. */
    public static function knowledgeActivities(array $library,array $element,mixed $pick):array
    {
        $classification=(string)($element['classification']??'');
        $normal=self::normalize($classification);
        $choices=[];$fields=[];
        $hash=$library['hashes']['activities'];
        foreach($library['activities'] as $row){
            if($normal===''||$row['matched_part']!==$normal||$row['cycle']===null||$row['unit']==='')continue;
            $token=$hash.'-'.$row['row'];
            $choices[]=['token'=>$token,'code'=>$row['code'],'description'=>$row['description'],
                'cycle'=>$row['cycle'],'unit'=>$row['unit']];
            if($pick!==$token)continue;
            $fields=['classification'=>$classification,'description'=>$row['description'],
                'title'=>strlen($row['description'])<=255?$row['description']:'MY REV '.$row['code'],
                'unit'=>$row['unit'],'cycle_years'=>(string)$row['cycle'],
                'source'=>'MY REV activiteit '.$row['code'].' · bouwdeel '.$row['part_code'].' · rij '.$row['row'].' · SHA-256 '.$hash];
        }
        return ['choices'=>$choices,'fields'=>$fields,'invalid'=>$pick!==''&&$fields===[]];
    }

    /** Bounded search, restricted to existing physical element and exact catalogue category. */
    public static function workspace(array $catalogue,array $dossier,string $tab,array $query):array
    {
        $kind=match($tab){'inspection'=>'parts','defects'=>'defects','measures'=>'activities',default=>throw new DomainException('Onbekende bronselectie.')};
        $read=static function(string $key,int $max)use($query):string{
            $v=$query[$key]??'';
            if(!is_string($v)||strlen($v)>$max||preg_match('//u',$v)!==1)throw new DomainException('Ongeldige bronselectie.');
            return trim($v);
        };
        $q=$read('reference_q',120);$elementId=$read('reference_element',64);$pick=$read('reference_pick',100);
        $defectId=$kind==='activities'?$read('reference_defect',64):'';
        $manual=$kind==='activities'&&$read('reference_manual',1)==='1'&&strlen($q)>=2;
        $element=null;$part=null;$allowed=[];$rows=[];
        if($kind==='parts')$allowed=array_values($catalogue['parts']);
        else{
            foreach($dossier['elements'] as $candidate)if($candidate['id']===$elementId){$element=$candidate;break;}
            if($elementId!==''&&$element===null)throw new DomainException('Kies een bouwdeel uit dit dossier.');
            if($element!==null){
                $normal=self::normalize((string)($element['classification']??''));
                $part=$catalogue['parts'][$normal]??null;
                foreach($catalogue[$kind] as $row){
                    if($kind==='defects'){
                        if($part!==null&&in_array($row['category'],$part['categories'],true))$allowed[]=$row;
                    }else{
                        $exact=$part!==null&&$row['matched_part']===$normal;
                        if($exact||$manual)$allowed[]=$row+['manual'=>!$exact];
                    }
                }
            }
        }
        if($defectId!==''){
            $found=false;
            foreach($dossier['defects']??[] as $defect)if($defect['id']===$defectId&&$defect['element_id']===$elementId){$found=true;break;}
            if(!$found||$element===null)throw new DomainException('Gebrek hoort niet bij het gekozen bouwdeel.');
        }
        $pageRaw=$read('reference_page',5);
        if($pageRaw!==''&&!preg_match('/^[1-9][0-9]{0,3}$/D',$pageRaw))throw new DomainException('Ongeldige bronpagina.');
        $page=$pageRaw===''?1:(int)$pageRaw;
        $matches=[];$selected=null;
        foreach($allowed as $row){
            if($q!==''&&stripos($row['code'].' '.$row['description'].' '.($row['part_code']??''),$q)===false)continue;
            $matches[]=$row;
            if($pick!==''&&$row['code']===$pick)$selected=$row;
        }
        if($pick!==''&&$selected===null)throw new DomainException('Bronregel past niet bij de gekozen selectie.');
        $matching=count($matches);$pages=max(1,(int)ceil($matching/40));$page=min($page,$pages);
        $rows=array_slice($matches,($page-1)*40,40);
        $draft=[];
        if($selected!==null){
            $hash=$catalogue['hashes'][$kind];
            $source=($kind==='activities'?'MY REV activiteit ':'Historische NEN 2767-2:2008 bron ').$selected['code'].' · rij '.$selected['row'].' · SHA-256 '.$hash;
            if($kind==='parts')$draft=['name'=>$selected['description'],'classification'=>$selected['code'],'remarks'=>$source.'; classificatiebron, geen conditiebeoordeling.'];
            elseif($kind==='defects')$draft=['element_id'=>$elementId,'code'=>$selected['code'],'description'=>$selected['description'],
                'severity'=>'','intensity'=>'','extent_percent'=>'','risk'=>'','notes'=>$source.'; categorie '.$selected['category']
                .'; broncoderingen ernst '.($selected['severity']??'onbekend').', intensiteit '.($selected['intensity']??'onbekend')
                .', omvang '.($selected['extent_raw']??'onbekend').'. Beoordeling afzonderlijk vaststellen.'];
            else $draft=['element_id'=>$elementId,'defect_id'=>$defectId,'description'=>$selected['description'],'unit'=>$selected['unit'],'quantity'=>'',
                'kind'=>'','cycle_years'=>$selected['cycle']??'','unit_cost_euros'=>'','vat_percent'=>'','first_year'=>'',
                'source'=>$source.'; prijspeil onbekend, bronwaarde niet automatisch overgenomen.',
                'notes'=>($selected['manual']?'Handmatige bronkeuze; geen goedgekeurde classificatiekoppeling. ':'Exacte bronbouwdeelcode. ')
                    .'Broncyclus '.($selected['cycle']??'onbekend').'; brontarief '.($selected['rate_raw']??'onbekend')
                    .'; bron-btwcode '.($selected['vat_code']?:'onbekend').'. Toets cyclus, raming, btw en planjaar.'];
        }
        return ['available'=>true,'kind'=>$kind,'counts'=>$catalogue['counts'],'q'=>$q,'element_id'=>$elementId,
            'part'=>$part,'defect_id'=>$defectId,'manual'=>$manual,'rows'=>$rows,'matching'=>$matching,'page'=>$page,'pages'=>$pages,'selected'=>$selected,'draft'=>$draft];
    }
}
