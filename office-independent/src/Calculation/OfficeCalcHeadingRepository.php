<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;
use PDO;

/**
 * Canonical version-scoped heading storage. Caller must authorize access to
 * the draft and hold its collaboration revision lock before any write.
 */
final class OfficeCalcHeadingRepository
{
    public function __construct(private readonly PDO $db) {}

    public function add(int $versionId,string $system,string $code,string $title,int $sortOrder,?int $parentId=null): int
    {
        require_once __DIR__.'/OfficeCalcHeadingCode.php';
        if ($versionId<1 || $sortOrder<0) throw new DomainException('Ongeldige hoofdstukpositie.');
        $heading=OfficeCalcHeadingCode::normalize($system,$code,$title);
        $q=$this->db->prepare('SELECT status FROM calculation_versions WHERE id=?');
        $q->execute([$versionId]);
        if ($q->fetchColumn()!=='draft') throw new DomainException('Calculatieversie is niet bewerkbaar.');
        $structured=getenv('OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED')==='enabled';
        if($parentId!==null){
            if(!$structured||$parentId<1)throw new DomainException('Paragraafstructuur is niet beschikbaar.');
            $parents=array_column($this->list($versionId),null,'id');
            if(!isset($parents[$parentId]))throw new DomainException('Bovenliggende paragraaf hoort niet bij deze versie.');
            if($parents[$parentId]['depth']>=3)throw new DomainException('Onder een hoofdgroep zijn maximaal drie paragraafniveaus toegestaan.');
        }
        if($structured){
            $q=$this->db->prepare('INSERT INTO office_calc_version_headings(version_id,code_system,heading_code,title,sort_order,parent_heading_id) VALUES(?,?,?,?,?,?)');
            $q->execute([$versionId,$heading['system'],$heading['code'],$heading['title'],$sortOrder,$parentId]);
        }else{
            $q=$this->db->prepare('INSERT INTO office_calc_version_headings(version_id,code_system,heading_code,title,sort_order) VALUES(?,?,?,?,?)');
            $q->execute([$versionId,$heading['system'],$heading['code'],$heading['title'],$sortOrder]);
        }
        $id=(int)$this->db->lastInsertId();
        if($parentId!==null){
            // Deliberate subdivision moves existing direct rows into its new leaf.
            // The authorized caller includes both changes in one audit transaction.
            $q=$this->db->prepare('UPDATE office_calc_heading_line_links SET heading_id=? WHERE heading_id=?');
            $q->execute([$id,$parentId]);
        }
        return $id;
    }

    /** Keep identity, hierarchy, linked rows and financial values unchanged. */
    public function rename(int $versionId,int $headingId,string $system,string $code,string $title): void
    {
        require_once __DIR__.'/OfficeCalcHeadingCode.php';
        $heading=OfficeCalcHeadingCode::normalize($system,$code,$title);
        $this->editableHeading($versionId,$headingId);
        $q=$this->db->prepare('SELECT 1 FROM office_calc_version_headings WHERE version_id=? AND code_system=? AND heading_code=? AND id<>?');
        $q->execute([$versionId,$heading['system'],$heading['code'],$headingId]);
        if($q->fetchColumn())throw new DomainException('Deze hoofdgroepcode bestaat al in de calculatie.');
        $q=$this->db->prepare('UPDATE office_calc_version_headings SET code_system=?,heading_code=?,title=? WHERE version_id=? AND id=?');
        $q->execute([$heading['system'],$heading['code'],$heading['title'],$versionId,$headingId]);
    }

    /** Never cascade through priced rows or descendants; distributions are checked by the caller. */
    public function removeEmpty(int $versionId,int $headingId): void
    {
        $node=$this->editableHeading($versionId,$headingId);
        if(!$node['is_leaf'])throw new DomainException('Verwijder eerst de onderliggende paragrafen.');
        $q=$this->db->prepare('SELECT 1 FROM office_calc_heading_line_links WHERE heading_id=? LIMIT 1');
        $q->execute([$headingId]);
        if($q->fetchColumn())throw new DomainException('Verplaats eerst de gekoppelde calculatieregels.');
        $this->db->prepare('DELETE FROM office_calc_version_headings WHERE version_id=? AND id=?')->execute([$versionId,$headingId]);
    }

