<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

use DomainException;

/** Recognized schedule rows remain proposals. No default dimensions or quantities. */
final class OfficeDocumentTakeoffParser
{
    public static function parse(string $text): array
    {
        if (strlen($text)>2000000 || !mb_check_encoding($text,'UTF-8')) throw new DomainException('De herkende tekst is te groot of ongeldig.');
        $rows=[];$header=null;$delimiter=null;$issues=[];$page=null;
        foreach (preg_split('/\r\n|\n|\r/',$text) as $index=>$line) {
            if (str_contains($line,"\f")) { $page=($page??1)+substr_count($line,"\f"); $header=null; }
            $line=trim(str_replace("\f",'',$line));
            if ($line==='') continue;
            $isHeader=false;
            foreach (["\t",';','|',','] as $candidate) {
                $cells=self::cells($line,$candidate);$map=[];$seen=[];$ambiguous=false;
                foreach ($cells as $column=>$value) {
                    $field=self::header($value);
                    if ($field===null) continue;
                    $kind=str_starts_with($field,'width_')?'width':(str_starts_with($field,'height_')?'height':$field);
                    if (isset($seen[$kind])) $ambiguous=true;
                    $seen[$kind]=true;$map[$field]=$column;
                }
                if (!isset($map['position'],$map['quantity'])) continue;
                $isHeader=true;
                if ($ambiguous) {
                    $issues[]='Bronregel '.($index+1).': meerdere kolommen voor dezelfde hoeveelheid of maat. Kies een ondubbelzinnige tabel; er is niets uit dit tabeldeel overgenomen.';
                    $header=null;$delimiter=null;
                } else { $header=$map;$delimiter=$candidate; }
                break;
            }
            if ($isHeader||$header===null) continue;
            $cells=self::cells($line,(string)$delimiter);
            if (count($cells)<2 || preg_match('/^[|:\-\s]+$/D',$line)) continue;
            $position=trim((string)($cells[$header['position']]??''));
            if (self::header($position)==='position') continue;
            if ($position==='' || mb_strlen($position)>100) { $issues[]='Bronregel '.($index+1).': positie of merk ontbreekt.';continue; }
            $row=['position'=>$position,'description'=>trim((string)($cells[$header['description']??-1]??'')),
                'quantity'=>trim((string)($cells[$header['quantity']]??'')),'width_m'=>'','height_m'=>'',
                'classification'=>'','source_row'=>$index+1,'source_page'=>$page,'source_fragment'=>mb_substr($line,0,2000),'issues'=>[]];
            foreach (['width','height'] as $dimension) {
                foreach (['m','cm','mm','unknown'] as $unit) if (isset($header[$dimension.'_'.$unit])) {
                    $raw=trim((string)($cells[$header[$dimension.'_'.$unit]]??''));
                    try { $row[$dimension.'_m']=self::dimension($raw,$unit); }
                    catch (DomainException $error) { $row['issues'][]=$error->getMessage(); }
                    break;
                }
            }
            if (isset($header['page'])) {
                $raw=trim((string)($cells[$header['page']]??''));
                if (preg_match('/^[1-9][0-9]{0,4}$/D',$raw)) $row['source_page']=(int)$raw;
                elseif ($raw!=='') $row['issues'][]='Controleer de bronpagina.';
            }
            try { $row['quantity']=self::number($row['quantity'],4,true); }
            catch (DomainException) { $row['issues'][]='Vul het gecontroleerde aantal in; een ontbrekend aantal is onbekend.'; }
            if ($row['width_m']==='' || $row['height_m']==='') $row['issues'][]='Maatvoering is onvolledig; oppervlakte en omtrek blijven onbekend.';
            $row['description']=$row['description']!==''?$row['description']:$position;
            $rows[]=$row;
            if (count($rows)>40) throw new DomainException('Deze bron bevat meer dan 40 posities. Selecteer een kleinere documentselectie voor beoordeling.');
        }
        if ($rows===[]) $issues[]='Geen tabel met expliciete kolommen Merk/Positie en Aantal herkend. Controleer het document; er zijn geen hoeveelheden ingevuld.';
        return ['rows'=>$rows,'issues'=>array_values(array_unique($issues)),'method'=>'office_schedule_columns_v1'];
    }

