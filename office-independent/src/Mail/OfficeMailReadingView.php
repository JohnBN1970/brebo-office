<?php
declare(strict_types=1);
namespace Brebo\Office\Mail;

/** Display-only compaction. Persisted text and original reply/copy source are retained. */
final class OfficeMailReadingView
{
    public static function parts(string $original): array
    {
        $text=str_replace(["\r\n","\r"],"\n",$original);
        $text=trim(preg_replace('/(?:\n[ \t]*){3,}/u',"\n\n",$text)??$text);
        $lines=explode("\n",$text);
        $split=null;
        foreach($lines as $i=>$line){
            if($i>0&&preg_match('/^\s*(?:--\s*$|met (?:vriendelijke|kleurrijke) groet|m\.v\.g\.|kind regards|best regards|[- ]{2,}(?:doorgestuurd bericht|forwarded message|original message))/iu',$line)){
                $split=$i;break;
            }
            if($i>=14){$split=$i;break;}
        }
        if($split===null&&mb_strlen($text)>1800)
            return ['head'=>mb_substr($text,0,1800),'rest'=>mb_substr($text,1800)];
        if($split===null)return ['head'=>$text,'rest'=>''];
        $head=implode("\n",array_slice($lines,0,$split));
        $rest=implode("\n",array_slice($lines,$split));
        if(mb_strlen($head)>1800){
            $rest=mb_substr($head,1800)."\n".$rest;$head=mb_substr($head,0,1800);
        }
        return ['head'=>trim($head),'rest'=>trim($rest)];
    }
}
