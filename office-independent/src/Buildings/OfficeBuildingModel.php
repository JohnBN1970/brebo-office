<?php
declare(strict_types=1);
namespace Brebo\Office\Buildings;

use DomainException;
use PDO;
use Throwable;

require_once dirname(__DIR__).'/Project/OfficeBuildingElementRepository.php';
use Brebo\Office\Project\OfficeBuildingElementRepository;

/** A concept spatial projection of existing elements. Never updates quantities or GPS. */
final class OfficeBuildingModel
{
    public const MIGRATION = 'building-model-revisions-v1';
    public function __construct(private readonly PDO $db) {}

    public static function schemaSql(): string
    {
        $sql=file_get_contents(dirname(__DIR__,2).'/schema/office-building-model.sql');
        if (!is_string($sql)) throw new DomainException('Modelschema ontbreekt.');
        return $sql;
    }

    public static function schemaReady(PDO $db, bool $registered=true): bool
    {
        try {
            $columns=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_building_model_revisions' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
            if ($columns!==['building_id','revision','operator_id','model_json','created_at']) return false;
            $primary=$db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_building_model_revisions' AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
            if ($primary!==['building_id','revision']) return false;
            $engine=$db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_building_model_revisions'")->fetchColumn();
            if ($engine!=='InnoDB') return false;
            $fk=$db->query("SELECT COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_building_model_revisions' AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY COLUMN_NAME")->fetchAll(PDO::FETCH_NUM);
            if ($fk!==[['building_id','office_buildings','id'],['operator_id','office_operator_accounts','id']]) return false;
            if (!$registered) return true;
            $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
            $q->execute([self::MIGRATION]);$checksum=$q->fetchColumn();
            return is_string($checksum)&&hash_equals(hash('sha256',self::schemaSql()),$checksum);
        } catch(Throwable) {return false;}
    }

