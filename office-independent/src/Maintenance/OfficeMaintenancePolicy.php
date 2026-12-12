<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use InvalidArgumentException;
require_once __DIR__.'/OfficeMaintenanceScheduleAdvice.php';

/** Client policy, not a normative condition-scoring table. Immutable versions in existing building dossier. */
final class OfficeMaintenancePolicy
{
    public const ASPECTS = [
        'safety'=>'Veiligheid en gezondheid',
        'structure'=>'Constructieve veiligheid',
        'heritage'=>'Cultuurhistorische waarde',
        'use'=>'Gebruik en bedrijfsproces',
        'damage'=>'Technische vervolgschade',
        'complaints'=>'Toename klachtenonderhoud',
        'appearance'=>'Beleving en esthetica',
    ];
    public static function example(): array
    {
        return ['name'=>'', 'plan_type'=>'mjop', 'starts'=>array_combine(array_keys(self::ASPECTS),[1,1,3,3,4,5,7]), 'pri'=>[1,2,2,3,3,3,4,4,4]];
    }
    private static function fail(string $message): never { throw new InvalidArgumentException($message); }
    private static function integer(mixed $v,int $min,int $max): int
    {
        if(is_string($v)&&preg_match('/^[1-9]$/D',$v))$v=(int)$v;
        if(!is_int($v)||$v<$min||$v>$max)self::fail('Ongeldige RI-/PRI-positie.');
        return $v;
    }
    private static function label(mixed $v,int $max,bool $required): string
    {
        if(!is_string($v)||!mb_check_encoding($v,'UTF-8')||str_contains($v,"\0")||mb_strlen($v)>$max||($required&&trim($v)===''))self::fail('Ongeldige beleidsnaam of motivatie.');
        return trim($v);
    }
    public static function profile(mixed $raw): array
    {
        if(!is_array($raw)||!in_array($raw['plan_type']??null,['mjop','dmjop'],true))self::fail('Kies MJOP of DMJOP.');
        $starts=$raw['starts']??null;$pri=$raw['pri']??null;
        if(!is_array($starts)||count($starts)!==count(self::ASPECTS)||!is_array($pri)||!array_is_list($pri)||count($pri)!==9)self::fail('De matrix moet zeven drieluiken en negen PRI-posities bevatten.');
        $out=['name'=>self::label($raw['name']??null,180,true),'plan_type'=>$raw['plan_type'],'starts'=>[],'pri'=>[]];
        foreach(self::ASPECTS as $key=>$label)$out['starts'][$key]=self::integer($starts[$key]??null,1,7);
        foreach($pri as $n)$out['pri'][]=self::integer($n,1,4);
        $rules=OfficeMaintenanceScheduleAdvice::rules($raw['year_rules']??null);if($rules!==null)$out['year_rules']=$rules;
        return $out;
    }
    public static function fingerprint(array $profile): string
    {
        return hash('sha256',json_encode(self::profile($profile),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }
    public static function validate(mixed $raw): array
    {
        if(!is_array($raw)||!is_array($raw['profiles']??null)||count($raw['profiles'])>100)self::fail('Ongeldige beleidsbibliotheek (maximaal 100 versies per dossier).');
        $profiles=[];
        foreach($raw['profiles'] as $hash=>$profile){
            $profile=self::profile($profile);
            if(!is_string($hash)||!hash_equals(self::fingerprint($profile),$hash))self::fail('De beleidsversie komt niet overeen met de inhoud.');
            $profiles[$hash]=$profile;
        }
        $active=$raw['active']??null;
        if(!is_string($active)||!isset($profiles[$active]))self::fail('Selecteer een opgeslagen beleidsprofiel.');
        return ['active'=>$active,'profiles'=>$profiles];
    }
    public static function save(?array $current,array $raw): array
    {
        $state=$current===null?['active'=>'','profiles'=>[]]:self::validate($current);
        if(isset($raw['template_id'])){
            $id=$raw['template_id'];
            if(!is_string($id)||!isset($state['profiles'][$id]))self::fail('Onbekend sjabloon in dit dossier.');
            $state['active']=$id;
        }else{
            $import=$raw['template_json']??'';
            if(!is_string($import)||strlen($import)>10000)self::fail('Ongeldige sjablooncode.');
            if(trim($import)!==''){
                try{$raw=json_decode($import,true,12,JSON_THROW_ON_ERROR);}catch(\JsonException){self::fail('Ongeldige JSON-sjablooncode.');}
            }
            $profile=self::profile($raw);
            $hash=self::fingerprint($profile);
            $state['profiles'][$hash]=$profile;
            $state['active']=$hash;
        }
        return self::validate($state);
    }
    public static function assessment(mixed $raw,array $policy): array
    {
        if(!is_array($raw)||!is_string($raw['profile_hash']??null)||!isset($policy['profiles'][$raw['profile_hash']]))self::fail('Onbekende beleidsversie bij de risicobeoordeling.');
        $hash=$raw['profile_hash'];$profile=$policy['profiles'][$hash];$effects=$raw['effects']??null;
        if(!is_array($effects)||count($effects)!==count(self::ASPECTS))self::fail('Beoordeel alle zeven risicoaspecten, of kies niet van toepassing.');
        $scores=[];$clean=[];
        foreach(self::ASPECTS as $key=>$label){
            $effect=$effects[$key]??null;
            if(!in_array($effect,['high','medium','low','none'],true))self::fail('Beoordeel risicoaspect: '.$label.'.');
            $clean[$key]=$effect;
            if($effect!=='none')$scores[]=$profile['starts'][$key]+['high'=>0,'medium'=>1,'low'=>2][$effect];
        }
        $computed=$scores===[]?null:min($scores);
        $ri=$raw['ri_override']??null;$pri=$raw['pri_override']??null;
        $ri=$ri===null||$ri===''?null:self::integer($ri,1,9);
        $pri=$pri===null||$pri===''?null:self::integer($pri,1,4);
        $reason=self::label($raw['reason']??'',2000,$ri!==null||$pri!==null);
        $effective=$ri??$computed;
        return ['profile_hash'=>$hash,'effects'=>$clean,'ri_override'=>$ri,'pri_override'=>$pri,'reason'=>$reason,
            'computed_ri'=>$computed,'computed_pri'=>$computed===null?null:$profile['pri'][$computed-1],
            'ri'=>$effective,'pri'=>$pri??($effective===null?null:$profile['pri'][$effective-1])];
    }
}
