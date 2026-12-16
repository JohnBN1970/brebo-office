<?php
declare(strict_types=1);

namespace Brebo\Office\Integrations\TwelveBuild;

/** The live supplier response consists of invitation fields and two document/message lists.
 * Store only the explicit read-only fields; raw payloads, paths, URLs and credentials never persist.
 */
final class TwelveBuildDetailMapping
{
    public const MAX_JSON_BYTES=4194304;
    private const MAX_DOCUMENTS=5000;
    private const MAX_MESSAGES=500;
    private const MAX_ATTACHMENTS=10000;

    public static function build(#[\SensitiveParameter] array $invitation, array $documents, array $messages): array
    {
        if(!array_is_list($documents)||count($documents)>self::MAX_DOCUMENTS
            ||!array_is_list($messages)||count($messages)>self::MAX_MESSAGES)
            throw new \UnexpectedValueException('Invalid 12Build detail collections.');
        $fields=[
            'id'=>self::identity($invitation['id']??null),
            'lastUpdated'=>self::decimal($invitation['lastUpdated']??null),
            'deadlineDate'=>self::optionalDecimal($invitation['deadlineDate']??null),
        ]+self::fields($invitation,['messageGroup','phase','status','reason'],1024);
        $fields['project']=self::fields(self::object($invitation['project']??null),[
            'name','number','plannedStart','plannedComplete','manager','client','architect','constructor',
            'calculator','purchaser','planner','buildingSector','buildingActivity','buildingFunction','address','zip','city','countryCode'
        ],1024);
        $fields['contractor']=self::fields(self::object($invitation['contractor']??null),[
            'cocNumber','name','phone','website','address','zip','city','countryCode'
        ],1024);
        $docs=self::documents($documents);
        $communication=[];$attachments=0;$seen=[];
        foreach($messages as $message){
            if(!is_array($message))throw new \UnexpectedValueException('Invalid 12Build message.');
            $id=self::identity($message['id']??null);
            $sender=self::object($message['sender']??null);
            $files=$message['attachments']??[];
            if(!is_array($files)||!array_is_list($files))throw new \UnexpectedValueException('Invalid 12Build attachments.');
            $attachments+=count($files);
            if($attachments>self::MAX_ATTACHMENTS)throw new \UnexpectedValueException('Too many 12Build attachments.');
            $mapped=[
                'id'=>$id,
                'dateSent'=>self::optionalDecimal($message['dateSent']??null),
                'deadlineDate'=>self::optionalDecimal($message['deadlineDate']??null),
            ]+self::fields($message,['type','subType','subject','language','companyName'],2048);
            $mapped['sender']=self::fields($sender,['contactName','email','phone','mobile'],1024);
            $mapped['description']=self::text($message['description']??null,65536,true);
            $mapped['messageGroupDescription']=self::text($message['messageGroupDescription']??null,65536,true);
            $mapped['attachments']=self::documents($files);
            if(isset($seen['message:'.$id])){
                if($seen['message:'.$id]!==$mapped)throw new \UnexpectedValueException('Conflicting 12Build message identity.');
                continue;
            }
            $seen['message:'.$id]=$mapped;$communication[]=$mapped;
        }
        $out=['invitation'=>$fields,'documents'=>$docs,'communication'=>$communication];
        self::encode($out);
        return $out;
    }

    /** Path is deliberately ignored: its semantics and binary download endpoint are not yet proven. */
    private static function documents(array $rows): array
    {
        if(count($rows)>self::MAX_DOCUMENTS)throw new \UnexpectedValueException('Too many 12Build documents.');
        $seen=[];$out=[];
        foreach($rows as $row){
            if(!is_array($row))throw new \UnexpectedValueException('Invalid 12Build document.');
            $id=self::identity($row['id']??null);
            $type=self::text($row['type']??null,64);
            $name=self::text($row['name']??null,2048);
            if($type===null||trim($type)===''||$name===null||trim($name)==='')
                throw new \UnexpectedValueException('Invalid 12Build document identity.');
            $mapped=['id'=>$id,'type'=>$type,'name'=>$name,
                'extension'=>self::text($row['extension']??null,64),'size'=>self::optionalDecimal($row['size']??null)];
            $key='document:'.$type.':'.$id;
            if(isset($seen[$key])){
                if($seen[$key]!==$mapped)throw new \UnexpectedValueException('Conflicting 12Build document identity.');
                continue;
            }
            $seen[$key]=$mapped;$out[]=$mapped;
        }
        return $out;
    }

    private static function object(mixed $value): array
    {
        if($value===null)return [];
        if(!is_array($value)||($value!==[]&&array_is_list($value)))throw new \UnexpectedValueException('Invalid 12Build detail object.');
        return $value;
    }

    private static function fields(array $row,array $keys,int $max): array
    {
        $out=[];
        foreach($keys as $key)$out[$key]=self::text($row[$key]??null,$max,true);
        return $out;
    }

    private static function text(#[\SensitiveParameter] mixed $value,int $max,bool $multiline=false): ?string
    {
        if($value===null)return null;
        if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||mb_strlen($value,'UTF-8')>$max
            ||preg_match($multiline?'/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/':'/[\x00-\x1f\x7f]/',$value))
            throw new \UnexpectedValueException('Invalid 12Build detail text.');
        return $value;
    }

    private static function identity(mixed $value): string
    {
        if(is_int($value)&&$value>0)$value=(string)$value;
        if(!is_string($value)||!preg_match('/^[1-9][0-9]{0,127}$/D',$value))throw new \UnexpectedValueException('Invalid 12Build detail identity.');
        return $value;
    }

    private static function decimal(mixed $value): string
    {
        if(is_int($value)&&$value>=0)$value=(string)$value;
        if(!is_string($value)||!preg_match('/^[0-9]{1,20}$/D',$value))throw new \UnexpectedValueException('Invalid 12Build detail number.');
        return $value;
    }

    private static function optionalDecimal(mixed $value): ?string
    {
        return $value===null?null:self::decimal($value);
    }

    public static function encode(array $payload): string
    {
        $json=json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if(strlen($json)>self::MAX_JSON_BYTES)throw new \UnexpectedValueException('12Build detail snapshot too large.');
        return $json;
    }

    /** Revalidate every stored field, reject extras and inconsistent IDs before rendering. */
    public static function decode(string $json): array
    {
        if(strlen($json)>self::MAX_JSON_BYTES)throw new \UnexpectedValueException('12Build detail snapshot too large.');
        $p=json_decode($json,true,32,JSON_THROW_ON_ERROR);
        if(!is_array($p)||!is_array($p['invitation']??null)||!is_array($p['documents']??null)||!is_array($p['communication']??null))
            throw new \UnexpectedValueException('Invalid stored 12Build detail.');
        $clean=self::build($p['invitation'],$p['documents'],$p['communication']);
        if($clean!==$p)throw new \UnexpectedValueException('Unexpected stored 12Build detail fields.');
        return $clean;
    }
}