    public function canAccess(int $actor,int $building,bool $manage=false,bool $lock=false): bool
    {
        if ($actor<1||$building<1) return false;
        $permission=$manage?"m.permission='manage'":"m.permission IN ('read','manage')";
        $suffix=$lock&&$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$this->db->prepare("SELECT b.id FROM office_buildings b JOIN office_project_buildings pb ON pb.building_id=b.id
            JOIN office_project_memberships m ON m.project_id=pb.project_id
            JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
            WHERE b.id=? AND b.active=1 AND m.operator_id=? AND ".$permission.' LIMIT 1'.$suffix);
        $q->execute([$building,$actor]);
        return $q->fetchColumn()!==false;
    }

    public function elements(int $building): array
    {
        $out=[];
        foreach ((new OfficeBuildingElementRepository($this->db))->forBuilding($building) as $row) {
            $out[(int)$row['id']]=['id'=>(int)$row['id'],'revision'=>(int)$row['revision'],
                'code'=>(string)$row['element_code'],'description'=>(string)$row['description'],
                'quantity'=>(string)$row['quantity'],'unit'=>(string)$row['unit']];
        }
        return $out;
    }

    public static function blank(): array {return ['unit'=>'mm','envelope'=>null,'positions'=>[]];}

    private static function millimetres(mixed $v,bool $positive=false): int
    {
        if (!is_int($v)||$v<($positive?1:0)||$v>10000000) throw new DomainException('Ongeldige maat in millimeters.');
        return $v;
    }

    private static function measure(mixed $value): ?array
    {
        if ($value===null) return null;
        if (!is_array($value)||!array_is_list($value)||count($value)>6) throw new DomainException('Ongeldige Measure-observaties.');
        $allowed=['opening.width.top','opening.width.middle','opening.width.bottom','opening.height.left','opening.height.middle','opening.height.right'];
        $seen=[];$result=[];
        foreach ($value as $v) {
            if (!is_array($v)||!is_string($v['key']??null)||!in_array($v['key'],$allowed,true)||isset($seen[$v['key']])
                ||($v['provenance']??null)!=='measured'
                ||!is_string($v['method']??null)||!in_array($v['method'],['manual','manual_tape','manual_laser'],true)
                ||!is_array($v['value']??null)||($v['value']['unit']??null)!=='mm') throw new DomainException('Ongeldige Measure-bron.');
            $amount=$v['value']['value']??null;
            if ((!is_int($amount)&&!is_float($amount))||!is_finite((float)$amount)||$amount<=0||$amount>10000000) throw new DomainException('Ongeldige Measure-maat.');
            $quality=[];
            foreach (['confidence'=>1,'uncertaintyMm'=>10000000] as $k=>$max) {
                $n=$v[$k]??null;
                if ($n!==null&&((!is_int($n)&&!is_float($n))||!is_finite((float)$n)||$n<0||$n>$max)) throw new DomainException('Ongeldige meetkwaliteit.');
                $quality[$k]=$n;
            }
            $seen[$v['key']]=true;
            $result[]=['key'=>$v['key'],'provenance'=>$v['provenance'],'method'=>$v['method'],'value'=>['value'=>$amount,'unit'=>'mm']]+$quality;
        }
        if (!isset($seen['opening.width.middle'],$seen['opening.height.middle'])) throw new DomainException('Middenbreedte en middenhoogte ontbreken.');
        return $result;
    }

    private static function envelopeView(mixed $raw): array
    {
        if (!is_array($raw)) throw new DomainException('Ongeldige bron voor de gebouwmaat.');
        $face=$raw['face']??null;$label=$raw['source_label']??null;$w=$raw['image_width_px']??null;$h=$raw['image_height_px']??null;
        $axis=$raw['reference_axis']??null;$known=$raw['reference_mm']??null;
        if (!in_array($face,['front','back','left','right'],true)||!is_string($label)||trim($label)===''||strlen($label)>160
            ||!is_int($w)||!is_int($h)||$w<40||$h<40||$w>750000||$h>750000||$w*$h>30000000
            ||!in_array($axis,['horizontal','vertical'],true)) throw new DomainException('Ongeldige bron voor de gebouwmaat.');
        $known=self::millimetres($known,true);
        $points=[];
        foreach(['reference','bounds'] as $key) {
            $p=$raw[$key]??null;
            if (!is_array($p)||!array_is_list($p)||count($p)!==4) throw new DomainException('Ongeldige beeldmarkering.');
            foreach($p as $i=>$v) if (!is_int($v)||$v<0||$v>($i%2?$h:$w)) throw new DomainException('Ongeldige beeldmarkering.');
            $points[$key]=$p;
        }
        [$x1,$y1,$x2,$y2]=$points['bounds'];$span=$x2-$x1;$height=$y2-$y1;
        [$x1,$y1,$x2,$y2]=$points['reference'];$dx=abs($x2-$x1);$dy=abs($y2-$y1);
        $length=$axis==='horizontal'?$dx:$dy;$deviation=$axis==='horizontal'?$dy:$dx;
        if ($span<20||$height<20||$length<20||$length*10<($axis==='horizontal'?$span:$height)||$deviation>max(2,round($length*0.02)))
            throw new DomainException('Markeer de volledige gevel en een voldoende lange rechte maatlijn.');
        $spanMm=self::millimetres((int)round($known*$span/$length),true);
        $heightMm=self::millimetres((int)round($known*$height/$length),true);
        return ['evidence'=>['face'=>$face,'source_label'=>$label,'image_width_px'=>$w,'image_height_px'=>$h,'reference_axis'=>$axis,'reference_mm'=>$known]+$points,
            'span'=>$spanMm,'height'=>$heightMm];
    }

    private static function envelopeSource(mixed $source,array $envelope): array
    {
        if (!is_array($source)||($source['method']??null)!=='orthogonal_image_reference') throw new DomainException('Ongeldige bron van de omhulling.');
        $a=self::envelopeView($source['width_view']??null);$b=self::envelopeView($source['depth_view']??null);
        if (!in_array($a['evidence']['face'],['front','back'],true)||!in_array($b['evidence']['face'],['left','right'],true))
            throw new DomainException('Gebruik één voor- of achtergevel en één zijgevel.');
        if (abs($a['height']-$b['height'])>max(50,round(min($a['height'],$b['height'])*0.02))) throw new DomainException('Afgeleide hoogten verschillen te veel.');
        if ($envelope!==['width'=>$a['span'],'depth'=>$b['span'],'height'=>(int)round(($a['height']+$b['height'])/2)])
            throw new DomainException('Gebouwmaten komen niet overeen met beeldbronnen.');
        return ['method'=>'orthogonal_image_reference','width_view'=>$a['evidence'],'depth_view'=>$b['evidence']];
    }

    /** Only concept geometry. No product, measurement or approval state is accepted here. */
    private static function glassPanes(mixed $raw,array $positions,array $envelope): array
    {
        if (!is_array($raw)||!array_is_list($raw)||count($raw)>300) throw new DomainException('Ongeldige glasvakken.');
        $parents=[];$seen=[];$result=[];
        foreach($positions as $p){$parents[$p['position']]=$p;$seen[strtolower($p['position'])]=true;}
        foreach($raw as $pane){
            if (!is_array($pane)||!is_string($pane['code']??null)||!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$pane['code'])
                ||isset($seen[strtolower($pane['code'])])||!is_string($pane['parent']??null)||!isset($parents[$pane['parent']]))
                throw new DomainException('Unieke glasvakcode en gekoppelde bouwdeelpositie vereist.');
            $parent=$parents[$pane['parent']];$face=$pane['face']??null;
            $touches=match($face){
                'front'=>$parent['y']===0,'back'=>$parent['y']+$parent['depth']===$envelope['depth'],
                'left'=>$parent['x']===0,'right'=>$parent['x']+$parent['width']===$envelope['width'],
                default=>false
            };
            $values=[];
            foreach(['u','v','width','height'] as $k)$values[$k]=self::millimetres($pane[$k]??null,in_array($k,['width','height'],true));
            $span=in_array($face,['left','right'],true)?$parent['depth']:$parent['width'];
            if(!$touches||$values['u']+$values['width']>$span||$values['v']+$values['height']>$parent['height'])
                throw new DomainException('Glasvak moet binnen gekozen buitenvlak van het gekoppelde bouwdeel liggen.');
            foreach($result as $q)if($q['parent']===$pane['parent']&&($q['face']!==$face||
                ($values['u']<$q['u']+$q['width']&&$values['u']+$values['width']>$q['u']&&$values['v']<$q['v']+$q['height']&&$values['v']+$values['height']>$q['v'])))
                throw new DomainException('Glasvakken binnen hetzelfde kozijn moeten op één gevel liggen en mogen niet overlappen.');
            $seen[strtolower($pane['code'])]=true;
            $result[]=['code'=>$pane['code'],'parent'=>$pane['parent'],'face'=>$face]+$values;
        }
        return $result;
    }

