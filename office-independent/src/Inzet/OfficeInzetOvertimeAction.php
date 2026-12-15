<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;

require_once __DIR__.'/OfficeInzetOvertimeGrants.php';
require_once __DIR__.'/OfficeInzetSessionCsrf.php';
require_once __DIR__.'/OfficeInzetLiveClock.php';

/** The authenticated HTTP adapter supplies the verified session and operator. */
final class OfficeInzetOvertimeAction
{
    public static function enabled(): bool
    {
        foreach(['OFFICE_NATIVE_PROJECTS_ENABLED','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED',
            'OFFICE_TEST_INZET_SHIFTS_ENABLED','OFFICE_TEST_INZET_SHIFTS_SCHEMA_VERIFIED',
            'OFFICE_ONSITE_SCHEMA_VERIFIED','OFFICE_TEST_ONSITE_OVERTIME_ENABLED',
            'OFFICE_TEST_ONSITE_OVERTIME_SCHEMA_VERIFIED'] as $flag)
            if(getenv($flag)!=='enabled')return false;
        return true;
    }

    public static function token(string $session,string $secret): string
    {
        return hash_hmac('sha256','office-inzet-overtime:v1',OfficeInzetSessionCsrf::token($session,$secret));
    }

    private static function number(mixed $value,int $min): int
    {
        if(!is_string($value)&&!is_int($value))throw new DomainException('Ongeldige selectie');
        $number=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min]]);
        if(!is_int($number))throw new DomainException('Ongeldige selectie');
        return $number;
    }

    private static function value(array $post,string $key): string
    {
        if(!isset($post[$key])||!is_string($post[$key]))throw new DomainException('Ongeldige invoer');
        return $post[$key];
    }

    public static function handle(PDO $db,string $method,string $actor,string $session,string $secret,array $post,?DateTimeImmutable $now=null): array
    {
        if($method!=='POST'||$actor===''||strlen($actor)>128)throw new DomainException('Geauthenticeerde POST vereist');
        $token=self::value($post,'csrf_token');
        if(!hash_equals(self::token($session,$secret),$token))throw new DomainException('Ongeldige aanvraag');
        $project=self::number($post['project_id']??null,1);
        $date=self::value($post,'work_date');
        $zone=new DateTimeZone('Europe/Brussels');
        $day=DateTimeImmutable::createFromFormat('!Y-m-d',$date,$zone);
        if(!$day||$day->format('Y-m-d')!==$date||$date<'2020-01-01'||$date>'2100-12-31')throw new DomainException('Ongeldige werkdatum');
        $scope=self::value($post,'scope');
        if(!in_array($scope,['team','individual'],true))throw new DomainException('Ongeldige scope');
        $reason=self::value($post,'reason');
        $operation=self::value($post,'overtime_action');
        if($operation==='grant'){
            // No retrospective grant after the standard work window has ended.
            $now=($now??new DateTimeImmutable('now',$zone))->setTimezone($zone);
            $window=OfficeInzetLiveClock::dayWindow($day);
            if($now->getTimestamp()>=$window['end'])throw new DomainException('Overwerk vooraf vrijgeven');
            $selected=$post['person_ids']??null;$postedRevisions=$post['revisions']??null;
            if(!is_array($selected)||!is_array($postedRevisions)||!$selected||count($selected)>100||count($postedRevisions)>500)throw new DomainException('Ongeldige medewerkerselectie');
            $persons=[];$revisions=[];
            foreach($selected as $value){
                $person=self::number($value,1);
                if(isset($revisions[$person]))throw new DomainException('Dubbele medewerkerselectie');
                $persons[]=$person;
                $revisions[$person]=self::number($postedRevisions[$person]??null,0);
            }
            OfficeInzetOvertimeGrants::save($db,$project,$date,$persons,self::value($post,'end_time'),$scope,$actor,$reason,[$project],$revisions);
        }elseif($operation==='revoke'){
            OfficeInzetOvertimeGrants::revoke($db,$project,$date,self::number($post['person_id']??null,1),$actor,$reason,[$project],self::number($post['revision']??null,1),$scope);
        }else throw new DomainException('Ongeldige overwerkactie');
        return ['project'=>$project,'date'=>$date,'year'=>(int)$day->format('o'),'week'=>(int)$day->format('W')];
    }
}
