<?php
declare(strict_types=1);
namespace Brebo\Office\Finance\Center;

use PDO;
use RuntimeException;

/** Registered additive schema. Installation is CLI-only, never an HTTP side effect. */
final class PurchaseHourEvidenceSchema
{
    public const ID='finance-purchase-hour-evidence-20261214-v1';
    public const TABLE='office_finance_purchase_hour_evidence';
    public const ATTRIBUTIONS='office_finance_purchase_hour_attributions';

    public static function attribution(bool $sqlite=false): string
    {
        $id=$sqlite?'INTEGER':'BIGINT UNSIGNED';
        return 'CREATE TABLE IF NOT EXISTS '.self::ATTRIBUTIONS." (
            approved_hours_id $id NOT NULL PRIMARY KEY,
            supplier_id $id NOT NULL,
            supplier_identity_hash CHAR(64) NOT NULL,
            review_invoice_id $id NOT NULL,
            source_document_id $id NOT NULL,
            project_id $id NOT NULL,
            person_id $id NOT NULL,
            work_date DATE NOT NULL,
            approval_hash CHAR(64) NOT NULL,
            source_sha256 CHAR(64) NOT NULL,
            source_reference VARCHAR(255) NOT NULL,
            verified_by VARCHAR(128) NOT NULL,
            verified_at VARCHAR(32) NOT NULL,
            UNIQUE (source_sha256,source_reference)
        )".($sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    public static function evidence(bool $sqlite=false): string
    {
        $id=$sqlite?'INTEGER':'BIGINT UNSIGNED';
        return 'CREATE TABLE IF NOT EXISTS '.self::TABLE." (
            approved_hours_id $id NOT NULL PRIMARY KEY,
            posting_id $id NOT NULL,
            FOREIGN KEY (posting_id) REFERENCES office_finance_postings(id)
        )".($sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    public static function checksum(): string
    {
        return hash('sha256',self::attribution().";\n".self::evidence().";\n");
    }

    public static function tableExists(PDO $db,string $table): bool
    {
        $sql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
            ?"SELECT 1 FROM sqlite_master WHERE type='table' AND name=?"
            :"SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND TABLE_TYPE='BASE TABLE'";
        $q=$db->prepare($sql);$q->execute([$table]);return $q->fetchColumn()!==false;
    }

    private static function recorded(PDO $db): string|false
    {
        if (!self::tableExists($db,'office_development_migrations')) return false;
        $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $q->execute([self::ID]);$value=$q->fetchColumn();
        return $value===false?false:(string)$value;
    }

    /** Absent migration does not enable linkage. Never silently omit active legacy evidence. */
    public static function registered(PDO $db): bool
    {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite') return self::tableExists($db,self::TABLE);
        $present=self::tableExists($db,self::TABLE);
        $recorded=self::recorded($db);
        if ($recorded===false) {
            if ($present && $db->query('SELECT 1 FROM '.self::TABLE.' LIMIT 1')->fetchColumn()!==false)
                throw new \DomainException('Urenbewijs heeft een niet-geregistreerd schema; kostenreconciliatie vereist.');
            return false;
        }
        if (!hash_equals(self::checksum(),$recorded)||!$present||!self::tableExists($db,self::ATTRIBUTIONS))
            throw new \DomainException('Schema van leveranciersurenbewijs is niet geverifieerd.');
        return true;
    }

    private static function columns(PDO $db,string $table): array
    {
        $q=$db->prepare("SELECT c.COLUMN_NAME,c.COLUMN_TYPE,c.IS_NULLABLE,t.ENGINE
            FROM information_schema.COLUMNS c JOIN information_schema.TABLES t
              ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
            WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME=? AND t.TABLE_TYPE='BASE TABLE'
            ORDER BY c.ORDINAL_POSITION");
        $q->execute([$table]);$out=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            if($row['ENGINE']!=='InnoDB')throw new RuntimeException('HOUR_EVIDENCE_PARENT_ENGINE');
            $out[$row['COLUMN_NAME']]=[preg_replace('/\b(bigint|int)\([0-9]+\)/','$1',strtolower($row['COLUMN_TYPE'])),$row['IS_NULLABLE']];
        }
        return $out;
    }

