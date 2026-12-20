<?php
declare(strict_types=1);

/** Shared, read-only contract for the registered Calc migrations and privileged VPS preflight. */
final class OfficeCalcWorkbenchSchemaPlan
{
    public const FLAGS = ['OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED','OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED','OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED','OFFICE_CALC_AI_PROPOSALS_SCHEMA_VERIFIED','OFFICE_CALC_MARGIN_METHOD_SCHEMA_VERIFIED','OFFICE_CALC_PRINT_PROFILES_SCHEMA_VERIFIED','OFFICE_CALC_UNIT_CATALOG_SCHEMA_VERIFIED','OFFICE_CALC_LABOR_SCHEMA_VERIFIED','OFFICE_CALC_EXTERNAL_HISTORY_SCHEMA_VERIFIED','OFFICE_CALC_ORDERED_TAIL_SCHEMA_VERIFIED'];
    private const SOURCES = [
        'ordered_tail'=>['id'=>'calc-ordered-tail-20261218-v1','files'=>[
            'deployment/vps/sql/office-calc-ordered-tail-20261218.sql'=>'33cebff5711e880e20448d16e52a07716ac80f0718e01967eef94c100cb2d55f']],
        'external_labor'=>['id'=>'calc-external-labor-prerequisite-20261217-v1','files'=>[
            'deployment/vps/sql/office-calc-external-labor-20261217.sql'=>'8b85d999605b302f8922a591609976b5215e293e801938b6edaaf50d9731b1f7']],
        'external_history'=>['id'=>'calc-external-history-20261217-v1','files'=>[
            'deployment/vps/sql/office-calc-external-history-20261217.sql'=>'9d6ed2eb5c46517315ff9712f3274f973d4efffe7392afaa587a2f368cd0a0f4']],
        'commercial'=>['id'=>'calc-commercial-20261209-v1','files'=>[
            'deployment/vps/sql/office-calc-commercial-20261209.sql'=>'37797e5820a5686485f1f357a4e2d7c9c831e34a12c3782f53da0b7df2eda1ac']],
        'structure'=>['id'=>'calc-structure-20261209-v1','files'=>[
            'deployment/hostinger/sql/office-calc-version-headings.sql'=>'0884b2666941ae766bc396acebea5ec16940f1a030d73bf931b0f1da21bf8592',
            'deployment/vps/sql/office-calc-structure-20261209.sql'=>'50a74170f4afac9c47d31957ad2cc1be61db622ff2ce1259a3336c514477354e']],
        'ai_proposals'=>['id'=>'calc-ai-proposals-20261210-v1','files'=>[
            'schema/20261210_calc_ai_proposals.sql'=>'f843b78e2c3b28eccb2cda492aab878aeeac8252acc6b60fdea0101fe0171f6d']],
        'commercial_method'=>['id'=>'calc-commercial-method-20261210-v1','files'=>[
            'deployment/vps/sql/office-calc-commercial-method-20261210.sql'=>'2a00ac433417bd2edac76f6a5ba4e20c0edf47e26aaa9a6e9c104d2cac634e8f']],
        'print_profiles'=>['id'=>'calc-print-profiles-20261211-v1','files'=>[
            'deployment/vps/sql/office-calc-print-profiles-20261211.sql'=>'1a40c0f3ebd520d3c413ca1d5d2267f3d634bc4f613361c3b6879a9e15d3da7f']],
        'unit_catalog'=>['id'=>'calc-unit-catalog-20261212-v1','files'=>[
            'schema/office-calc-unit-catalog.sql'=>'e289a8bf5c566cc66536922cdd3b875e26d4000696adea081665cc06da735507']],
        'price_sources'=>['id'=>'calc-price-sources-20261215-v1','files'=>[
            'deployment/vps/sql/office-calc-price-sources-20261215.sql'=>'f79104cbdd92ed41b80f945eec34f73ec37f20dd4ae943211ec9da2614ac1d23']],
    ];
    private const TABLES = ['calculations','office_calc_external_version_sources','office_calc_unit_revisions','office_calc_print_profile_revisions','calculation_versions','calculation_lines','office_operator_accounts','office_development_migrations',
        'office_calc_recipe_commercial_overrides','office_calc_version_headings','office_calc_heading_line_links',
        'office_calc_ai_proposals','office_calc_ai_proposal_events','office_calc_line_commercial_overrides'];

