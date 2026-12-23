<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use Brebo\Office\Documents\OfficeAiKnowledgeStore;
use DomainException;
use JsonException;
use RuntimeException;

/** An explicit, approved project-knowledge norm, never an inferred historical price or observation. */
final class OfficeCalcKnowledgeNorm
{
    private const PREFIX = 'knorm:v1:';
    private const UNITS = ['st','m','m2','m²','m3','m³','kg','uur','dag','l','set'];

    public static function isReference(mixed $value): bool
    {
        return is_string($value) && str_starts_with(trim($value), 'knorm:');
    }

    /** Create only the typed content; OfficeAiKnowledgeStore owns revision and approval. */
    public static function content(array $fields): string
    {
        $type=$fields['cost_type']??null;
        $basis=$fields['basis_unit']??null;
        $unit=$fields['unit']??null;
        $factor=$fields['factor']??null;
        if(!in_array($type,['labor','material'],true)||!in_array($basis,self::UNITS,true)
            ||!in_array($unit,self::UNITS,true)||($type==='labor'&&$unit!=='uur')
            ||!is_string($factor)||!preg_match('/^(?:0|[1-9][0-9]{0,7})(?:[.,][0-9]{1,4})?$/D',trim($factor))
            ||bccomp(str_replace(',','.',trim($factor)),'0',4)<=0){
            throw new DomainException('Kies een passende meet- en verbruikseenheid en een positieve norm met maximaal vier decimalen.');
        }
        return json_encode(['schema'=>'calc_recipe_norm_v1','cost_type'=>$type,'basis_unit'=>$basis,
            'unit'=>$unit,'factor'=>bcadd(str_replace(',','.',trim($factor)),'0',4)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    }

    public static function parse(string $content): array
    {
        try {$value=json_decode($content,true,8,JSON_THROW_ON_ERROR);}
        catch(JsonException){throw new DomainException('Deze kennisbron bevat geen gestructureerde calculatienorm.');}
        if(!is_array($value)||($value['schema']??null)!=='calc_recipe_norm_v1'||count($value)!==5
            ||!is_string($value['factor']??null))throw new DomainException('Deze kennisbron bevat geen gestructureerde calculatienorm.');
        $canonical=json_decode(self::content($value),true,8,JSON_THROW_ON_ERROR);
        // A stored norm cannot quietly change precision, basis, or include price fields.
        if($value!=$canonical||$value['factor']!==$canonical['factor'])
            throw new DomainException('De kennisnorm is niet in het afgesproken vierdecimalige formaat vastgelegd.');
        return $canonical;
    }

    public static function reference(string $project,array $row): string
    {
        if(!preg_match('/^[1-9][0-9]{0,18}$/D',$project)||(string)(int)$project!==$project
            ||($row['scope_type']??null)!=='project'||(string)($row['scope_id']??'')!==$project
            ||($row['domain_code']??null)!=='calculation'||($row['status']??null)!=='approved'
            ||!is_string($row['knowledge_id']??null)||!preg_match('/^[a-f0-9]{32}$/D',$row['knowledge_id'])
            ||!preg_match('/^[1-9][0-9]{0,9}$/D',(string)($row['revision']??''))
            ||!is_string($row['content_sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$row['content_sha256'])
            ||!is_string($row['content']??null)||!hash_equals($row['content_sha256'],hash('sha256',$row['content']))
            ||trim((string)($row['source_reference']??''))===''||empty($row['approved_by'])||empty($row['approved_at'])
            ||(((string)$row['approved_by']===(string)($row['authored_by']??''))!==((int)($row['self_approved']??0)===1))){
            throw new DomainException('Een actuele, goedgekeurde kennisrevisie is vereist.');
        }
        self::parse($row['content']);
        return self::PREFIX.$project.':'.$row['knowledge_id'].':'.$row['revision'].':'.$row['content_sha256'];
    }

    /** Resolve the exact, still-current approved revision with existing ACL and transaction lock. */
    public static function verify(OfficeAiKnowledgeStore $store,int $actor,array $source,array $line): ?array
    {
        $token=trim((string)($line['norm_source']??''));
        if(!self::isReference($token))return null;
        if(!preg_match('/^knorm:v1:([1-9][0-9]{0,18}):([a-f0-9]{32}):([1-9][0-9]{0,9}):([a-f0-9]{64})$/D',$token,$m))
            throw new DomainException('Ongeldige kennisnormreferentie. Kopieer de actuele bron opnieuw.');
        try {
            $row=$store->approvedSelected((string)$actor,'project',$m[1],'calculation',[$m[2]],true)[0];
        } catch(RuntimeException $error) {
            throw new DomainException('Kennisnorm niet toegankelijk, gewijzigd of niet langer goedgekeurd.',0,$error);
        }
        if(!hash_equals(self::reference($m[1],$row),$token))
            throw new DomainException('Kennisnorm is gewijzigd. Kies de actuele goedgekeurde revisie.');
        $norm=self::parse($row['content']);
        $factor=$line['factor']??null;
        if(($line['basis']??null)!=='source'||($source['unit']??null)!==$norm['basis_unit']
            ||($line['cost_type']??null)!==$norm['cost_type']||($line['unit']??null)!==$norm['unit']
            ||!array_key_exists('manual_quantity',$line)||trim((string)$line['manual_quantity'])!==''||trim((string)($line['parent_line_key']??''))!==''
            ||!is_string($factor)||!preg_match('/^(?:0|[1-9][0-9]{0,7})(?:[.,][0-9]{1,4})?$/D',trim($factor))
            ||bccomp(str_replace(',','.',trim($factor)),$norm['factor'],4)!==0){
            throw new DomainException('Meetbasis, verbruikseenheid en factor moeten exact overeenkomen met de kennisnorm, zonder handmatige hoeveelheid.');
        }
        if($norm['cost_type']==='labor'&&trim((string)($line['rate_code']??''))==='')
            throw new DomainException('Kies bij een arbeidsnorm een actueel arbeidstarief.');
        if($norm['cost_type']==='material'&&(trim((string)($line['supplier_article_id']??''))===''||trim((string)($line['price_id']??''))===''
            ||($line['price_basis']??'consumption_unit')!=='consumption_unit'))
            throw new DomainException('Kies bij een materiaalnorm een actuele beoordeelde materiaalprijs in dezelfde gebruikseenheid.');
        // Only the exact norm and identity are transferred; confidential source text stays in source project.
        return ['reference'=>$token,'cost_type'=>$norm['cost_type'],'basis_unit'=>$norm['basis_unit'],'unit'=>$norm['unit'],'factor'=>$norm['factor']];
    }

    public static function createToken(string $session,string $secret,string $project): string
    {
        return hash_hmac('sha256',json_encode(['calc-recipe-norm-draft-v1',$session,$project],JSON_THROW_ON_ERROR),$secret);
    }
}
