<?php
declare(strict_types=1);
namespace Brebo\Office\Buildings;

use PDO;
use DomainException;
use InvalidArgumentException;

final class OfficeBuildingDwellingRepository
{
    public function __construct(private readonly PDO $db) {}

    public function listing(int $operatorId, int $buildingId): array
    {
        $q=$this->db->prepare("SELECT d.id,d.dwelling_code,d.house_number,d.floor_label,d.housing_type_id,d.active,h.name AS housing_type_name".($this->bagReady()?",d.bag_vbo_id,d.bag_street,d.bag_postal_code,d.bag_city,d.bag_area_m2,d.entrance_label":"")."
            FROM office_building_dwellings d JOIN office_buildings b ON b.id=d.building_id
            JOIN office_building_register_grants g ON g.building_id=b.id
            JOIN office_operator_accounts a ON a.id=g.operator_id AND a.active=1
            LEFT JOIN office_housing_types h ON h.id=d.housing_type_id AND h.building_id=b.id
            WHERE b.id=? AND b.active=1 AND g.operator_id=? ORDER BY d.dwelling_code,d.id");
        $q->execute([$buildingId,$operatorId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Existing grants and account lock are shared with manual and CSV writers. */
    private function lockBuilding(int $operatorId,int $buildingId): void {
        $q=$this->db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1 FOR UPDATE');
        $q->execute([$operatorId]);if (!$q->fetchColumn()) throw new DomainException('Geen schrijfrecht.');
        $q=$this->db->prepare('SELECT b.id FROM office_buildings b JOIN office_building_register_grants g ON g.building_id=b.id WHERE b.id=? AND b.active=1 AND g.operator_id=? FOR UPDATE');
        $q->execute([$buildingId,$operatorId]);if (!$q->fetchColumn()) throw new DomainException('Geen gebouwtoegang.');
    }

    public function bagReady(): bool {
        if (getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_TEST_BUILDING_DWELLING_BAG_SCHEMA_VERIFIED')!=='enabled') return false;
        try {
            $this->db->query('SELECT bag_vbo_id,bag_address_id,bag_street,bag_postal_code,bag_city,bag_area_m2,bag_use,bag_pand_ids,bag_verified_at,entrance_label FROM office_building_dwellings LIMIT 0');
            $q=$this->db->query("SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_building_dwellings' AND NON_UNIQUE=0 GROUP BY INDEX_NAME HAVING COUNT(*)=1 AND SUM(COLUMN_NAME IN ('bag_vbo_id','bag_address_id') AND SUB_PART IS NULL)=1");
            $unique=$q->fetchAll(PDO::FETCH_COLUMN);
            return in_array('uq_dwelling_bag_vbo',$unique,true)&&in_array('uq_dwelling_bag_address',$unique,true);
        }
        catch (\Throwable) {return false;}
    }

    /** Called only with server-fetched official rows. Duplicate BAG IDs and uncertain manual matches are not overwritten. */
    public function importBag(int $operatorId,int $buildingId,array $rows): array {
        if (!$this->bagReady()||!$rows||count($rows)>1000) throw new DomainException('BAG-opslag nog niet beschikbaar of selectie ongeldig.');
        $this->db->beginTransaction();
        try {
            $this->lockBuilding($operatorId,$buildingId);
            $byBag=$this->db->prepare('SELECT id FROM office_building_dwellings WHERE bag_vbo_id=? OR bag_address_id=? LIMIT 1 FOR UPDATE');
            $manual=$this->db->prepare("SELECT id FROM office_building_dwellings WHERE building_id=? AND bag_vbo_id IS NULL AND (REPLACE(REPLACE(UPPER(house_number),' ',''),'-','')=REPLACE(REPLACE(UPPER(?),' ',''),'-','') OR dwelling_code=?) LIMIT 1 FOR UPDATE");
            $insert=$this->db->prepare('INSERT INTO office_building_dwellings (building_id,dwelling_code,house_number,bag_vbo_id,bag_address_id,bag_street,bag_postal_code,bag_city,bag_area_m2,bag_use,bag_pand_ids,bag_verified_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP)');
            $added=0;$skipped=0;
            foreach ($rows as $row) {
                $id=$row['id'];$code='BAG-'.$id;
                $byBag->execute([$id,$row['address_id']]);if ($byBag->fetchColumn()!==false) {$skipped++;continue;}
                $manual->execute([$buildingId,$row['number'],$code]);if ($manual->fetchColumn()!==false) {$skipped++;continue;}
                $insert->execute([$buildingId,$code,$row['number'],$id,$row['address_id'],$row['street'],$row['postal'],$row['city'],$row['area'],$row['use'],json_encode($row['pands'],JSON_THROW_ON_ERROR)]);
                $added++;
            }
            $this->db->commit();return ['added'=>$added,'skipped'=>$skipped];
        } catch (\Throwable $e) {if ($this->db->inTransaction()) $this->db->rollBack();throw $e;}
    }

    /** Apply a reviewed classification to selected active dwellings, atomically and revision protected. */
    public function classify(int $operatorId,int $buildingId,array $selected,array $input): int {
        if (!$selected||count($selected)>1000) throw new InvalidArgumentException('Selecteer woningen.');
        $floor=self::field($input,'floor_label',80,false);
        $entrance=self::field($input,'entrance_label',80,false);
        $type=$input['housing_type_id']??'';
        $typeId=$type===''?null:filter_var($type,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($typeId===false||($floor===''&&$entrance===''&&$typeId===null)||($entrance!==''&&!$this->bagReady())) throw new InvalidArgumentException('Ongeldige groepsindeling.');
        $this->db->beginTransaction();
        try {
            $this->lockBuilding($operatorId,$buildingId);
            if ($typeId!==null) {
                $q=$this->db->prepare('SELECT id FROM office_housing_types WHERE id=? AND building_id=? FOR UPDATE');
                $q->execute([$typeId,$buildingId]);if (!$q->fetchColumn()) throw new DomainException('Woningtype hoort niet bij gebouw.');
            }
            $bag=$this->bagReady();
            $q=$this->db->prepare('SELECT id,dwelling_code,house_number,floor_label,housing_type_id,active'.($bag?',entrance_label':'').' FROM office_building_dwellings WHERE id=? AND building_id=? FOR UPDATE');
            $sets=[];$values=[];
            if ($floor!=='') {$sets[]='floor_label=?';$values[]=$floor;}
            if ($typeId!==null) {$sets[]='housing_type_id=?';$values[]=$typeId;}
            if ($entrance!=='') {$sets[]='entrance_label=?';$values[]=$entrance;}
            $update=$this->db->prepare('UPDATE office_building_dwellings SET '.implode(',',$sets).' WHERE id=? AND building_id=?');
            $seen=[];
            foreach ($selected as $item) {
                if (!is_string($item)||!preg_match('/^([1-9][0-9]{0,18}):([a-f0-9]{64})$/D',$item,$m)||isset($seen[$m[1]])) throw new InvalidArgumentException('Ongeldige woningselectie.');
                $seen[$m[1]]=true;$q->execute([$m[1],$buildingId]);$row=$q->fetch(PDO::FETCH_ASSOC);
                if (!$row||!(int)$row['active']||!hash_equals(self::classificationRevision($row),$m[2])) throw new DomainException('Woning gewijzigd of niet toegankelijk; vernieuw de pagina.');
                $update->execute([...$values,$m[1],$buildingId]);
            }
            $this->db->commit();return count($seen);
        } catch (\Throwable $e) {if ($this->db->inTransaction()) $this->db->rollBack();throw $e;}
    }

    public static function classificationRevision(array $row): string {
        return hash('sha256',self::revision($row).'|'.json_encode($row['entrance_label']??null,JSON_THROW_ON_ERROR));
    }

    public function create(int $operatorId,int $buildingId,array $input): int
    {
        $code=self::field($input,'dwelling_code',100,true);
        $number=self::field($input,'house_number',40,true);
        $floor=self::field($input,'floor_label',80,false);
        $raw=$input['housing_type_id']??'';
        $type=$raw===''||$raw===null?null:filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($type===false) throw new InvalidArgumentException('Ongeldig woningtype.');
        $this->db->beginTransaction();
        try {
            $q=$this->db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1 FOR UPDATE');
            $q->execute([$operatorId]);
            if (!$q->fetchColumn()) throw new DomainException('Geen schrijfrecht.');
            $q=$this->db->prepare('SELECT b.id FROM office_buildings b JOIN office_building_register_grants g ON g.building_id=b.id WHERE b.id=? AND b.active=1 AND g.operator_id=? FOR UPDATE');
            $q->execute([$buildingId,$operatorId]);
            if (!$q->fetchColumn()) throw new DomainException('Geen gebouwtoegang.');
            if ($type!==null) {
                $q=$this->db->prepare('SELECT id FROM office_housing_types WHERE id=? AND building_id=? FOR UPDATE');
                $q->execute([$type,$buildingId]);
                if (!$q->fetchColumn()) throw new DomainException('Woningtype hoort niet bij gebouw.');
            }
            $q=$this->db->prepare('INSERT INTO office_building_dwellings (building_id,housing_type_id,dwelling_code,house_number,floor_label) VALUES (?,?,?,?,?)');
            $q->execute([$buildingId,$type,$code,$number,$floor===''?null:$floor]);
            $id=(int)$this->db->lastInsertId();
            $this->db->commit();
            return $id;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public function importCsv(int $operatorId,int $buildingId,string $csv): int
    {
        if (strlen($csv)>250000 || !preg_match('//u',$csv)) throw new InvalidArgumentException('Ongeldig CSV-bestand.');
        $stream=fopen('php://memory','r+');
        fwrite($stream,preg_replace('/^\xEF\xBB\xBF/','',$csv));
        rewind($stream);
        $header=fgetcsv($stream,0,';','"','');
        if ($header!==['woningcode','huisnummer','verdieping','woningtype']) {fclose($stream);throw new InvalidArgumentException('Ongeldige CSV-kolommen.');}
        $rows=[];
        while (($row=fgetcsv($stream,0,';','"',''))!==false) {
            if ($row===[null]) continue;
            if (count($row)!==4 || count($rows)>=1000) {fclose($stream);throw new InvalidArgumentException('Ongeldige rij of meer dan 1000 woningen.');}
            $rows[]=$row;
        }
        fclose($stream);
        if (!$rows) throw new InvalidArgumentException('Geen woningen.');
        $this->db->beginTransaction();
        try {
            $q=$this->db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1 FOR UPDATE');
            $q->execute([$operatorId]);
            if (!$q->fetchColumn()) throw new DomainException('Geen schrijfrecht.');
            $q=$this->db->prepare('SELECT b.id FROM office_buildings b JOIN office_building_register_grants g ON g.building_id=b.id WHERE b.id=? AND b.active=1 AND g.operator_id=? FOR UPDATE');
            $q->execute([$buildingId,$operatorId]);
            if (!$q->fetchColumn()) throw new DomainException('Geen gebouwtoegang.');
            $typeQuery=$this->db->prepare('SELECT id FROM office_housing_types WHERE building_id=? AND code=? FOR UPDATE');
            $insert=$this->db->prepare('INSERT INTO office_building_dwellings (building_id,housing_type_id,dwelling_code,house_number,floor_label) VALUES (?,?,?,?,?)');
            foreach ($rows as $row) {
                $code=self::field(['v'=>$row[0]],'v',100,true);
                $number=self::field(['v'=>$row[1]],'v',40,true);
                $floor=self::field(['v'=>$row[2]],'v',80,false);
                $typeCode=self::field(['v'=>$row[3]],'v',100,false);
                $type=null;
                if ($typeCode!=='') {
                    $typeQuery->execute([$buildingId,$typeCode]);
                    $type=$typeQuery->fetchColumn();
                    if ($type===false) throw new DomainException('Onbekend woningtype.');
                }
                $insert->execute([$buildingId,$type,$code,$number,$floor===''?null:$floor]);
            }
            $this->db->commit();
            return count($rows);
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public function update(int $operatorId,int $buildingId,int $dwellingId,array $input,string $revision): void
    {
        $code=self::field($input,'dwelling_code',100,true);
        $number=self::field($input,'house_number',40,true);
        $floor=self::field($input,'floor_label',80,false);
        $raw=$input['housing_type_id']??'';
        $type=$raw===''||$raw===null?null:filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($type===false) throw new InvalidArgumentException('Ongeldig woningtype.');
        $this->db->beginTransaction();
        try {
            $q=$this->db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1 FOR UPDATE');
            $q->execute([$operatorId]);
            if (!$q->fetchColumn()) throw new DomainException('Geen schrijfrecht.');
            $q=$this->db->prepare('SELECT b.id FROM office_buildings b JOIN office_building_register_grants g ON g.building_id=b.id WHERE b.id=? AND b.active=1 AND g.operator_id=? FOR UPDATE');
            $q->execute([$buildingId,$operatorId]);
            if (!$q->fetchColumn()) throw new DomainException('Geen gebouwtoegang.');
            $q=$this->db->prepare('SELECT id,dwelling_code,house_number,floor_label,housing_type_id,active'.($this->bagReady()?',bag_vbo_id':'').' FROM office_building_dwellings WHERE id=? AND building_id=? FOR UPDATE');
            $q->execute([$dwellingId,$buildingId]);
            $old=$q->fetch(PDO::FETCH_ASSOC);
            if (!$old || !hash_equals(self::revision($old),$revision)) throw new DomainException('Woning gewijzigd of niet toegankelijk.');
            if ((!empty($old['bag_vbo_id'])||preg_match('/^BAG-[0-9]{16}$/D',(string)$old['dwelling_code'])) && ($code!==(string)$old['dwelling_code']||$number!==(string)$old['house_number'])) throw new DomainException('Officiele BAG-identiteit en huisnummer mogen niet handmatig worden gewijzigd.');
            if ($type!==null) {
                $q=$this->db->prepare('SELECT id FROM office_housing_types WHERE id=? AND building_id=? FOR UPDATE');
                $q->execute([$type,$buildingId]);
                if (!$q->fetchColumn()) throw new DomainException('Woningtype hoort niet bij gebouw.');
            }
            $q=$this->db->prepare('UPDATE office_building_dwellings SET dwelling_code=?,house_number=?,floor_label=?,housing_type_id=? WHERE id=? AND building_id=?');
            $q->execute([$code,$number,$floor===''?null:$floor,$type,$dwellingId,$buildingId]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public static function revision(array $row): string
    {
        $values=[];
        foreach (['id','dwelling_code','house_number','floor_label','housing_type_id','active'] as $key) $values[]=$row[$key]===null?null:(string)$row[$key];
        return hash('sha256',json_encode($values,JSON_THROW_ON_ERROR));
    }

    private static function field(array $input,string $key,int $max,bool $required): string
    {
        $v=$input[$key]??'';
        if (!is_string($v)||strlen(trim($v))>$max||($required&&trim($v)==='')) throw new InvalidArgumentException('Ongeldig veld: '.$key);
        return trim($v);
    }
}