    /** Reviewed bytes and existing registry IDs remain identical in both deployment environments. */
    public static function source(string $root, string $feature): array
    {
        if (!isset(self::SOURCES[$feature])) throw new RuntimeException('CALC_MIGRATION_FEATURE_UNKNOWN');
        $root=realpath($root);
        if (!is_string($root)) throw new RuntimeException('CALC_MIGRATION_SOURCE_MISSING');
        $definition=self::SOURCES[$feature];$parts=[];
        foreach ($definition['files'] as $relative=>$expected) {
            $path=$root.'/'.$relative;$actual=realpath($path);
            if (!is_string($actual) || $actual!==$path || is_link($path) || !is_file($path)) throw new RuntimeException('CALC_MIGRATION_SOURCE_UNSAFE');
            $sql=file_get_contents($path);
            if (!is_string($sql) || !hash_equals($expected,hash('sha256',$sql))) throw new RuntimeException('CALC_MIGRATION_REVIEWED_SOURCE_CHANGED');
            $parts[]=$sql;
        }
        $sql=implode("\n",$parts);
        $statements=array_values(array_filter(array_map('trim',explode(';',preg_replace('/^--[^\n]*$/m','',$sql)))));
        return ['id'=>$definition['id'],'checksum'=>hash('sha256',$sql),'statements'=>$statements,'files'=>array_keys($definition['files'])];
    }

