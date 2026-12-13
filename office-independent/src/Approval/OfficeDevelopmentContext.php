<?php
declare(strict_types=1);

namespace Brebo\Office\Approval;

/** Static screen identities only. No raw URLs, query strings, records or browser DOM. */
final class OfficeDevelopmentContext
{
    public const PAGES=[
        'home'=>['Algemeen','Mijn werkplek','/office-test/'],
        'dashboard'=>['Algemeen','Mijn dashboard','/office-test/mijn-dashboard'],
        'leads'=>['CRM','Leads','/office-test/crm/aanvragen'],
        'lead-detail'=>['CRM','Leaddossier','/office-test/crm/aanvragen/detail'],
        'lead-edit'=>['CRM','Lead bewerken','/office-test/crm/aanvragen/bewerken'],
        'deals'=>['CRM','Deals','/office-test/crm/verkoopkansen'],
        'deal-new'=>['CRM','Nieuwe Deal','/office-test/crm/verkoopkansen/nieuw'],
        'relations'=>['CRM','Relaties','/office-test/crm/relaties'],
        'relation-detail'=>['CRM','Relatiedossier','/office-test/crm/relaties/detail'],
        'relation-new'=>['CRM','Nieuwe relatie','/office-test/crm/relaties/nieuw'],
        'calc'=>['Calculatie','Calculatiewerkbank','/office-test/calculatie'],
        'calc-collab'=>['Calculatie','Calculatie samenwerken','/office-test/calculatie/samenwerken'],
        'projects'=>['Projecten','Projecten','/office-test/projecten'],
        'project-detail'=>['Projecten','Projectdossier','/office-test/projecten/detail'],
        'project-manager'=>['Projecten','Projectmanager','/office-test/projecten/projectmanager'],
        'buildings'=>['Projecten','Gebouwen','/office-test/gebouwen'],
        'work-packages'=>['Projecten','Werkpakketten','/office-test/projecten/werkpakketten'],
        'onsite-reports'=>['Inzet en OnSite','OnSite-meldingen','/office-test/projecten/onsite-meldingen'],
        'personnel'=>['Inzet en OnSite','Medewerkers','/office-test/personeel/medewerkers'],
        'personnel-detail'=>['Inzet en OnSite','Medewerkerdossier','/office-test/personeel/medewerkers/detail'],
        'presence'=>['Inzet en OnSite','Aanwezigheid','/office-test/inzet/aanwezigheid'],
        'hours'=>['Inzet en OnSite','Uren beoordelen','/office-test/inzet/onsite/uren-beoordelen'],
        'project-map'=>['Inzet en OnSite','Projectkaart','/office-test/inzet/projectkaart'],
        'import-review'=>['Inzet en OnSite','Importcontrole','/office-test/inzet/importcontrole'],
        'finance'=>['FinanceCenter','FinanceCenter','/office-test/finance'],
        'sales'=>['FinanceCenter','Verkoopfacturen','/office-test/finance/verkoop'],
        'finance-admin'=>['FinanceCenter','Financiële administratie','/office-test/finance/administratie'],
        'payments'=>['FinanceCenter','Bank','/office-test/finance/betaalcentrum'],
        'invoice'=>['FinanceCenter','Factuur','/office-test/finance/factuur'],
        'finance-dossier'=>['FinanceCenter','Financieel dossier','/office-test/finance/dossier'],
        'mjop'=>['MJOP en DMJOP','MJOP / DMJOP','/office-test/onderhoud'],
        'report-studio'=>['Rapportage','Rapportagestudio','/office-test/rapportagestudio'],
        'documents'=>['Documenten en e-mail','Documenten','/office-test/documenten'],
        'mail'=>['Documenten en e-mail','E-mail','/office-test/email'],
        'mail-review'=>['Documenten en e-mail','Mailcontrole','/office-test/mail/controle'],
        'materials'=>['Materialen en voorraad','Materialen en prijzen','/office-test/materialen'],
        'stock'=>['Materialen en voorraad','Voorraad','/office-test/resources/voorraad'],
        'marketing'=>['Algemeen','Marketing','/office-test/marketing'],
        'marketing-content'=>['Algemeen','Marketingcontent','/office-test/marketing/content'],
        'marketing-campaigns'=>['Algemeen','Campagnes','/office-test/marketing/campagnes'],
        'quality'=>['Projecten','Kwaliteit','/office-test/kwaliteit'],
        'risks'=>['Projecten','Risico’s','/office-test/risicos'],
        'procurement'=>['Projecten','Inkoop','/office-test/inkoop'],
        'knowledge'=>['Beheer','AI & Kennismodel','/office-test/beheer/ai-kennis'],
        'settings'=>['Beheer','Instellingen','/office-test/instellingen'],
        'acceptance'=>['Beheer','Test- en acceptatiecentrum','/office-test/instellingen/acceptatie'],
        'diagnostics'=>['Beheer','Systeemdiagnostiek','/office-test/instellingen/systeemdiagnostiek'],
    ];
    public const KINDS=['fault'=>'Fout melden','improvement'=>'Verbetering','feature'=>'Nieuwe functie'];
    public const PATH='/office-test/instellingen/ontwikkelen/opdracht';

    public static function forPath(string $path): ?string
    {
        if ($path==='/office-test') $path='/office-test/';
        foreach (self::PAGES as $key=>$page) if ($page[2]===$path) return $key;
        return null;
    }

    public static function proof(string $page,string $release,string $session): string
    {
        if (!isset(self::PAGES[$page])||!preg_match('/\A[a-f0-9]{40}\z/D',$release)
            ||!preg_match('/\A[a-f0-9]{64}\z/D',$session)) throw new \InvalidArgumentException('Ongeldige paginacontext.');
        return hash_hmac('sha256','companycontrol-page-v1:'.$page.':'.$release,$session);
    }

    public static function panelUrl(string $page,string $release,string $session): string
    {
        return self::PATH.'?'.http_build_query(['pane'=>'1','page'=>$page,'context'=>self::proof($page,$release,$session)],'','&',PHP_QUERY_RFC3986);
    }

    public static function verify(string $page,string $proof,string $release,string $session): bool
    {
        try {return hash_equals(self::proof($page,$release,$session),$proof);}
        catch (\InvalidArgumentException $e) {return false;}
    }

    /** Called only after real Sandbox administrator authorization. */
    public static function control(string $path,string $session,string $release): string
    {
        $page=self::forPath($path);
        if ($page===null) return '';
        $url=htmlspecialchars(self::panelUrl($page,$release,$session),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        return '<button type="button" class="office-improve-toggle" data-office-improve-url="'.$url.'" aria-expanded="false" aria-controls="office-improve-panel">Verbeteren</button>';
    }
}
