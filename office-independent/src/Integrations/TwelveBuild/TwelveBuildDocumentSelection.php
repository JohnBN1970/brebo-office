<?php
declare(strict_types=1);

namespace Brebo\Office\Integrations\TwelveBuild;

/** Binary access is restricted to exact, previously listed invitation documents. */
final class TwelveBuildDocumentSelection
{
    // Published contractor getFile categories; supplier runtime must be separately verified.
    public const TYPES=['project','attachment','common','messageGroup','download'];
    public const MAX_BYTES=67108864;

    public static function validType(string $type): bool
    {
        return in_array($type,self::TYPES,true);
    }

    public static function validId(string $id): bool
    {
        return preg_match('/^[1-9][0-9]{0,127}$/D',$id)===1;
    }

    public static function size(array $doc): ?int
    {
        $size=$doc['size']??null;
        if(!is_string($size)||!preg_match('/^[1-9][0-9]{0,7}$/D',$size))return null;
        $value=(int)$size;
        return $value<=self::MAX_BYTES?$value:null;
    }

    public static function eligible(array $doc): bool
    {
        return is_string($doc['type']??null)&&self::validType($doc['type'])
            &&is_string($doc['id']??null)&&self::validId($doc['id'])
            &&is_string($doc['name']??null)&&trim($doc['name'])!==''
            &&self::size($doc)!==null;
    }

    public static function pdf(array $doc): bool
    {
        return strtolower((string)($doc['extension']??''))==='pdf';
    }

    /** Reject conflicting appearances of the same identity across project and message lists. */
    public static function find(array $payload,string $type,string $id): ?array
    {
        if(!self::validType($type)||!self::validId($id))return null;
        $lists=[$payload['documents']??[]];
        foreach($payload['communication']??[] as $message)$lists[]=$message['attachments']??[];
        $result=null;
        foreach($lists as $list)foreach($list as $doc){
            if(!is_array($doc)||($doc['type']??null)!==$type||($doc['id']??null)!==$id)continue;
            if(!self::eligible($doc)||($result!==null&&$result!==$doc))return null;
            $result=$doc;
        }
        return $result;
    }

    public static function filename(array $doc): string
    {
        $name=preg_replace('~[\\\\/\x00-\x1f\x7f]+~u','_', (string)($doc['name']??''));
        $name=trim(mb_substr((string)$name,0,180,'UTF-8')," .\t");
        if($name==='')$name='12build-document';
        $extension=(string)($doc['extension']??'');
        if(preg_match('/^[A-Za-z0-9]{1,12}$/D',$extension)&&!str_ends_with(strtolower($name),'.'.strtolower($extension)))
            $name.='.'.strtolower($extension);
        return $name;
    }
}
