<?php
declare(strict_types=1);
// Run on the original SB Office host; report table counts only. No configuration or row data in output.
if(PHP_SAPI!=='cli'||$argc!==2||$argv[1]!=='--inventory-read-only')exit(2);
$db=null;$stage='locate';
try{
    $home=realpath((string)getenv('HOME'));
    if($home===false)throw new RuntimeException('HOME_UNAVAILABLE');
    $root=$home.'/domains/brebobv.nl/public_html/sboffice';
    $settingsFile=$root.'/web/sites/default/settings.php';
    if(!is_file($settingsFile)||!is_file($root.'/vendor/autoload.php'))throw new RuntimeException('SOURCE_NOT_ON_HOST');
    $stage='configuration';
    ob_start();
    try{
        require_once $root.'/vendor/autoload.php';
        $databases=[];$settings=[];$app_root=$root.'/web';$site_path='sites/default';
        if(!defined('DRUPAL_ROOT'))define('DRUPAL_ROOT',$app_root);
        require $settingsFile;
    }finally{ob_end_clean();}
    $options=$databases['default']['default']??null;
    if(!is_array($options)||($options['driver']??'')!=='mysql')throw new RuntimeException('SOURCE_CONFIGURATION_INVALID');
    $prefix=$options['prefix']??'';if(is_array($prefix))$prefix=$prefix['default']??null;
    $host=(string)($options['host']??'localhost');$name=(string)($options['database']??'');$port=(int)($options['port']??3306);
    if(!is_string($prefix)||!preg_match('/^[A-Za-z0-9_]{0,32}$/D',$prefix)||!preg_match('/^[A-Za-z0-9_.-]+$/D',$host)||!preg_match('/^[A-Za-z0-9_]+$/D',$name)||$port<1||$port>65535)throw new RuntimeException('SOURCE_CONFIGURATION_INVALID');
    $stage='connect';
    $db=new PDO('mysql:host='.$host.';port='.$port.';dbname='.$name.';charset=utf8mb4',(string)($options['username']??''),(string)($options['password']??''),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $db->exec('SET SESSION TRANSACTION READ ONLY');$db->beginTransaction();
    $metadata=$db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $stage='inventory';$results=[];$complete=true;
    foreach(['brebo_supplier','brebo_article','brebo_supplier_article','brebo_article_price','brebo_catalog_import','brebo_material_import_reviews']as$table){
        $metadata->execute([$prefix.$table]);$engine=$metadata->fetchColumn();
        if($engine===false){$results[]=$table.'=ABSENT';if($table!=='brebo_material_import_reviews')$complete=false;continue;}
        if($engine!=='InnoDB'){$results[]=$table.'=NON_TRANSACTIONAL';$complete=false;continue;}
        $results[]=$table.'='.(string)$db->query('SELECT COUNT(*) FROM '.chr(96).$prefix.$table.chr(96))->fetchColumn();
    }
    $db->rollBack();foreach($results as$line)echo $line,PHP_EOL;
    echo 'MATERIAL_LEGACY_SOURCE='.($complete?'INVENTORY_ONLY':'INCOMPLETE_INVENTORY'),PHP_EOL;
    echo "MATERIAL_LEGACY_SOURCE_WRITES=NONE\n";
    exit($complete?0:3);
}catch(Throwable $e){if($db instanceof PDO&&$db->inTransaction())$db->rollBack();echo 'MATERIAL_LEGACY_SOURCE=BLOCKED_'.strtoupper($stage),PHP_EOL;exit(4);}