    private static function uniqueKeys(PDO $db,string $table): array
    {
        $q=$db->prepare("SELECT INDEX_NAME,COLUMN_NAME,SUB_PART FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND NON_UNIQUE=0 ORDER BY INDEX_NAME,SEQ_IN_INDEX");
        $q->execute([$table]);$keys=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)
            $keys[$r['INDEX_NAME']][]=$r['SUB_PART']===null?$r['COLUMN_NAME']:'PREFIX';
        return $keys;
    }

    private static function guard(PDO $db): void
    {
        if(PHP_SAPI!=='cli'||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->inTransaction()
            ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','finance_hour_evidence_ci'],true))
            throw new RuntimeException('HOUR_EVIDENCE_TEST_CLI_REQUIRED');
    }

    public static function prerequisites(PDO $db): void
    {
        self::guard($db);
        $tables=[
            'office_development_migrations'=>['migration_id','checksum'],
            'office_finance_postings'=>['id','source_kind','status','booking_date'],
            'office_finance_invoices'=>['id','supplier_id','supplier_name','invoice_date','status'],
            'office_finance_invoice_lines'=>['id','invoice_id','office_project_id'],
            'office_finance_invoice_events'=>['invoice_id','event_type','operator_id','event_data'],
            'office_inzet_approved_hours'=>['id','project_id','person_id','work_date','approved_seconds','approved_at'],
            'office_inzet_actual_labour_costs'=>['approved_hours_id','project_id','person_id','work_date','amount_cents','approved_seconds'],
            'office_inzet_people'=>['id','display_name'],
            'office_operator_accounts'=>['id','active'],
            'office_project_memberships'=>['operator_id','project_id','permission'],
            'office_module_permissions'=>['operator_id','module','permission'],
            'office_test_site_administrators'=>['operator_id'],
            'office_documents'=>['id','original_id','original_filename','lifecycle_status'],
            'office_document_originals'=>['id','storage_key','sha256','byte_size','storage_provider'],
            'office_document_contexts'=>['document_id','context_type','context_id'],
        ];
        foreach($tables as $table=>$needed){
            $columns=self::columns($db,$table);
            if(array_diff($needed,array_keys($columns))!==[])throw new RuntimeException('HOUR_EVIDENCE_PREREQUISITE_'.$table);
            if(in_array($table,['office_finance_postings','office_finance_invoices','office_inzet_approved_hours','office_documents'],true)
                &&(($columns['id']??null)!==['bigint unsigned','NO']||!in_array(['id'],self::uniqueKeys($db,$table),true)))
                throw new RuntimeException('HOUR_EVIDENCE_PARENT_KEY_'.$table);
            if($table==='office_finance_invoices'&&($columns['supplier_id'][0]??null)!=='bigint unsigned')
                throw new RuntimeException('HOUR_EVIDENCE_SUPPLIER_ID_TYPE');
        }
    }

    public static function verify(PDO $db): void
    {
        self::guard($db);
        $big=['bigint unsigned','NO'];$hash=['char(64)','NO'];
        $expected=[
            self::ATTRIBUTIONS=>[
                'approved_hours_id'=>$big,'supplier_id'=>$big,'supplier_identity_hash'=>$hash,
                'review_invoice_id'=>$big,'source_document_id'=>$big,'project_id'=>$big,'person_id'=>$big,
                'work_date'=>['date','NO'],'approval_hash'=>$hash,'source_sha256'=>$hash,
                'source_reference'=>['varchar(255)','NO'],'verified_by'=>['varchar(128)','NO'],'verified_at'=>['varchar(32)','NO']
            ],
            self::TABLE=>['approved_hours_id'=>$big,'posting_id'=>$big],
        ];
        foreach($expected as $table=>$columns){
            if(self::columns($db,$table)!==$columns)throw new RuntimeException('HOUR_EVIDENCE_SCHEMA_COLUMNS');
            $keys=self::uniqueKeys($db,$table);
            if(($keys['PRIMARY']??null)!==['approved_hours_id'])throw new RuntimeException('HOUR_EVIDENCE_PRIMARY_KEY');
            if($table===self::ATTRIBUTIONS){
                if(count($keys)!==2||!in_array(['source_sha256','source_reference'],$keys,true))
                    throw new RuntimeException('HOUR_EVIDENCE_SOURCE_UNIQUE_KEY');
            }elseif(count($keys)!==1)throw new RuntimeException('HOUR_EVIDENCE_EXTRA_UNIQUE_KEY');
            $q=$db->prepare("SELECT k.COLUMN_NAME,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,r.DELETE_RULE,r.UPDATE_RULE
                FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                  ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME
                WHERE k.TABLE_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=?");
            $q->execute([$table]);$fks=$q->fetchAll(PDO::FETCH_ASSOC);
            if($table===self::ATTRIBUTIONS){if($fks!==[])throw new RuntimeException('HOUR_EVIDENCE_EXTRA_FOREIGN_KEY');}
            elseif(count($fks)!==1||$fks[0]['COLUMN_NAME']!=='posting_id'||$fks[0]['REFERENCED_TABLE_NAME']!=='office_finance_postings'
                ||$fks[0]['REFERENCED_COLUMN_NAME']!=='id'||!in_array($fks[0]['DELETE_RULE'],['RESTRICT','NO ACTION'],true)
                ||!in_array($fks[0]['UPDATE_RULE'],['RESTRICT','NO ACTION'],true))throw new RuntimeException('HOUR_EVIDENCE_POSTING_FOREIGN_KEY');
        }
    }

    /** Read-only preflight; partial or unregistered existing tables require manual review. */
    public static function plan(PDO $db): string
    {
        self::prerequisites($db);
        $a=self::tableExists($db,self::ATTRIBUTIONS);$e=self::tableExists($db,self::TABLE);$prior=self::recorded($db);
        if(!$a&&!$e&&$prior===false)return 'PENDING';
        if(!$a||!$e||$prior===false||!hash_equals(self::checksum(),$prior))
            throw new RuntimeException('HOUR_EVIDENCE_PARTIAL_OR_UNREGISTERED_SCHEMA');
        self::verify($db);
        return 'VERIFIED';
    }

    /** Caller holds the migration lock and a verified private database backup. */
    public static function install(PDO $db): void
    {
        if(self::plan($db)==='VERIFIED')return;
        foreach([self::attribution(),self::evidence()] as $ddl)
            $db->exec(str_replace('CREATE TABLE IF NOT EXISTS ','CREATE TABLE ',$ddl));
        self::verify($db);
        $db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)')->execute([self::ID,self::checksum()]);
        if(self::plan($db)!=='VERIFIED')throw new RuntimeException('HOUR_EVIDENCE_INSTALL_UNVERIFIED');
    }
}
