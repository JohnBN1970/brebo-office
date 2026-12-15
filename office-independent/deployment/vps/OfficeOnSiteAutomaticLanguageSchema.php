<?php
declare(strict_types=1);

/** Additive derived-language queue; privileged caller owns lock, backup and DB identity. */
final class OfficeOnSiteAutomaticLanguageSchema
{
    public const ID='onsite-automatic-language-20261215-v1';
    public const SOURCE='schema/office-onsite-language-jobs.sql';
    public const BLOB='dd50c93a6214c9865c7570518cfa44565c99b258';
    private const TABLE='office_onsite_language_jobs';
    private static function query(PDO $db,string $sql,array $args=[]): PDOStatement {
        $q=$db->prepare($sql);$q->execute($args);return $q;
    }
    private static function source(string $root): array {
        $path=$root.'/'.self::SOURCE;
        if(!is_file($path)||is_link($path)||realpath($path)!==$path)throw new RuntimeException('LANGUAGE_SOURCE_UNSAFE');
        $sql=file_get_contents($path);
        if(!is_string($sql)||!hash_equals(self::BLOB,sha1('blob '.strlen($sql)."\0".$sql)))throw new RuntimeException('LANGUAGE_REVIEWED_SOURCE_CHANGED');
        $ddl=array_values(array_filter(array_map('trim',explode(';',preg_replace('/^--[^\n]*$/m','',$sql)))));
        if(count($ddl)!==1||!str_starts_with($ddl[0],'CREATE TABLE IF NOT EXISTS '.self::TABLE.' (')
            ||!str_ends_with($ddl[0],') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'))throw new RuntimeException('LANGUAGE_DDL_SCOPE');
        return ['checksum'=>hash('sha256',$sql),'ddl'=>$ddl[0]];
    }
    public static function verify(PDO $db): void {
        $cols=self::query($db,"SELECT c.COLUMN_NAME,c.COLUMN_TYPE,c.IS_NULLABLE,c.COLLATION_NAME,t.ENGINE,c.EXTRA
          FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
          WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME=? ORDER BY c.ORDINAL_POSITION",[self::TABLE])->fetchAll(PDO::FETCH_ASSOC);
        $expected=[
          'id'=>['bigint unsigned','NO'], 'report_event_id'=>['char(36)','YES'], 'office_message_id'=>['char(36)','YES'],
          'kind'=>["enum('report_text','report_voice','office_text')",'NO'], 'target_language'=>['varchar(8)','NO'],
          'status'=>["enum('pending','translated','uncertain','unsupported','failed','denied')",'NO'],
          'attempts'=>['tinyint unsigned','NO'], 'next_attempt_at'=>['timestamp','NO'], 'detected_languages'=>['varchar(512)','YES'],
          'transcript'=>['text','YES'], 'translated_text'=>['text','YES'], 'created_at'=>['timestamp','NO'], 'updated_at'=>['timestamp','NO']];
        $actual=[];
        foreach($cols as $c){
            if($c['ENGINE']!=='InnoDB')throw new RuntimeException('LANGUAGE_ENGINE');
            $actual[$c['COLUMN_NAME']]=[preg_replace('/\b(bigint|tinyint)\([0-9]+\)/','$1',strtolower($c['COLUMN_TYPE'])),$c['IS_NULLABLE']];
            if(in_array($c['COLUMN_NAME'],['report_event_id','office_message_id','target_language'],true)&&$c['COLLATION_NAME']!=='ascii_bin')throw new RuntimeException('LANGUAGE_COLLATION');
            if($c['COLUMN_NAME']==='id'&&!str_contains($c['EXTRA'],'auto_increment'))throw new RuntimeException('LANGUAGE_AUTO_INCREMENT');
        }
        if($actual!==$expected)throw new RuntimeException('LANGUAGE_COLUMNS');
        foreach(['PRIMARY'=>['id'],'uq_onsite_language_report'=>['report_event_id','kind','target_language'],'uq_onsite_language_message'=>['office_message_id','kind','target_language']] as $index=>$columns)
            if(self::query($db,'SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? AND NON_UNIQUE=0 AND SUB_PART IS NULL ORDER BY SEQ_IN_INDEX',[self::TABLE,$index])->fetchAll(PDO::FETCH_COLUMN)!==$columns)
                throw new RuntimeException('LANGUAGE_UNIQUE_KEY');
        $fk=self::query($db,"SELECT COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
          WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND REFERENCED_TABLE_SCHEMA=DATABASE() ORDER BY COLUMN_NAME",[self::TABLE])->fetchAll(PDO::FETCH_NUM);
        if($fk!==[['office_message_id','office_onsite_office_messages','message_id'],['report_event_id','office_onsite_project_reports','event_id']])throw new RuntimeException('LANGUAGE_FK');
        $checks=self::query($db,"SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_TYPE='CHECK' ORDER BY CONSTRAINT_NAME",[self::TABLE])->fetchAll(PDO::FETCH_COLUMN);
        if($checks!==['chk_onsite_language_attempts','chk_onsite_language_scope'])throw new RuntimeException('LANGUAGE_CHECKS');
    }
    public static function plan(PDO $db,string $root): array {
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')throw new RuntimeException('LANGUAGE_MYSQL_REQUIRED');
        foreach(['onsite-project-reports-20261210-v1'=>'schema/office-onsite-project-reports.sql','onsite-office-messages-20261214-v1'=>'schema/office-onsite-office-messages.sql'] as $id=>$path){
            $prior=self::query($db,'SELECT checksum FROM office_development_migrations WHERE migration_id=?',[$id])->fetchColumn();
            $source=$root.'/'.$path;
            if(!is_string($prior)||!is_file($source)||is_link($source)||!hash_equals($prior,(string)hash_file('sha256',$source)))throw new RuntimeException('LANGUAGE_PARENT_MIGRATION_REQUIRED');
        }
        $source=self::source($root);
        $previous=self::query($db,'SELECT checksum FROM office_development_migrations WHERE migration_id=?',[self::ID])->fetchColumn();
        $exists=(int)self::query($db,'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[self::TABLE])->fetchColumn();
        if($exists===0&&$previous===false)return ['status'=>'PENDING','checksum'=>$source['checksum']];
        if($exists!==1||!is_string($previous)||!hash_equals($source['checksum'],$previous))throw new RuntimeException('LANGUAGE_SCHEMA_REVIEW_REQUIRED');
        self::verify($db);return ['status'=>'VERIFIED','checksum'=>$source['checksum']];
    }
    public static function install(PDO $db,string $root): void {
        if(self::plan($db,$root)['status']==='VERIFIED')return;
        $source=self::source($root);$db->exec($source['ddl']);self::verify($db);
        self::query($db,'INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)',[self::ID,$source['checksum']]);
        if(self::plan($db,$root)['status']!=='VERIFIED')throw new RuntimeException('LANGUAGE_POST_INSTALL_UNVERIFIED');
    }
}