    private static function cells(string $line,string $delimiter): array
    {
        if ($delimiter==='|') return array_map('trim',explode('|',trim($line,'| ')));
        return array_map('trim',str_getcsv($line,$delimiter,'"',''));
    }

    private static function header(string $input): ?string
    {
        $name=mb_strtolower(trim($input));$name=preg_replace('/[\s_()\[\].\/\-]+/u','',$name);
        return match($name) {
            'merk','positie','position','positionref','merkpositie','code','kozijnmerk'=>'position',
            'aantal','quantity','qty','aantalst','aantalstuks'=>'quantity',
            'omschrijving','description','elementomschrijving'=>'description',
            'breedtem','widthm'=>'width_m','breedtecm','widthcm'=>'width_cm','breedtemm','widthmm'=>'width_mm',
            'hoogtem','heightm'=>'height_m','hoogtecm','heightcm'=>'height_cm','hoogtemm','heightmm'=>'height_mm',
            'breedte','width'=>'width_unknown','hoogte','height'=>'height_unknown',
            'pagina','page','sourcepage'=>'page',default=>null,
        };
    }

    public static function number(string $value,int $scale=4,bool $zero=false): string
    {
        $value=trim($value);
        if (!preg_match('/^[0-9]{1,6}(?:[.,][0-9]{1,'.$scale.'})?$/D',$value)) throw new DomainException('Gebruik een expliciet decimaal getal zonder duizendtalscheiding.');
        $value=str_replace(',','.',$value);
        if (bccomp($value,'0',$scale)<($zero?0:1)) throw new DomainException('De maat moet groter zijn dan nul.');
        return bcadd($value,'0',$scale);
    }

    private static function dimension(string $raw,string $unit): string
    {
        if ($raw==='') return '';
        if (preg_match('/^(.+?)\s*(mm|cm|m)$/iD',$raw,$match)) {
            if ($unit!=='unknown' && $unit!==strtolower($match[2])) throw new DomainException('Maat en kolom gebruiken verschillende eenheden.');
            $raw=trim($match[1]);$unit=strtolower($match[2]);
        }
        if ($unit==='unknown') throw new DomainException('De eenheid van de maat ontbreekt. Vul de gecontroleerde maat in meters in.');
        $value=self::number($raw,4);
        return bcdiv($value,match($unit){'mm'=>'1000','cm'=>'100',default=>'1'},8);
    }

    /** A human-reviewed quantity and dimensions; area/perimeter use exact intermediate values. */
    public static function review(array $input): array
    {
        foreach (['position','description','quantity','width_m','height_m','classification'] as $key)
            if (!is_string($input[$key]??null)) throw new DomainException('De positie is onvolledig verzonden.');
        $position=trim($input['position']);$description=trim($input['description']);
        if ($position===''||strlen($position)>100||$description===''||strlen($description)>255
            ||!preg_match('/^[0-9]{2}$/D',$input['classification'])) throw new DomainException('Vul merk, omschrijving en een geldige bouwdeelcode in.');
        $quantity=self::number($input['quantity'],4,true);
        $width=trim($input['width_m'])===''?null:self::number($input['width_m'],8);
        $height=trim($input['height_m'])===''?null:self::number($input['height_m'],8);
        $area=$width!==null&&$height!==null?bcmul(bcmul($width,$height,16),$quantity,8):null;
        $perimeter=$width!==null&&$height!==null?bcmul(bcmul(bcadd($width,$height,8),'2',8),$quantity,8):null;
        return ['position'=>$position,'description'=>$description,'quantity'=>$quantity,'unit'=>'st','width_m'=>$width,'height_m'=>$height,
            'area_m2'=>$area,'perimeter_m'=>$perimeter,'classification'=>$input['classification']];
    }
}