    /** Reads schema metadata only; no business rows, credentials, DDL or registry writes. */
    public static function metadata(PDO $db): array
    {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql') throw new RuntimeException('CALC_SCHEMA_MYSQL_REQUIRED');
        $in=implode(',',array_fill(0,count(self::TABLES),'?'));
        $result=['tables'=>[],'columns'=>[],'indexes'=>[],'foreign_keys'=>[],'collations'=>[],'defaults'=>[],'extras'=>[],'delete_rules'=>[]];
        $q=$db->prepare('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.$in.')');$q->execute(self::TABLES);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$result['tables'][$row['TABLE_NAME']]=(string)$row['ENGINE'];
        $q=$db->prepare('SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLLATION_NAME,COLUMN_DEFAULT,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.$in.') ORDER BY TABLE_NAME,ORDINAL_POSITION');$q->execute(self::TABLES);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $table=$row['TABLE_NAME'];$column=$row['COLUMN_NAME'];
            $result['columns'][$table][$column]=['type'=>self::type((string)$row['COLUMN_TYPE']),'nullable'=>(string)$row['IS_NULLABLE']];
            $result['collations'][$table][$column]=$row['COLLATION_NAME'];$result['defaults'][$table][$column]=$row['COLUMN_DEFAULT'];$result['extras'][$table][$column]=$row['EXTRA'];
        }
        $q=$db->prepare('SELECT TABLE_NAME,INDEX_NAME,NON_UNIQUE,COLUMN_NAME,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.$in.') ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX');$q->execute(self::TABLES);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){$key=$row['TABLE_NAME'].'.'.$row['INDEX_NAME'];$result['indexes'][$key]['unique']=(int)$row['NON_UNIQUE']===0;$result['indexes'][$key]['columns'][]=$row['SUB_PART']===null?(string)$row['COLUMN_NAME']:'PREFIX_NOT_ALLOWED';}
        $q=$db->prepare('SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.$in.')');$q->execute(self::TABLES);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$result['foreign_keys'][$row['TABLE_NAME'].'.'.$row['COLUMN_NAME']]=$row['REFERENCED_TABLE_NAME'].'.'.$row['REFERENCED_COLUMN_NAME'];
        $q=$db->prepare('SELECT k.TABLE_NAME,k.COLUMN_NAME,r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME WHERE k.TABLE_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME IN ('.$in.')');$q->execute(self::TABLES);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$result['delete_rules'][$row['TABLE_NAME'].'.'.$row['COLUMN_NAME']]=$row['DELETE_RULE'];
        return $result;
    }

    private static function type(string $type): string
    {
        return preg_replace('/\b(bigint|tinyint|int)\([0-9]+\)/','$1',strtolower($type));
    }

    /** Pure metadata classification: missing additive objects are distinct from incompatible existing objects. */
    public static function feature(array $schema, string $feature): array
    {
        if (!isset(self::SOURCES[$feature])) throw new RuntimeException('CALC_MIGRATION_FEATURE_UNKNOWN');
        $errors=[];$actions=[];
        foreach ($feature==='ai_proposals'?[]:(in_array($feature,['print_profiles','unit_catalog'],true)?['office_operator_accounts']:['calculation_versions','calculation_lines','office_operator_accounts']) as $table) {
            if (($schema['tables'][$table]??'')!=='InnoDB') $errors[]='PREREQUISITE_TABLE_'.$table;
            if (($schema['columns'][$table]['id']??null)!==['type'=>'bigint unsigned','nullable'=>'NO']) $errors[]='PREREQUISITE_ID_'.$table;
            if (($schema['indexes'][$table.'.PRIMARY']??null)!==['unique'=>true,'columns'=>['id']]) $errors[]='PREREQUISITE_PRIMARY_'.$table;
        }
        if ($feature==='external_labor') {
            $table='calculation_lines';
            $definitions=[$table=>[
                'calc_labor_norm'=>['decimal(18,4)','YES'],
                'calc_labor_hours'=>['decimal(18,4)','YES'],
                'calc_labor_hourly_rate'=>['decimal(18,4)','YES'],
                'calc_labor_driver'=>['varchar(16)','YES'],
            ]];
            $additive=[$table=>array_keys($definitions[$table])];$indexes=[];$foreign=[];
            $present=array_intersect(array_keys($definitions[$table]),array_keys($schema['columns'][$table]??[]));
            if(count($present)!==0&&count($present)!==count($definitions[$table]))$errors[]='EXTERNAL_LABOR_PARTIAL_SCHEMA';
            foreach($present as $column) {
                if(!in_array($schema['defaults'][$table][$column]??null,[null,'NULL'],true)
                    ||($schema['extras'][$table][$column]??'')!=='')$errors[]='EXTERNAL_LABOR_DEFAULT_OR_GENERATED_'.$column;
            }
            foreach(['quantity','labour_unit_cost','material_unit_cost','equipment_unit_cost','subcontracting_unit_cost','other_unit_cost'] as $column)
                if(($schema['columns'][$table][$column]['type']??'')!=='decimal(18,4)')$errors[]='EXTERNAL_LABOR_PARENT_'.$column;
            if(($schema['columns'][$table]['source_details']['type']??'')!=='text')$errors[]='EXTERNAL_LABOR_PARENT_SOURCE_DETAILS';
        } elseif ($feature==='external_history') {
            $table='office_calc_external_version_sources';
            $definitions=[$table=>[
                'version_id'=>['bigint unsigned','NO'],'calculation_id'=>['bigint unsigned','NO'],
                'source_sha256'=>['char(64)','NO'],'source_manifest_sha256'=>['char(64)','NO'],
                'modified_at_utc'=>['varchar(27)','NO'],'modified_origin'=>['varchar(24)','NO'],
                'mapping_version'=>['varchar(64)','NO'],'review_sha256'=>['char(64)','NO'],
                'commercial_json'=>['longtext','NO'],'commercial_sha256'=>['char(64)','NO'],
                'reviewed_by'=>['bigint unsigned','NO'],'confirmed_by'=>['bigint unsigned','YES'],
                'confirmed_at'=>['datetime','YES'],'confirmed_rows_sha256'=>['char(64)','YES'],'created_at'=>['datetime','NO'],
            ]];
            $additive=[];
            $indexes=[$table.'.PRIMARY'=>['unique'=>true,'columns'=>['version_id']],
                $table.'.uq_external_calc_source'=>['unique'=>true,'columns'=>['calculation_id','source_sha256']],
                $table.'.ix_external_calc_date'=>['unique'=>false,'columns'=>['calculation_id','modified_at_utc']]];
            $foreign=[$table.'.version_id'=>'calculation_versions.id',$table.'.calculation_id'=>'calculations.id',
                $table.'.reviewed_by'=>'office_operator_accounts.id',$table.'.confirmed_by'=>'office_operator_accounts.id'];
            if(($schema['tables']['calculations']??'')!=='InnoDB'
                ||($schema['columns']['calculations']['id']??null)!==['type'=>'bigint unsigned','nullable'=>'NO']
                ||($schema['indexes']['calculations.PRIMARY']??null)!==['unique'=>true,'columns'=>['id']])
                $errors[]='EXTERNAL_HISTORY_CANONICAL_CALCULATION';
            foreach(['calculations'=>['office_calculation_id','status'],
                'calculation_versions'=>['calculation_id','version_no','status','direct_cost','sales_price'],
                'calculation_lines'=>['version_id','source_details']] as $parent=>$fields)
                foreach($fields as $field)if(!isset($schema['columns'][$parent][$field]))$errors[]='EXTERNAL_HISTORY_PARENT_'.$parent.'_'.$field;
            if(($schema['columns']['calculation_versions']['status']['type']??'')!=='varchar(24)'
                ||($schema['columns']['calculation_versions']['direct_cost']['type']??'')!=='decimal(22,8)'
                ||($schema['columns']['calculation_versions']['sales_price']['type']??'')!=='decimal(22,8)')
                $errors[]='EXTERNAL_HISTORY_REVISION_TYPES';
            if(isset($schema['tables'][$table])){
                if(array_keys($schema['columns'][$table]??[])!==array_keys($definitions[$table]))$errors[]='EXTERNAL_HISTORY_COLUMN_SHAPE';
                foreach(['source_sha256','source_manifest_sha256','modified_at_utc','review_sha256','commercial_sha256','confirmed_rows_sha256'] as $column)
                    if(($schema['collations'][$table][$column]??null)!=='ascii_bin')$errors[]='EXTERNAL_HISTORY_COLLATION_'.$column;
                foreach($foreign as $key=>$target)
                    if(!in_array($schema['delete_rules'][$key]??null,['RESTRICT','NO ACTION'],true))$errors[]='EXTERNAL_HISTORY_DELETE_RULE_'.$key;
                $actualForeign=array_filter($schema['foreign_keys'],static fn($key)=>str_starts_with($key,$table.'.'),ARRAY_FILTER_USE_KEY);
                if(array_diff_key($actualForeign,$foreign)!==[])$errors[]='EXTERNAL_HISTORY_EXTRA_FOREIGN_KEY';
            }
        } elseif ($feature==='price_sources') {
            $table='calculation_lines';
            $definitions=[$table=>[
                'price_source_type'=>["enum('manual','article','recipe','supplier_quote')",'NO'],
                'office_source_id'=>['varchar(128)','YES'],
                'source_reference'=>['varchar(255)','YES'],
                'source_supplier'=>['varchar(255)','YES'],
                'source_unit_price'=>['decimal(19,4)','YES'],
                'source_price_date'=>['date','YES'],
                'source_document_id'=>['varchar(128)','YES'],
                'source_details'=>['text','YES'],
            ]];
            $additive=[$table=>array_keys($definitions[$table])];
            $indexes=[];$foreign=[];
        } elseif ($feature==='unit_catalog') {
            $table='office_calc_unit_revisions';
            $definitions=[$table=>[
                'unit_code'=>['varchar(32)','NO'],'revision'=>['int unsigned','NO'],
                'label'=>['varchar(100)','NO'],'active'=>['tinyint unsigned','NO'],
                'created_by'=>['bigint unsigned','NO'],'reason'=>['varchar(255)','NO'],'created_at'=>['datetime','NO']]];
            $additive=[];
            $indexes=[$table.'.PRIMARY'=>['unique'=>true,'columns'=>['unit_code','revision']]];
            $foreign=[$table.'.created_by'=>'office_operator_accounts.id'];
            if(isset($schema['tables'][$table])){
                if(($schema['collations'][$table]['unit_code']??null)!=='ascii_bin')$errors[]='UNIT_CODE_COLLATION';
                if(!in_array($schema['delete_rules'][$table.'.created_by']??null,['RESTRICT','NO ACTION'],true))$errors[]='UNIT_HISTORY_DELETE_RULE';
                if(array_diff(array_keys($schema['columns'][$table]??[]),array_keys($definitions[$table]))!==[])$errors[]='UNIT_EXPERIMENTAL_COLUMNS';
            }
        } elseif ($feature==='print_profiles') {
            $table='office_calc_print_profile_revisions';
            $definitions=[$table=>[
                'profile_key'=>['char(32)','NO'],'revision'=>['int unsigned','NO'],'label'=>['varchar(100)','NO'],
                'show_details'=>['tinyint unsigned','NO'],'columns_mask'=>['int unsigned','NO'],'show_notes'=>['tinyint unsigned','NO'],
                'created_by'=>['bigint unsigned','NO'],'reason'=>['varchar(255)','NO'],'created_at'=>['datetime','NO']]];
            $additive=[];
            $indexes=[$table.'.PRIMARY'=>['unique'=>true,'columns'=>['profile_key','revision']]];
            $foreign=[$table.'.created_by'=>'office_operator_accounts.id'];
            if(isset($schema['tables'][$table])){
                if(($schema['collations'][$table]['profile_key']??null)!=='ascii_bin')$errors[]='PRINT_PROFILE_KEY_COLLATION';
                if(!in_array($schema['delete_rules'][$table.'.created_by']??null,['RESTRICT','NO ACTION'],true))$errors[]='PRINT_PROFILE_HISTORY_DELETE_RULE';
                if(array_diff(array_keys($schema['columns'][$table]??[]),array_keys($definitions[$table]))!==[])$errors[]='PRINT_PROFILE_EXPERIMENTAL_COLUMNS';
            }
        } elseif ($feature==='commercial') {
            $definitions=[
                'calculation_versions'=>['general_cost_pct'=>['decimal(10,4)','NO'],'risk_pct'=>['decimal(10,4)','NO'],'profit_pct'=>['decimal(10,4)','NO'],
                    'commercial_adjustment'=>['decimal(18,4)','NO'],'sales_price'=>['decimal(22,8)','YES']],
                'office_calc_recipe_commercial_overrides'=>['version_id'=>['bigint unsigned','NO'],'recipe_instance_id'=>['varchar(32)','NO'],
                    'ak_pct'=>['decimal(5,2)','YES'],'risk_pct'=>['decimal(5,2)','YES'],'profit_pct'=>['decimal(5,2)','YES'],
                    'updated_by'=>['bigint unsigned','NO'],'updated_at'=>['datetime','NO']],
            ];
            $additive=['calculation_versions'=>array_keys($definitions['calculation_versions'])];
            $indexes=['office_calc_recipe_commercial_overrides.PRIMARY'=>['unique'=>true,'columns'=>['version_id','recipe_instance_id']]];
            $foreign=['office_calc_recipe_commercial_overrides.version_id'=>'calculation_versions.id','office_calc_recipe_commercial_overrides.updated_by'=>'office_operator_accounts.id'];
        } elseif ($feature==='ordered_tail') {
            $table='calculation_versions';$column='ordered_tail_draft_json';
            $definitions=[$table=>[$column=>['longtext','YES']]];
            $additive=[$table=>[$column]];$indexes=[];$foreign=[];
            if(isset($schema['columns'][$table][$column])&&
                (!in_array($schema['defaults'][$table][$column]??null,[null,'NULL'],true)||
                ($schema['extras'][$table][$column]??'')!==''))$errors[]='ORDERED_TAIL_DEFAULT_OR_GENERATED';
        } elseif ($feature==='commercial_method') {
            if (($schema['tables']['office_calc_recipe_commercial_overrides']??'')!=='InnoDB') {
                $errors[]='COMMERCIAL_OVERRIDE_PREREQUISITE_MISSING';
            }
            $definitions=[
                'calculation_versions'=>[
                    'commercial_method'=>["enum('tail_costs','single_margin')",'NO'],
                    'single_margin_pct'=>['decimal(10,4)','NO']],
                'office_calc_recipe_commercial_overrides'=>['margin_pct'=>['decimal(5,2)','YES']],
                'office_calc_line_commercial_overrides'=>[
                    'version_id'=>['bigint unsigned','NO'],'calculation_line_id'=>['bigint unsigned','NO'],
                    'ak_pct'=>['decimal(5,2)','YES'],'risk_pct'=>['decimal(5,2)','YES'],
                    'profit_pct'=>['decimal(5,2)','YES'],'margin_pct'=>['decimal(5,2)','YES'],
                    'updated_by'=>['bigint unsigned','NO'],'updated_at'=>['datetime','NO']],
            ];
            $additive=['calculation_versions'=>array_keys($definitions['calculation_versions']),
                'office_calc_recipe_commercial_overrides'=>['margin_pct']];
            $indexes=['office_calc_line_commercial_overrides.PRIMARY'=>
                ['unique'=>true,'columns'=>['version_id','calculation_line_id']]];
            $foreign=[
                'office_calc_line_commercial_overrides.version_id'=>'calculation_versions.id',
                'office_calc_line_commercial_overrides.calculation_line_id'=>'calculation_lines.id',
                'office_calc_line_commercial_overrides.updated_by'=>'office_operator_accounts.id'];
            if (isset($schema['columns']['calculation_versions']['commercial_method'])
                && trim((string)($schema['defaults']['calculation_versions']['commercial_method']??''),"'")!=='tail_costs') {
                $errors[]='COMMERCIAL_METHOD_DEFAULT_MUST_BE_TAIL';
            }
            if (isset($schema['tables']['office_calc_line_commercial_overrides'])) {
                foreach (['version_id','calculation_line_id'] as $column) {
                    if (($schema['delete_rules']['office_calc_line_commercial_overrides.'.$column]??null)!=='CASCADE') {
                        $errors[]='LINE_OVERRIDE_DELETE_RULE_'.$column;
                    }
                }
            }
        } elseif ($feature==='structure') {
            $definitions=[
                'office_calc_version_headings'=>['id'=>['bigint unsigned','NO'],'version_id'=>['bigint unsigned','NO'],
                    'code_system'=>["enum('nlsfb','stabu','free')",'NO'],'heading_code'=>['varchar(40)','NO'],'title'=>['varchar(200)','NO'],
                    'sort_order'=>['int unsigned','NO'],'created_at'=>['datetime','NO'],'parent_heading_id'=>['bigint unsigned','YES']],
                'office_calc_heading_line_links'=>['heading_id'=>['bigint unsigned','NO'],'calculation_line_id'=>['bigint unsigned','NO']],
            ];
            $additive=['office_calc_version_headings'=>['parent_heading_id']];
            $indexes=[
                'office_calc_version_headings.PRIMARY'=>['unique'=>true,'columns'=>['id']],
                'office_calc_version_headings.uq_calc_heading_code'=>['unique'=>true,'columns'=>['version_id','code_system','heading_code']],
                'office_calc_version_headings.ix_calc_heading_sort'=>['unique'=>false,'columns'=>['version_id','sort_order','id']],
                'office_calc_version_headings.ix_calc_heading_parent'=>['unique'=>false,'columns'=>['version_id','parent_heading_id','sort_order','id']],
                'office_calc_heading_line_links.PRIMARY'=>['unique'=>true,'columns'=>['calculation_line_id']],
                'office_calc_heading_line_links.ix_calc_heading_line'=>['unique'=>false,'columns'=>['heading_id','calculation_line_id']],
            ];
            $foreign=['office_calc_version_headings.version_id'=>'calculation_versions.id',
                'office_calc_heading_line_links.heading_id'=>'office_calc_version_headings.id','office_calc_heading_line_links.calculation_line_id'=>'calculation_lines.id'];
        } else {
            $definitions=[
                'office_calc_ai_proposals'=>['id'=>['char(32)','NO'],'batch_id'=>['char(32)','NO'],'draft_id'=>['bigint unsigned','NO'],
                    'revision_token'=>['char(64)','NO'],'proposal_kind'=>["enum('line','recipe','advice')",'NO'],
                    'payload_json'=>['mediumtext','NO'],'payload_sha256'=>['char(64)','NO'],'context_json'=>['mediumtext','NO'],
                    'context_sha256'=>['char(64)','NO'],'advice_text'=>['text','NO'],'requested_by'=>['bigint unsigned','NO'],
                    'created_at'=>['datetime(6)','NO'],'status'=>["enum('pending','applied','rejected')",'NO'],
                    'reviewed_json'=>['mediumtext','YES'],'reviewed_by'=>['bigint unsigned','YES'],'reviewed_at'=>['datetime(6)','YES'],
                    'review_reason'=>['varchar(1000)','YES'],'applied_at'=>['datetime(6)','YES'],'applied_revision'=>['char(64)','YES']],
                'office_calc_ai_proposal_events'=>['id'=>['bigint unsigned','NO'],'proposal_id'=>['char(32)','NO'],
                    'event_type'=>["enum('created','accepted','adjusted','rejected','applied')",'NO'],'actor_id'=>['bigint unsigned','NO'],
                    'event_at'=>['datetime(6)','NO'],'details'=>['mediumtext','NO']],
            ];
            $additive=[];
            $indexes=[
                'office_calc_ai_proposals.PRIMARY'=>['unique'=>true,'columns'=>['id']],
                'office_calc_ai_proposals.idx_calc_ai_draft'=>['unique'=>false,'columns'=>['draft_id','status']],
                'office_calc_ai_proposals.idx_calc_ai_batch'=>['unique'=>false,'columns'=>['batch_id']],
                'office_calc_ai_proposal_events.PRIMARY'=>['unique'=>true,'columns'=>['id']],
                'office_calc_ai_proposal_events.idx_ai_event_proposal'=>['unique'=>false,'columns'=>['proposal_id','id']],
            ];
            $foreign=['office_calc_ai_proposal_events.proposal_id'=>'office_calc_ai_proposals.id'];
            $present=array_intersect(array_keys($definitions),array_keys($schema['tables']));
            if(count($present)===1)$errors[]='AI_PROPOSAL_PARTIAL_SCHEMA_REQUIRES_REVIEW';
            foreach($present as $table){
                if(array_diff(array_keys($schema['columns'][$table]??[]),array_keys($definitions[$table]))!==[])$errors[]='AI_PROPOSAL_EXPERIMENTAL_COLUMNS_'.$table;
                foreach($definitions[$table] as $column=>[$type,$_])if(str_starts_with($type,'char(')&&($schema['collations'][$table][$column]??null)!=='ascii_bin')$errors[]='COLLATION_'.$table.'_'.$column;
            }
            if(isset($schema['tables']['office_calc_ai_proposals'])&&trim((string)($schema['defaults']['office_calc_ai_proposals']['status']??''),"'")!=='pending')$errors[]='AI_PROPOSAL_STATUS_DEFAULT';
            if(isset($schema['tables']['office_calc_ai_proposal_events'])){
                if(!str_contains((string)($schema['extras']['office_calc_ai_proposal_events']['id']??''),'auto_increment'))$errors[]='AI_EVENT_ID_AUTO_INCREMENT';
                if(!in_array($schema['delete_rules']['office_calc_ai_proposal_events.proposal_id']??null,['RESTRICT','NO ACTION'],true))$errors[]='AI_EVENT_HISTORY_DELETE_RULE';
            }
        }
        foreach($definitions as $table=>$columns){
            if(!isset($schema['tables'][$table])){
                if($table==='calculation_versions')$errors[]='MISSING_CANONICAL_VERSIONS';
                else $actions[]='CREATE_TABLE_'.$table;
                continue;
            }
            if($schema['tables'][$table]!=='InnoDB')$errors[]='ENGINE_'.$table;
            foreach($columns as $name=>[$type,$nullable]){
                $actual=$schema['columns'][$table][$name]??null;
                if($actual===null&&in_array($name,$additive[$table]??[],true))$actions[]='ADD_COLUMN_'.$table.'_'.$name;
                elseif($actual!==['type'=>$type,'nullable'=>$nullable])$errors[]='COLUMN_'.$table.'_'.$name;
            }
        }
        foreach($indexes as $key=>$expected){
            [$table]=explode('.',$key,2);
            if(!isset($schema['tables'][$table]))continue;
            $actual=$schema['indexes'][$key]??null;
            if($actual===null&&$key==='office_calc_version_headings.ix_calc_heading_parent')$actions[]='ADD_INDEX_'.$key;
            elseif($actual!==$expected)$errors[]='INDEX_'.$key;
        }
        foreach($foreign as $key=>$target){
            [$table]=explode('.',$key,2);
            if(isset($schema['tables'][$table])&&($schema['foreign_keys'][$key]??null)!==$target)$errors[]='FOREIGN_KEY_'.$key;
        }
        return ['status'=>$errors!==[]?'BLOCKED':($actions!==[]?'PENDING':'READY'),'errors'=>$errors,'actions'=>$actions];
    }

    public static function verify(PDO $db, string $feature): void
    {
        $state=self::feature(self::metadata($db),$feature);
        if($state['status']!=='READY')throw new RuntimeException('CALC_'.strtoupper($feature).'_SCHEMA_NOT_VERIFIED');
        if($feature==='external_history'){
            if(self::feature(self::metadata($db),'external_labor')['status']!=='READY')throw new RuntimeException('CALC_EXTERNAL_LABOR_SCHEMA_NOT_VERIFIED');
            // Preserve the original exact FK-set contract, including duplicate or cross-schema references.
            $q=$db->query("SELECT COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME,
                (REFERENCED_TABLE_SCHEMA=DATABASE()) AS local_schema
                FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_calc_external_version_sources'
                  AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY COLUMN_NAME");
            $foreign=$q->fetchAll(PDO::FETCH_ASSOC);
            $expected=['calculation_id'=>'calculations','confirmed_by'=>'office_operator_accounts','reviewed_by'=>'office_operator_accounts','version_id'=>'calculation_versions'];
            if(array_column($foreign,'COLUMN_NAME')!==array_keys($expected))throw new RuntimeException('CALC_EXTERNAL_HISTORY_FK_SET');
            foreach($foreign as $fk)if($fk['REFERENCED_TABLE_NAME']!==$expected[$fk['COLUMN_NAME']]
                ||$fk['REFERENCED_COLUMN_NAME']!=='id'||(int)$fk['local_schema']!==1)
                throw new RuntimeException('CALC_EXTERNAL_HISTORY_FK_TARGET');
        }
        if($feature==='structure'&&$db->query('SELECT 1 FROM office_calc_version_headings h LEFT JOIN office_calc_version_headings p ON p.id=h.parent_heading_id WHERE h.parent_heading_id IS NOT NULL AND (p.id IS NULL OR p.version_id<>h.version_id) LIMIT 1')->fetchColumn())throw new RuntimeException('CALC_STRUCTURE_PARENT_IDENTITY_MISMATCH');
    }

    /** Only fixed feature flags are parsed; no raw FPM values or secrets enter the report. */
    public static function flags(string $pool): array
    {
        $values=[];
        foreach([...self::FLAGS,'OFFICE_CRM_DEAL_MULTI_CALC_SCHEMA_VERIFIED'] as $flag){
            $count=preg_match_all('/^\s*env\['.preg_quote($flag,'/').'\]\s*=\s*(.*?)\s*$/m',$pool,$matches);
            if($count>1)throw new RuntimeException('CALC_DUPLICATE_POOL_FLAG');
            $value=$count===0?'unset':trim($matches[1][0]);
            if($count!==0){
                if(preg_match('/^([\"\x27])(enabled|disabled)\1$/D',$value,$quoted))$value=$quoted[2];
                elseif(!in_array($value,['enabled','disabled'],true))throw new RuntimeException('CALC_INVALID_POOL_FLAG');
            }
            $values[$flag]=$value;
        }
        return $values;
    }

    /** Old single-draft and declared multi-draft schemas have different, explicit index contracts. */
    public static function draftIndexes(array $indexes, bool $multi): array
    {
        $uniqueOpportunity=false;$lookup=false;$uniqueCalculation=false;
        foreach($indexes as $index){
            if(($index['columns']??[])===['opportunity_id']){if($index['unique']??false)$uniqueOpportunity=true;else $lookup=true;}
            if(($index['columns']??[])===['calculation_id']&&($index['unique']??false))$uniqueCalculation=true;
        }
        return ['CRM_DRAFT_UNIQUE_OPPORTUNITY'=>$multi?!$uniqueOpportunity:$uniqueOpportunity,
            'CRM_DRAFT_MULTI_LOOKUP'=>$multi?$lookup:true,'CRM_DRAFT_UNIQUE_CALC_ID'=>$uniqueCalculation];
    }

    /** Registry/source/schema report, usable by the root-only entry point without changing the database. */
    public static function plan(PDO $db, string $root, array $features=['commercial','structure']): array
    {
        $schema=self::metadata($db);$result=[];
        $registryReady=isset($schema['columns']['office_development_migrations']['migration_id'],$schema['columns']['office_development_migrations']['checksum'])
            && ($schema['tables']['office_development_migrations']??'')==='InnoDB'
            && ($schema['indexes']['office_development_migrations.PRIMARY']??null)===['unique'=>true,'columns'=>['migration_id']];
        foreach($features as $feature){
            $source=self::source($root,$feature);$state=self::feature($schema,$feature);
            $previous=false;
            if($registryReady){$q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');$q->execute([$source['id']]);$previous=$q->fetchColumn();}
            else $state['errors'][]='MIGRATION_REGISTRY_MISSING';
            if($feature==='external_history'){
                // A combined plan may provision the labor predecessor first;
                // a standalone history apply must see the registered parent.
                $labor=$result['external_labor']??self::plan($db,$root,['external_labor'])['external_labor'];
                if($labor['status']!=='READY'&&!(isset($result['external_labor'])&&in_array($labor['status'],['PENDING','REGISTER_EXISTING'],true)))
                    $state['errors'][]='EXTERNAL_LABOR_PREREQUISITE_NOT_REGISTERED';
                if($previous===false&&isset($schema['tables']['office_calc_external_version_sources']))
                    $state['errors'][]='EXTERNAL_HISTORY_UNREGISTERED_TABLE_REQUIRES_REVIEW';
            }
            if($previous!==false&&!hash_equals((string)$previous,$source['checksum']))$state['errors'][]='MIGRATION_CHECKSUM_CHANGED';
            if($previous!==false&&$state['actions']!==[])$state['errors'][]='REGISTERED_SCHEMA_DRIFT';
            if($state['status']==='READY'){
                try{self::verify($db,$feature);}catch(RuntimeException){$state['errors'][]='EXISTING_SCHEMA_INTEGRITY';}
            }
            if($state['errors']!==[])$state['status']='BLOCKED';
            elseif($previous===false&&$state['status']==='READY')$state['status']='REGISTER_EXISTING';
            $result[$feature]=$state+['migration_id'=>$source['id'],'checksum'=>$source['checksum'],'registered'=>$previous!==false];
        }
        return $result;
    }
}
