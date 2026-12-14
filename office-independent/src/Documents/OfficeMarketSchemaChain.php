<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

use PDO;
use RuntimeException;

require_once __DIR__.'/OfficeMarketMonitor.php';
require_once __DIR__.'/OfficeMarketMonitorSchema.php';
require_once __DIR__.'/OfficeMarketImpactFinance.php';

/** One explicit additive migration chain, shared by the central installer and the VPS plan/apply/verify route. */
final class OfficeMarketSchemaChain
{
    private static function steps():array{
        return [
            'MONITOR'=>[OfficeMarketMonitorSchema::class,OfficeMarketMonitor::MIGRATION,['office_market_imports','office_market_publications']],
            'INDEX'=>[OfficeMarketIndex::class,OfficeMarketIndex::MIGRATION,['office_market_index_revisions']],
            'REVIEW'=>[OfficeMarketReview::class,OfficeMarketReview::MIGRATION,['office_market_assessments','office_market_week_snapshots']],
            'IMPACT'=>[OfficeMarketImpact::class,OfficeMarketImpact::MIGRATION,['office_market_impact_proposals']],
            'FINANCE'=>[OfficeMarketImpactFinance::class,OfficeMarketImpactFinance::MIGRATION,['office_market_impact_finance']],
        ];
    }
    private static function access(PDO $db):void{
        if(PHP_SAPI!=='cli'||$db->inTransaction()||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','u213420663_office_test'],true))
            throw new RuntimeException('MARKET_CHAIN_TEST_ONLY');
        $db->query('SELECT migration_id,checksum FROM office_development_migrations WHERE 1=0');
    }
    private static function planUnlocked(PDO $db):array{
        $result=[];$pending=false;
        $ledger=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $table=$db->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        foreach(self::steps() as $key=>[$class,$id,$tables]){
            if(!$pending){
                $result[$key]=$class::migrate($db,false);
                if(!in_array($result[$key],['PENDING','VERIFIED'],true))throw new RuntimeException('MARKET_CHAIN_UNKNOWN_STATUS');
                $pending=$result[$key]!=='VERIFIED';
            }else{
                $ledger->execute([$id]);
                if($ledger->fetchColumn()!==false)throw new RuntimeException('MARKET_CHAIN_ORPHAN_LEDGER_'.$key);
                foreach($tables as $name){
                    $table->execute([$name]);
                    if($table->fetchColumn()!==false)throw new RuntimeException('MARKET_CHAIN_ORPHAN_TABLE_'.$key);
                }
                $result[$key]='PENDING';
            }
        }
        return $result;
    }
    public static function run(PDO $db,bool $apply=false):array{
        self::access($db);
        if((int)$db->query("SELECT GET_LOCK('office_market_schema_chain',0)")->fetchColumn()!==1)
            throw new RuntimeException('MARKET_CHAIN_BUSY');
        try{
            $result=self::planUnlocked($db);
            if($apply){
                foreach(self::steps() as $key=>[$class,$id,$tables]){
                    $result[$key]=$class::migrate($db,true);
                    if($result[$key]!=='VERIFIED')throw new RuntimeException('MARKET_CHAIN_APPLY_UNVERIFIED_'.$key);
                }
                $result=self::planUnlocked($db);
            }
            return $result;
        }finally{$db->query("SELECT RELEASE_LOCK('office_market_schema_chain')");}
    }
}
