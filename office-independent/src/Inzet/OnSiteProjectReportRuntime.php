<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use RuntimeException;
use Brebo\Office\Documents\OfficePrivateFileStorage;

/** Shared Office-test boundary for both the mobile API and Office inbox. */
final class OnSiteProjectReportRuntime
{
    public static function enabled(): bool {
        foreach(['OFFICE_ONSITE_SCHEMA_VERIFIED','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED',
            'OFFICE_TEST_ONSITE_WORKPACKAGES_SCHEMA_VERIFIED','OFFICE_TEST_ONSITE_REPORTS_SCHEMA_VERIFIED',
            'OFFICE_TEST_ONSITE_REPORTS_ENABLED'] as $flag)if(getenv($flag)!=='enabled')return false;
        return getenv('OFFICE_BASE_PATH')==='/office-test';
    }
    public static function correctHost(): bool {
        return getenv('OFFICE_PUBLIC_HOST')==='office-test.brebobv.nl'
            && ($_SERVER['HTTP_HOST']??'')==='office-test.brebobv.nl'&&($_SERVER['HTTPS']??'')==='on';
    }
    public static function connect(): PDO {
        if(!self::enabled()||!self::correctHost())throw new RuntimeException('project_reports_not_available');
        $dsn=getenv('OFFICE_INTAKE_PDO_DSN');
        if(!is_string($dsn)||!str_starts_with($dsn,'mysql:'))throw new RuntimeException('database_unavailable');
        $db=new PDO($dsn,getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false
        ]);
        if($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test')throw new RuntimeException('invalid_database_scope');
        $db->exec("SET time_zone = '+00:00'");
        return $db;
    }
    public static function messages(PDO $db): OnSiteOfficeMessages {
        $root=dirname(__DIR__);
        foreach(['Inzet/OnSiteDeviceTokenRepository','Inzet/OnSiteOfficeMessages','Documents/OfficePrivateFileStorage'] as $file)
            require_once $root.'/'.$file.'.php';
        if(!OnSiteOfficeMessages::enabled())throw new RuntimeException('office_messages_not_enabled');
        return new OnSiteOfficeMessages($db,new OfficePrivateFileStorage((string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT')));
    }
    public static function reports(PDO $db): OnSiteProjectReports {
        $root=dirname(__DIR__);
        foreach(['Inzet/OnSiteDeviceTokenRepository','Inzet/OnSiteProjectReports','Project/OfficeNativeProjectAccess',
            'Documents/OfficePrivateFileStorage','Documents/OfficeDocumentRegistry','Documents/OfficeProjectDocumentService'] as $file)
            require_once $root.'/'.$file.'.php';
        return new OnSiteProjectReports($db,new OfficePrivateFileStorage((string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT')));
    }
}
