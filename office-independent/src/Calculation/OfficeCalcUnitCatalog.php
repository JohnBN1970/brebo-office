<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;
use PDO;

require_once dirname(__DIR__).'/Approval/OfficeTestSiteAdministratorAccess.php';

/** One central Calc choice list. Standard factors are immutable; custom codes
 * have revisioned labels and availability, never an inferred physical factor. */
final class OfficeCalcUnitCatalog
{
    private const STANDARD=[
        'st'=>'Stuk','m¹'=>'Meter','m²'=>'Vierkante meter','m³'=>'Kubieke meter',
        'mm'=>'Millimeter','cm'=>'Centimeter','kg'=>'Kilogram','ton'=>'Ton','liter'=>'Liter',
        'uur'=>'Uur','dag'=>'Dag','week'=>'Week','post'=>'Post','set'=>'Set','woning'=>'Woning',
        'pakket'=>'Pakket','verpakking'=>'Verpakking','rit'=>'Rit','maand'=>'Maand','jaar'=>'Jaar',
        'rol'=>'Rol','doos'=>'Doos','zak'=>'Zak','plaat'=>'Plaat','pallet'=>'Pallet',
    ];
    private const ALIASES=['m'=>'m¹','m1'=>'m¹','m2'=>'m²','m3'=>'m³','t'=>'ton','l'=>'liter',
        'stuk'=>'st','stuks'=>'st','pcs'=>'st'];
    private const PHYSICAL=[
        'mm'=>['length','1'],'cm'=>['length','10'],'m¹'=>['length','1000'],
        'kg'=>['mass','1'],'ton'=>['mass','1000'],
        'liter'=>['volume','1'],'m³'=>['volume','1000'],'m²'=>['area','1'],
    ];
    public function __construct(private readonly PDO $db){}
    public static function available():bool
    {
        return getenv('OFFICE_BASE_PATH')==='/office-test'
            &&getenv('OFFICE_CALC_UNIT_CATALOG_SCHEMA_VERIFIED')==='enabled';
    }
    public static function standard():array{return self::STANDARD;}
    public static function physical(string $unit):?array{return self::PHYSICAL[self::ALIASES[$unit]??$unit]??null;}
    public static function builtIn(string $code):bool{return isset(self::STANDARD[$code])||isset(self::ALIASES[$code]);}
    public function canManage(string $actor):bool
    {
        return self::available()&&(new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($this->db))->isAuthorized($actor,true);
    }
    public static function code(string $value):string
    {
        $code=trim($value);
        if(!preg_match('/^[a-z][a-z0-9_-]{0,31}$/D',$code)||self::builtIn($code))
            throw new DomainException('Gebruik een unieke bedrijfseigen eenheidscode (kleine letters, cijfers, - of _); standaardeenheden zijn beschermd.');
        return $code;
    }
    private static function decode(array $row):array
    {
        $code=self::code((string)$row['unit_code']);$revision=(int)$row['revision'];
        $label=(string)$row['label'];$reason=(string)$row['reason'];
        if($revision<1||$label===''||mb_strlen($label)>100||$reason===''||mb_strlen($reason)>255
            ||!in_array((string)$row['active'],['0','1'],true))
            throw new DomainException('Ongeldige opgeslagen bedrijfseenheid.');
        return ['code'=>$code,'revision'=>$revision,'label'=>$label,'active'=>(string)$row['active']==='1',
            'reason'=>$reason,'actor'=>(string)$row['created_by'],'created_at'=>(string)$row['created_at']];
    }
    public function latest():array
    {
        if(!self::available())return [];
        $q=$this->db->query('SELECT u.* FROM office_calc_unit_revisions u JOIN
            (SELECT unit_code,MAX(revision) AS revision FROM office_calc_unit_revisions GROUP BY unit_code) m
            ON m.unit_code=u.unit_code AND m.revision=u.revision ORDER BY u.unit_code LIMIT 1001');
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>1000)throw new DomainException('Te veel bedrijfseenheden voor de keuzeoverzichten.');
        $result=[];foreach($rows as $row){$item=self::decode($row);$result[$item['code']]=$item;}
        return $result;
    }
    public function options():array
    {
        $options=self::STANDARD;
        foreach($this->latest() as $code=>$item)if($item['active'])$options[$code]=$item['label'];
        return $options;
    }
    public function history(string $code):array
    {
        if(!self::available())return [];
        $q=$this->db->prepare('SELECT * FROM office_calc_unit_revisions WHERE unit_code=? ORDER BY revision DESC LIMIT 100');
        $q->execute([self::code($code)]);return array_map(self::decode(...),$q->fetchAll(PDO::FETCH_ASSOC));
    }
    /** Existing values, including inactive/legacy codes, remain editable without
     * renaming. External reviewed sources retain their original literal units.
     * New manual choices may only use standard/active codes. */
    public function assertManualChoice(string $unit,?string $previous):void
    {
        if(!self::available()||$unit===$previous||self::builtIn($unit))return;
        if(!$this->db->inTransaction())throw new \LogicException('Eenheidcontrole vereist de bestaande regeltransactie.');
        $code=self::code($unit);
        if($code!==$unit)throw new DomainException('Kies een exacte centrale eenheidscode.');
        $suffix=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$this->db->prepare('SELECT * FROM office_calc_unit_revisions WHERE unit_code=? ORDER BY revision DESC LIMIT 1'.$suffix);
        $q->execute([$code]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||!self::decode($row)['active'])throw new DomainException('Kies een actieve centrale eenheid. Bestaande vrije eenheden blijven behouden.');
    }
    public function save(string $actor,string $code,int $expected,string $label,bool $active,string $reason):array
    {
        if(!$this->canManage($actor)||$this->db->inTransaction())throw new DomainException('Eenhedenbeheer niet toegestaan.');
        $code=self::code($code);$label=trim($label);$reason=trim($reason);
        if($expected<0||$expected>=4294967295||$label===''||mb_strlen($label)>100||$reason===''||mb_strlen($reason)>255
            ||preg_match('/[\x00-\x1f\x7f]/u',$label.$reason))throw new DomainException('Vul naam en wijzigingsreden in.');
        $this->db->beginTransaction();
        try{
            if(!$this->canManage($actor))throw new DomainException('Beheerrecht vervallen.');
            $suffix=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$this->db->prepare('SELECT revision FROM office_calc_unit_revisions WHERE unit_code=? ORDER BY revision DESC LIMIT 1'.$suffix);
            $q->execute([$code]);$current=$q->fetchColumn();
            if(($current===false?0:(int)$current)!==$expected)throw new DomainException('Eenheid intussen gewijzigd. Herlaad Beheer.');
            if($current===false&&count($this->latest())>=1000)throw new DomainException('Maximum bedrijfseenheden bereikt.');
            $next=$expected+1;
            $insert=$this->db->prepare('INSERT INTO office_calc_unit_revisions(unit_code,revision,label,active,created_by,reason,created_at)
                VALUES(?,?,?,?,?,?,?)');
            $insert->execute([$code,$next,$label,(int)$active,$actor,$reason,gmdate('Y-m-d H:i:s')]);
            $q=$this->db->prepare('SELECT * FROM office_calc_unit_revisions WHERE unit_code=? AND revision=?');$q->execute([$code,$next]);
            $saved=self::decode($q->fetch(PDO::FETCH_ASSOC));$this->db->commit();return $saved;
        }catch(\Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
    }
}