    private function editableHeading(int $versionId,int $headingId): array
    {
        if($versionId<1||$headingId<1||getenv('OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED')!=='enabled')throw new DomainException('Paragraafbeheer is niet beschikbaar.');
        $q=$this->db->prepare('SELECT status FROM calculation_versions WHERE id=?');
        $q->execute([$versionId]);
        if($q->fetchColumn()!=='draft')throw new DomainException('Calculatieversie is niet bewerkbaar.');
        $nodes=array_column($this->list($versionId),null,'id');
        if(!isset($nodes[$headingId]))throw new DomainException('Paragraaf hoort niet bij deze versie.');
        return $nodes[$headingId];
    }

    public function assign(int $versionId,int $headingId,int $lineId): void
    {
        if ($versionId<1 || $headingId<1 || $lineId<1) throw new DomainException('Ongeldige hoofdstukkoppeling.');
        $q=$this->db->prepare('SELECT status FROM calculation_versions WHERE id=?');
        $q->execute([$versionId]);
        if ($q->fetchColumn()!=='draft') throw new DomainException('Calculatieversie is vergrendeld.');
        $q=$this->db->prepare('SELECT id FROM office_calc_version_headings WHERE id=? AND version_id=?');
        $q->execute([$headingId,$versionId]);
        if ($q->fetchColumn()===false) throw new DomainException('Hoofdgroep hoort niet bij deze versie.');
        if(getenv('OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED')==='enabled'){
            $nodes=array_column($this->list($versionId),null,'id');
            if($nodes[$headingId]['depth']===0||!$nodes[$headingId]['is_leaf'])throw new DomainException('Koppel calculatieregels aan een eindparagraaf, niet aan een hoofdgroep of bovenliggende paragraaf.');
        }
        $q=$this->db->prepare('SELECT id FROM calculation_lines WHERE id=? AND version_id=? AND line_type=?');
        $q->execute([$lineId,$versionId,'item']);
        if ($q->fetchColumn()===false) throw new DomainException('Calculatieregel hoort niet bij deze versie.');
        $q=$this->db->prepare('DELETE FROM office_calc_heading_line_links WHERE calculation_line_id=?');
        $q->execute([$lineId]);
        $q=$this->db->prepare('INSERT INTO office_calc_heading_line_links(heading_id,calculation_line_id) VALUES(?,?)');
        $q->execute([$headingId,$lineId]);
    }

    public function list(int $versionId): array
    {
        $structured=getenv('OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED')==='enabled';
        $q=$this->db->prepare('SELECT id,code_system,heading_code,title,sort_order'.($structured?',parent_heading_id':'').' FROM office_calc_version_headings WHERE version_id=? ORDER BY sort_order,id');
        $q->execute([$versionId]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(!$structured)return $rows;
        $byId=array_column($rows,null,'id');$children=[];
        foreach($rows as $row){
            $parent=$row['parent_heading_id']===null?0:(int)$row['parent_heading_id'];
            if($parent!==0&&!isset($byId[$parent]))throw new DomainException('Paragraaf verwijst naar een andere of ontbrekende calculatieversie.');
            $children[$parent][]=(int)$row['id'];
        }
        $result=[];$seen=[];
        $visit=function(int $id,int $depth,array $path)use(&$visit,&$result,&$seen,$byId,$children):void{
            if(isset($seen[$id])||$depth>3)throw new DomainException('Ongeldige of te diepe calculatiestructuur.');
            $seen[$id]=true;$node=$byId[$id];$path[]=$id;
            $node['depth']=$depth;$node['ancestor_ids']=array_slice($path,0,-1);$node['is_leaf']=empty($children[$id]);
            $result[]=$node;
            foreach($children[$id]??[] as $child)$visit($child,$depth+1,$path);
        };
        foreach($children[0]??[] as $root)$visit($root,0,[]);
        if(count($seen)!==count($rows))throw new DomainException('De calculatiestructuur bevat een kringverwijzing.');
        return $result;
    }
}
