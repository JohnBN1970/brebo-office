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
        return ['unit'=>'mm','envelope'=>$envelope,'positions'=>$positions];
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
