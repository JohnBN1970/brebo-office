<?php
declare(strict_types=1);

namespace Brebo\Office\Dashboard;

use PDO;
use Brebo\Office\Crm\OfficeCrmOpportunityRepository;
use Brebo\Office\Crm\OfficeCrmScope;

require_once dirname(__DIR__).'/Crm/OfficeCrmOpportunityRepository.php';

/** Read-only commercial work queues, with the same scope as their existing landing pages. */
final class OfficeCommercialKpis
{
    private const QUOTES = " FROM office_quotations q
        JOIN office_crm_opportunities o ON o.id=q.opportunity_id
        JOIN office_crm_relations r ON r.id=o.relation_id
        WHERE o.status='open' AND o.stage IN ('prospect','opportunity','proposal','negotiation','onhold')
        AND q.status IN ('draft','approved','sent')
        AND EXISTS (SELECT 1 FROM office_quotation_versions v WHERE v.quotation_id=q.id AND v.version=q.version)";

    private static function enabled(string ...$flags): bool
    {
        foreach ($flags as $flag) if (getenv($flag)!=='enabled') return false;
        return true;
    }

    private static function crmReady(): bool
    {
        return getenv('OFFICE_BASE_PATH')==='/office-test'
            && getenv('OFFICE_CRM_AUTH_MODE')==='session_only'
            && self::enabled('OFFICE_TEST_CRM_ENABLED');
    }

    private static function account(PDO $db,string $actor): ?array
    {
        if (!ctype_digit($actor)||(int)$actor<1) return null;
        try {
            $q=$db->prepare('SELECT can_edit_crm FROM office_operator_accounts WHERE id=? AND active=1');
            $q->execute([$actor]);
            return $q->fetch(PDO::FETCH_ASSOC)?:null;
        } catch (\Throwable) {return null;}
    }

    public static function quotesReady(): bool
    {
        return self::crmReady() && self::enabled('OFFICE_CRM_OPPORTUNITIES_SCHEMA_VERIFIED',
            'OFFICE_QUOTATIONS_SCHEMA_VERIFIED','OFFICE_CRM_ORDER_QUOTATION_SCHEMA_VERIFIED');
    }

    private static function count(PDO $db,string $sql,array $args=[]): ?int
    {
        try {
            $q=$db->prepare($sql);$q->execute($args);$raw=$q->fetchColumn();
            return (is_int($raw)||is_string($raw))&&ctype_digit((string)$raw)
                && (float)$raw<=PHP_INT_MAX?(int)$raw:null;
        } catch (\Throwable) {return null;}
    }

    /** NULL means not available, never an inferred zero. Counts are not additive funnel stages. */
    public static function cards(PDO $db,string $actor,bool $calcVisible): array
    {
        if (!self::crmReady()||($account=self::account($db,$actor))===null) return [];
        $scope = new OfficeCrmScope($db);
        if (!$scope->hasCrmRead((int)$actor)) return [];
        $dealFilter = $scope->dealFilter((int)$actor);
        $leadFilter = $scope->leadFilter((int)$actor);
        $leadsReady=self::enabled('OFFICE_CRM_LEADS_SCHEMA_VERIFIED','OFFICE_CRM_SESSION_MODE','OFFICE_LOGIN_ENABLED');
        $dealsReady=self::enabled('OFFICE_CRM_OPPORTUNITIES_SCHEMA_VERIFIED');
        // The global Calc list exists only in collaboration mode, and is restricted to explicit grants.
        $calcReady=$calcVisible&&(int)$account['can_edit_crm']===1
            && self::enabled('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED');
        $quotesReady=self::quotesReady();
        $leads=$leadsReady?self::count($db,"SELECT COUNT(*) FROM office_crm_leads WHERE status='active'
            AND stage='new' AND converted_opportunity_id IS NULL AND (".$leadFilter.")"):null;
        $deals=null;
        if ($dealsReady) {
            $deals=self::count($db,
                "SELECT COUNT(*) FROM office_crm_opportunities o
                 JOIN office_crm_relations r ON r.id=o.relation_id
                 WHERE o.status='open'
                 AND o.stage IN ('prospect','opportunity','proposal','negotiation','onhold')
                 AND (".$dealFilter.")");
        }
        $calc=$calcReady?self::count($db,"SELECT COUNT(DISTINCT d.id) FROM office_calc_crm_drafts d
            JOIN office_crm_opportunities o ON o.id=d.opportunity_id
            JOIN office_operator_accounts creator ON creator.id=d.created_by
            WHERE d.project_id IS NULL AND o.status='open'
            AND o.stage IN ('prospect','opportunity','proposal','negotiation')
 AND (".$dealFilter.")
            AND (d.created_by=? OR EXISTS (SELECT 1 FROM office_calc_crm_draft_collaborators c
                WHERE c.draft_id=d.id AND c.operator_id=?))",[$actor,$actor]):null;
        $quotes=$quotesReady?self::count($db,'SELECT COUNT(DISTINCT q.id)'.self::QUOTES.' AND ('.$dealFilter.')'):null;
        return [
            ['id'=>'leads','label'=>'Nieuwe leads','value'=>$leads,'note'=>'Fase Nieuw · werkvoorraad','url'=>$leadsReady?'/office-test/crm/aanvragen?fase=new&resultaten=werkvoorraad&weergave=lijst':null],
            ['id'=>'deals','label'=>'Open deals','value'=>$deals,'note'=>'Inclusief on hold','url'=>$dealsReady?'/office-test/crm/verkoopkansen?view=list&scope=open':null],
            ['id'=>'calculations','label'=>'Calculaties','value'=>$calc,'note'=>'Eigen en gedeelde concepten','url'=>$calcReady?'/office-test/calculatie':null],
            ['id'=>'quotations','label'=>'Open offertes','value'=>$quotes,'note'=>'Concept · goedgekeurd · verzonden','url'=>$quotesReady?'/office-test/crm/verkoopkansen?view=offertes':null],
        ];
    }

    /** Existing CRM read scope; no quotation content or price is exposed here. */
    public static function openQuotations(PDO $db,string $actor,int $page): ?array
    {
        if (!self::quotesReady()||self::account($db,$actor)===null||$page<1||$page>1000000) return null;
        $scope = new OfficeCrmScope($db);
        $filter = ' AND ('.$scope->dealFilter((int)$actor).')';
        $count=self::count($db,'SELECT COUNT(DISTINCT q.id)'.self::QUOTES.$filter);
        if ($count===null) return null;
        $pageSize=50;$offset=($page-1)*$pageSize;
        try {
            $rows=$db->query('SELECT q.id,q.title,q.status,o.id AS deal_id,o.title AS deal_title'.self::QUOTES
                .$filter.' ORDER BY q.id DESC LIMIT '.$pageSize.' OFFSET '.$offset)->fetchAll(PDO::FETCH_ASSOC);
            return ['total'=>$count,'rows'=>$rows,'page'=>$page,'page_size'=>$pageSize];
        } catch (\Throwable) {return null;}
    }
}
