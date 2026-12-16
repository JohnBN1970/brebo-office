<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use PDO;
use DomainException;
require_once dirname(__DIR__).'/Approval/OfficeTestSiteAdministratorAccess.php';

/** Company-wide immutable internal print profile revisions. No calculation rows or prices are written. */
final class OfficeCalcPrintProfileRepository
{
    public const COLUMNS=['quantities'=>'Hoeveelheden en eenheden','hours'=>'Arbeidsuren','labor'=>'Arbeidskosten',
        'material'=>'Materiaalkosten','equipment'=>'Materieel','subcontract'=>'Onderaanneming','other'=>'Overige kosten'];
    public function __construct(private readonly PDO $db) {}

    public static function available(): bool
    {
        return getenv('OFFICE_BASE_PATH')==='/office-test'
            && getenv('OFFICE_CALC_PRINT_PROFILES_SCHEMA_VERIFIED')==='enabled';
    }

    public function canManage(string $actor): bool
    {
        return self::available() && (new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($this->db))->isAuthorized($actor,true);
    }

    public static function columnMask(array $columns): int
    {
        $mask=0;$keys=array_keys(self::COLUMNS);
        foreach($columns as $column){
            if(!is_string($column)||($index=array_search($column,$keys,true))===false)throw new DomainException('Onbekende afdrukkolom.');
            $mask|=1<<$index;
        }
        return $mask;
    }

    public static function decode(array $row): array
    {
        $mask=(int)$row['columns_mask'];$revision=(int)$row['revision'];
        $key=(string)$row['profile_key'];
        if(!preg_match('/^[a-f0-9]{32}$/D',$key)||$revision<1||$mask<0||$mask>127
            ||!in_array((string)$row['show_details'],['0','1'],true)||!in_array((string)$row['show_notes'],['0','1'],true))throw new DomainException('Ongeldig opgeslagen afdrukprofiel.');
        $columns=[];
        foreach(array_keys(self::COLUMNS) as $index=>$column)$columns[$column]=(bool)($mask&(1<<$index));
        return ['id'=>'company-'.$key.'-v'.$revision,'key'=>$key,'label'=>(string)$row['label'],'version'=>$revision,
            'details'=>(bool)$row['show_details'],'notes'=>(bool)$row['show_notes'],'columns'=>$columns,
            'quantities'=>$columns['quantities'],'hours'=>$columns['hours'],'components'=>false,
            'actor'=>(string)$row['created_by'],'reason'=>(string)$row['reason'],'created_at'=>(string)$row['created_at']];
    }

    public function latest(): array
    {
        if(!self::available())return [];
        $q=$this->db->query('SELECT p.* FROM office_calc_print_profile_revisions p
            INNER JOIN (SELECT profile_key,MAX(revision) AS revision FROM office_calc_print_profile_revisions GROUP BY profile_key) latest_revision
            ON latest_revision.profile_key=p.profile_key AND latest_revision.revision=p.revision ORDER BY p.label,p.profile_key');
        $profiles=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){$profile=self::decode($row);$profiles[$profile['id']]=$profile;}
        return $profiles;
    }

    public function history(string $key): array
    {
        if(!self::available()||!preg_match('/^[a-f0-9]{32}$/D',$key))return [];
        $q=$this->db->prepare('SELECT * FROM office_calc_print_profile_revisions WHERE profile_key=? ORDER BY revision DESC');
        $q->execute([$key]);
        return array_map(self::decode(...),$q->fetchAll(PDO::FETCH_ASSOC));
    }

    public function find(string $id): ?array
    {
        if(!self::available()||!preg_match('/^company-([a-f0-9]{32})-v([1-9][0-9]{0,9})$/D',$id,$match))return null;
        $q=$this->db->prepare('SELECT * FROM office_calc_print_profile_revisions WHERE profile_key=? AND revision=?');
        $q->execute([$match[1],$match[2]]);$row=$q->fetch(PDO::FETCH_ASSOC);
        return $row===false?null:self::decode($row);
    }

    public function save(string $actor,string $key,int $expected,string $label,array $columns,bool $details,bool $notes,string $reason): array
    {
        if(!$this->canManage($actor))throw new DomainException('Alleen bevoegd sitebeheer mag bedrijfssjablonen wijzigen.');
        $label=trim($label);$reason=trim($reason);
        if($label===''||mb_strlen($label)>100||$reason===''||mb_strlen($reason)>255||$expected<0||$expected>=4294967295)throw new DomainException('Vul naam en wijzigingsreden in.');
        $mask=self::columnMask($columns);
        if($key===''){if($expected!==0)throw new DomainException('Ongeldige nieuwe revisie.');$key=bin2hex(random_bytes(16));}
        elseif(!preg_match('/^[a-f0-9]{32}$/D',$key)||$expected<1)throw new DomainException('Ongeldig sjabloon.');
        if($this->db->inTransaction())throw new DomainException('Ongeldige transactie.');
        $this->db->beginTransaction();
        try{
            // The real current site-administrator grant is checked on every write.
            if(!$this->canManage($actor))throw new DomainException('Beheerrecht vervallen.');
            $q=$this->db->prepare('SELECT revision FROM office_calc_print_profile_revisions WHERE profile_key=? ORDER BY revision DESC LIMIT 1 FOR UPDATE');
            $q->execute([$key]);$last=$q->fetchColumn();
            if(($last===false?0:(int)$last)!==$expected)throw new DomainException('Sjabloon intussen gewijzigd. Herlaad Beheer.');
            $revision=$expected+1;
            $insert=$this->db->prepare('INSERT INTO office_calc_print_profile_revisions(profile_key,revision,label,show_details,columns_mask,show_notes,created_by,reason,created_at)
                VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP())');
            $insert->execute([$key,$revision,$label,(int)$details,$mask,(int)$notes,$actor,$reason]);
            $saved=$this->find('company-'.$key.'-v'.$revision);
            if($saved===null)throw new DomainException('Nieuwe revisie niet teruggelezen.');
            $this->db->commit();
            return $saved;
        }catch(\Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
    }
}