    public static function normalize(array $input,array $elements): array
    {
        if (($input['unit']??null)!=='mm'||!is_array($input['envelope']??null)||!is_array($input['positions']??null)||!array_is_list($input['positions'])||count($input['positions'])>500)
            throw new DomainException('Ongeldig conceptmodel.');
        $envelope=[];
        foreach(['width','depth','height'] as $k) $envelope[$k]=self::millimetres($input['envelope'][$k]??null,true);
        $seen=[];$positions=[];
        foreach ($input['positions'] as $p) {
            if (!is_array($p)||!is_string($p['position']??null)||!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$p['position'])) throw new DomainException('Ongeldige positiecode.');
            $key=strtolower($p['position']);
            if (isset($seen[$key])) throw new DomainException('Dubbele positiecode.');
            $seen[$key]=true;
            $id=$p['element_id']??null;$rev=$p['element_revision']??null;
            if (!is_int($id)||!isset($elements[$id])||!is_int($rev)||$rev!==$elements[$id]['revision']) throw new DomainException('Bouwdeel ontbreekt of de bronrevisie is gewijzigd.');
            $geometry=[];
            foreach (['x','y','z','width','depth','height'] as $k) $geometry[$k]=self::millimetres($p[$k]??null,in_array($k,['width','depth','height'],true));
            foreach (['x'=>'width','y'=>'depth','z'=>'height'] as $origin=>$size) {
                if ($geometry[$origin]+$geometry[$size]>$envelope[$size]) throw new DomainException('Bouwdeel valt buiten de gebouwomhulling.');
            }
            $source=$p['placement_source']??'manual';
            $sourceLabel=$p['source_label']??'';
            if (!in_array($source,['manual','drawing_trace','image_proposal'],true)||!is_string($sourceLabel)||strlen($sourceLabel)>160||($source!=='manual'&&trim($sourceLabel)==='')) throw new DomainException('Bronverwijzing ontbreekt of is ongeldig.');
            $reference=[];
            if (array_key_exists('source_face',$p)) {
                if (!in_array($p['source_face'],['front','back','left','right'],true)||trim($sourceLabel)==='') throw new DomainException('Ongeldige brongevel.');
                $reference=['source_face'=>$p['source_face']];
            }
            $positions[]=['position'=>$p['position'],'element_id'=>$id,'element_revision'=>$rev]+$geometry+['measure'=>self::measure($p['measure']??null),'placement_source'=>$source,'source_label'=>$sourceLabel]+$reference;
        }
        $source=array_key_exists('envelope_source',$input)?['envelope_source'=>self::envelopeSource($input['envelope_source'],$envelope)]:[];
        $panes=array_key_exists('glass_panes',$input)?['glass_panes'=>self::glassPanes($input['glass_panes'],$positions,$envelope)]:[];
        return ['unit'=>'mm','envelope'=>$envelope,'positions'=>$positions]+$source+$panes;
    }

    public function latest(int $building,bool $lock=false): array
    {
        $suffix=$lock&&$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$this->db->prepare('SELECT revision,model_json FROM office_building_model_revisions WHERE building_id=? ORDER BY revision DESC LIMIT 1'.$suffix);
        $q->execute([$building]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return ['revision'=>0,'model'=>self::blank()];
        return ['revision'=>(int)$row['revision'],'model'=>json_decode($row['model_json'],true,16,JSON_THROW_ON_ERROR)];
    }

    public function save(int $actor,int $building,int $expected,string $json): int
    {
        if ($expected<0||strlen($json)>1000000||!self::schemaReady($this->db)) throw new DomainException('Modelopslag is niet beschikbaar.');
        $input=json_decode($json,true,16,JSON_THROW_ON_ERROR);
        if (!is_array($input)) throw new DomainException('Ongeldig model.');
        $this->db->beginTransaction();
        try {
            $suffix=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$this->db->prepare('SELECT id FROM office_buildings WHERE id=? AND active=1'.$suffix);
            $q->execute([$building]);
            if ($q->fetchColumn()===false||!$this->canAccess($actor,$building,true,true)) throw new DomainException('Geen beheerrecht.');
            $old=$this->latest($building,true);
            if ($old['revision']!==$expected) throw new DomainException('Model is elders gewijzigd; herlaad de pagina.');
            // Lock current source rows before binding the snapshot to their revisions.
            $q=$this->db->prepare('SELECT id FROM office_building_elements WHERE building_id=?'.$suffix);
            $q->execute([$building]);$q->fetchAll(PDO::FETCH_COLUMN);
            $model=self::normalize($input,$this->elements($building));
            $revision=$expected+1;
            $q=$this->db->prepare('INSERT INTO office_building_model_revisions (building_id,revision,operator_id,model_json) VALUES (?,?,?,?)');
            $q->execute([$building,$revision,$actor,json_encode($model,JSON_THROW_ON_ERROR)]);
            $this->db->commit();return $revision;
        } catch(Throwable $e) {if ($this->db->inTransaction()) $this->db->rollBack(); throw $e;}
    }
}
