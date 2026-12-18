<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

use PDO;
use RuntimeException;

/** Registered, additive native source identity. No DDL from the application. */
final class OfficeFinanceNativeSourceSchema
{
    public const ID='finance-native-purchase-source-20261218-v1';
    public const DOCUMENTS='office_finance_invoice_documents';
    public const INVOICES='office_finance_invoices';

    public static function statements(): array
    {
        return [
            'ALTER TABLE office_finance_invoice_documents
                ADD COLUMN sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                ADD COLUMN storage_reference VARCHAR(255) NOT NULL,
                ADD COLUMN mime_type VARCHAR(64) NOT NULL,
                ADD UNIQUE KEY uq_finance_original_sha256 (sha256),
                ADD UNIQUE KEY uq_finance_original_invoice (invoice_id)',
            'ALTER TABLE office_finance_invoices
                ADD UNIQUE KEY uq_finance_supplier_invoice (supplier_name,invoice_number)'
        ];
    }

    public static function checksum(): string
    {
        return hash('sha256',implode(";\n",self::statements()));
    }

    private static function recorded(PDO $db): string|false
    {
        $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $q->execute([self::ID]);$value=$q->fetchColumn();
        return $value===false?false:(string)$value;
    }

    private static function columns(PDO $db,string $table): array
    {
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            $result=[];
            foreach($db->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC) as $r)
                $result[$r['name']]=[strtolower($r['type']),$r['notnull']?'NO':'YES',null];
            return $result;
        }
        $q=$db->prepare("SELECT c.COLUMN_NAME,c.COLUMN_TYPE,c.IS_NULLABLE,c.COLLATION_NAME,t.ENGINE
            FROM information_schema.COLUMNS c JOIN information_schema.TABLES t
            ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
            WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME=? AND t.TABLE_TYPE='BASE TABLE'");
        $q->execute([$table]);$result=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
            if($r['ENGINE']!=='InnoDB')throw new RuntimeException('NATIVE_SOURCE_ENGINE');
            $result[$r['COLUMN_NAME']]=[strtolower($r['COLUMN_TYPE']),$r['IS_NULLABLE'],$r['COLLATION_NAME']];
        }
        return $result;
    }

    private static function keys(PDO $db,string $table): array
    {
        $result=[];
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            foreach($db->query('PRAGMA index_list('.$table.')')->fetchAll(PDO::FETCH_ASSOC) as $r){
                if(!$r['unique']||$r['partial'])continue;
                $name=$db->quote($r['name']);
                $result[$r['name']]=array_column($db->query('PRAGMA index_info('.$name.')')->fetchAll(PDO::FETCH_ASSOC),'name');
            }
            return $result;
        }
        $q=$db->prepare("SELECT INDEX_NAME,COLUMN_NAME,SUB_PART FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND NON_UNIQUE=0 ORDER BY INDEX_NAME,SEQ_IN_INDEX");
        $q->execute([$table]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$result[$r['INDEX_NAME']][]=$r['SUB_PART']===null?$r['COLUMN_NAME']:'PREFIX';
        return $result;
    }

    private static function prerequisites(PDO $db): void
    {
        $required=[
            self::DOCUMENTS=>['id','invoice_id','document_id','document_reference','created_at'],
            self::INVOICES=>['id','supplier_id','supplier_name','invoice_number','invoice_date','due_date','currency','subtotal','vat_total','total','status','created_by'],
            'office_finance_invoice_lines'=>['invoice_id','line_number','description','quantity','unit','unit_price','net_amount','vat_rate','vat_amount','office_project_id'],
            'office_finance_invoice_events'=>['invoice_id','event_type','operator_id','event_data'],
            'office_development_migrations'=>['migration_id','checksum']
        ];
        foreach($required as $table=>$fields)
            if(array_diff($fields,array_keys(self::columns($db,$table)))!==[])throw new RuntimeException('NATIVE_SOURCE_PARENT_SCHEMA');
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite'){
            $columns=self::columns($db,self::INVOICES);
            foreach(['supplier_name'=>'varchar(255)','invoice_number'=>'varchar(128)'] as $name=>$type)
                if($columns[$name][0]!==$type||$columns[$name][1]!=='NO'||!str_ends_with((string)$columns[$name][2],'_ci'))
                    throw new RuntimeException('NATIVE_SOURCE_IDENTITY_COLLATION');
        }
    }

    private static function verifyStructure(PDO $db): void
    {
        self::prerequisites($db);
        $columns=self::columns($db,self::DOCUMENTS);
        foreach(['sha256'=>'char(64)','storage_reference'=>'varchar(255)','mime_type'=>'varchar(64)'] as $name=>$type){
            $actual=$columns[$name]??null;
            if(!$actual||$actual[0]!==$type||$actual[1]!=='NO')throw new RuntimeException('NATIVE_SOURCE_COLUMNS');
        }
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite'&&$columns['sha256'][2]!=='ascii_bin')throw new RuntimeException('NATIVE_SOURCE_HASH_COLLATION');
        $keys=self::keys($db,self::DOCUMENTS);
        if(($keys['uq_finance_original_sha256']??null)!==['sha256']
            ||($keys['uq_finance_original_invoice']??null)!==['invoice_id']
            ||(self::keys($db,self::INVOICES)['uq_finance_supplier_invoice']??null)!==['supplier_name','invoice_number'])
            throw new RuntimeException('NATIVE_SOURCE_UNIQUE_KEYS');
    }

    /** Active only with the registered migration and an intact native schema. */
    public static function requireVerified(PDO $db): void
    {
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
            &&$db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test')
            throw new RuntimeException('NATIVE_SOURCE_TEST_DB_ONLY');
        if(!hash_equals(self::checksum(),(string)self::recorded($db)))throw new RuntimeException('NATIVE_SOURCE_NOT_REGISTERED');
        self::verifyStructure($db);
        // No unresolved legacy invoice, missing original link or orphan document.
        if($db->query('SELECT 1 FROM office_finance_invoices i LEFT JOIN office_finance_invoice_documents d ON d.invoice_id=i.id WHERE d.id IS NULL LIMIT 1')->fetchColumn()!==false
            ||$db->query("SELECT 1 FROM office_finance_invoice_documents d LEFT JOIN office_finance_invoices i ON i.id=d.invoice_id WHERE i.id IS NULL OR LENGTH(d.sha256)<>64 OR d.storage_reference='' OR d.mime_type='' LIMIT 1")->fetchColumn()!==false)
            throw new RuntimeException('NATIVE_SOURCE_UNRESOLVED');
    }

    public static function available(PDO $db): bool
    {
        try{self::requireVerified($db);return true;}catch(\RuntimeException|\PDOException){return false;}
    }

    /** Existing empty native tables only; never backfill invented document identities. */
    public static function plan(PDO $db): string
    {
        self::guard($db);
        self::prerequisites($db);
        $prior=self::recorded($db);
        if($prior!==false){self::requireVerified($db);return 'VERIFIED';}
        $columns=self::columns($db,self::DOCUMENTS);
        if(array_intersect(['sha256','storage_reference','mime_type'],array_keys($columns))!==[]
            ||isset(self::keys($db,self::DOCUMENTS)['uq_finance_original_sha256'])
            ||isset(self::keys($db,self::DOCUMENTS)['uq_finance_original_invoice'])
            ||isset(self::keys($db,self::INVOICES)['uq_finance_supplier_invoice']))
            throw new RuntimeException('NATIVE_SOURCE_PARTIAL_SCHEMA');
        foreach([self::INVOICES,self::DOCUMENTS,'office_finance_invoice_lines','office_finance_invoice_events'] as $table)
            if($db->query('SELECT 1 FROM '.$table.' LIMIT 1')->fetchColumn()!==false)
                throw new RuntimeException('NATIVE_SOURCE_LEGACY_REVIEW_REQUIRED');
        return 'PENDING';
    }

    private static function guard(PDO $db): void
    {
        if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
            ||$db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test')
            throw new RuntimeException('NATIVE_SOURCE_TEST_CLI_ONLY');
    }

    /** Caller holds the established migration lock and a verified private backup. */
    public static function install(PDO $db): void
    {
        if(self::plan($db)==='VERIFIED')return;
        foreach(self::statements() as $sql)$db->exec($sql);
        self::verifyStructure($db);
        $db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)')->execute([self::ID,self::checksum()]);
        self::requireVerified($db);
    }
}
