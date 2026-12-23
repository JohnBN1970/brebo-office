<?php
declare(strict_types=1);

namespace Brebo\Office\Intake;

/** One information architecture for all Office HTML responses. Never grants access. */
final class OfficeNavigation {
  public const AREAS=[
    'bedrijf'=>['Bedrijfsoverzicht','/'],
    'directie'=>['Directie & Strategie','/directie'],
    'crm'=>['Relaties','/crm/relaties'],
    'marketing'=>['Marketing','/marketing'],
    'projecten'=>['Projecten','/projecten'],
    'gebouwen'=>['Gebouwen','/gebouwen'],
    'personeel'=>['Personeel','/projecten?view=inzet'],
    'materialen'=>['Materialen en prijzen','/materialen'],
    'voorraad'=>['Voorraad','/resources/voorraad'],
    'calculatie-offertes'=>['Calculatie & Offertes','/calculatie'],
    'finance'=>['Finance','/finance'],
    'kwaliteit'=>['Kwaliteit','/kwaliteit'],
    'risicos'=>['Risico’s','/risicos'],
    'inkoop'=>['Inkoop','/inkoop'],
    'informatie'=>['Documenten & communicatie','/documenten'],
    'rapporten'=>['Rapporten','/documenten?view=reports'],
  ];
  public const GOTIK=['geld'=>'Geld','organisatie'=>'Organisatie','tijd'=>'Tijd','informatie'=>'Informatie','kwaliteit'=>'Kwaliteit'];
  private static function h(string $value):string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
  public static function current(string $path):string {
    if(str_starts_with($path,'/office-test/calc-')||str_starts_with($path,'/office-test/calculatie')||str_starts_with($path,'/office-test/crm/offertes')||str_starts_with($path,'/office-test/offertes'))return 'calculatie-offertes';
    foreach(['directie','marketing','crm','calculatie-offertes','finance','informatie','kwaliteit','risicos','inkoop']as$area)if($path==='/office-test/'.$area||str_starts_with($path,'/office-test/'.$area.'/'))return $area;
    if(str_starts_with($path,'/office-test/rapportagestudio')||($path==='/office-test/documenten'&&($_GET['view']??'')==='reports'))return 'rapporten';
    if(str_starts_with($path,'/office-test/documenten')||str_starts_with($path,'/office-test/email')||str_starts_with($path,'/office-test/mail'))return 'informatie';
    if(str_starts_with($path,'/office-test/gebouwen')||str_starts_with($path,'/office-test/inspectie')||str_starts_with($path,'/office-test/onderhoud'))return 'gebouwen';
    if($path==='/office-test/materialen')return 'materialen';
    if($path==='/office-test/resources/voorraad')return 'voorraad';
    if(str_starts_with($path,'/office-test/inzet/')||str_starts_with($path,'/office-test/personeel'))return 'personeel';
    if(str_starts_with($path,'/office-test/projecten'))return 'projecten';
    return 'bedrijf';
  }

  /** Presentation only. Existing endpoint authorization remains authoritative. */
  public static function modulePermissionVisible(
      string $module,
      string $permission = 'read'
  ): bool {
    if (getenv('OFFICE_BASE_PATH') !== '/office-test') return false;

    try {
      foreach ([
        'OfficeMount.php',
        'WebsiteCrmOperatorContext.php',
        'WebsiteCrmOperatorSessionProviderInterface.php',
        'WebsiteOfficeCrmSessionRepository.php',
        'WebsiteOfficeCrmCookieSessionProvider.php'
      ] as $file) require_once __DIR__.'/'.$file;

      $db = new \PDO(
        getenv('OFFICE_INTAKE_PDO_DSN') ?: '',
        getenv('OFFICE_INTAKE_DB_USER') ?: '',
        getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
      );

      $operator = (new WebsiteOfficeCrmCookieSessionProvider(
        new WebsiteOfficeCrmSessionRepository($db),
        $_COOKIE,
        time()
      ))->currentOperator();

      if ($operator === null) return false;

      $stmt = $db->prepare(
        'SELECT 1 FROM office_module_permissions p
         JOIN office_operator_accounts a ON a.id=p.operator_id
         WHERE a.id=? AND a.active=1
           AND p.module=? AND p.permission=? LIMIT 1'
      );

      $stmt->execute([
        $operator->operatorId,
        $module,
        $permission
      ]);

      return (bool)$stmt->fetchColumn();
    } catch (\Throwable) {
      return false;
    }
  }


  public static function commercialWorkbenchVisible(): bool {
    if (getenv('OFFICE_BASE_PATH') !== '/office-test') return false;

    try {
      foreach ([
        'OfficeMount.php',
        'WebsiteCrmOperatorContext.php',
        'WebsiteCrmOperatorSessionProviderInterface.php',
        'WebsiteOfficeCrmSessionRepository.php',
        'WebsiteOfficeCrmCookieSessionProvider.php'
      ] as $file) require_once __DIR__.'/'.$file;

      require_once dirname(__DIR__).'/Crm/OfficeCrmScope.php';

      $db = new \PDO(
        getenv('OFFICE_INTAKE_PDO_DSN') ?: '',
        getenv('OFFICE_INTAKE_DB_USER') ?: '',
        getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
      );

      $operator = (new WebsiteOfficeCrmCookieSessionProvider(
        new WebsiteOfficeCrmSessionRepository($db),
        $_COOKIE,
        time()
      ))->currentOperator();

      if ($operator === null) return false;

      $scope = new \Brebo\Office\Crm\OfficeCrmScope($db);
      $actor = (int)$operator->operatorId;

      $stmt = $db->prepare(
        'SELECT can_edit_crm FROM office_operator_accounts
         WHERE id=? AND active=1'
      );
      $stmt->execute([$actor]);

      return (int)$stmt->fetchColumn() === 1
        && $scope->hasCrmRead($actor)
        && $scope->allows($actor,'edit');

    } catch (\Throwable) {
      return false;
    }
  }

  public static function permissionLinkVisible(string $url): bool {
    $path = parse_url($url, PHP_URL_PATH);

    foreach ([
      '/office-test/calculatie',
      '/office-test/calculatie-offertes',
      '/office-test/calc-werkbank',
      '/office-test/crm/offertes',
      '/office-test/offertes'
    ] as $commercialPath) {
      if ($path === $commercialPath ||
          str_starts_with((string)$path,$commercialPath.'/')) {
        return self::commercialWorkbenchVisible();
      }
    }



    $rules = [
      '/office-test/inkoop' => ['procurement','read'],
      '/office-test/kwaliteit' => ['quality','read'],
      '/office-test/risicos' => ['risk','read'],
      '/office-test/marketing' => ['marketing','read'],
      '/office-test/beheer/ai-kennis' => ['ai_knowledge','read'],
      '/office-test/beheer/marktmonitor' => ['market_monitor','read'],
      '/office-test/finance/betaalcentrum' => ['finance','bank_read'],
      '/office-test/directie' => ['strategy','read'],
      '/office-test/materialen' => ['materials','read'],
      '/office-test/resources/voorraad' => ['stock','read'],
      '/office-test/finance' => ['finance','read'],
    ];

    foreach ($rules as $prefix => [$module,$permission]) {
      if ($path === $prefix ||
          str_starts_with((string)$path,$prefix.'/')) {
        return self::modulePermissionVisible($module,$permission);
      }
    }

    return true;
  }

  public static function main(string $current):string {
    $html='<nav class="office-global-nav" aria-label="Hoofdnavigatie">';
    foreach(self::AREAS as$key=>[$label,$path]){
      if(in_array($key,['kwaliteit','risicos','inkoop'],true)&&!self::governanceVisible())continue;
      if($key==='finance'&&!self::financeVisible())continue;
      if($key==='directie'&&!self::strategyVisible())continue;
      if($key==='materialen'&&!self::materialsVisible())continue;
      if($key==='voorraad'&&!self::stockVisible())continue;
      if($key==='calculatie-offertes'&&!self::calculationVisible())continue;
      if($key==='rapporten'&&!self::reportStudioVisible())continue;
      if(!self::routeAvailable('/office-test'.$path))continue;
      if(!self::permissionLinkVisible('/office-test'.$path))continue;

      $html.='<a'.($key===$current?' aria-current="page"':'').' href="'.self::h('/office-test'.$path).'">'.self::h($label).'</a>';
    }
    return $html.'</nav>';
  }
  /** Office 2.0 presentation only; routes and ACL remain server-owned. */
  public static function financeVisible():bool {
    static $cached = null;
    if ($cached !== null) return $cached;
    return $cached = self::resolveFinanceVisibility();
  }

  private static function resolveFinanceVisibility():bool {
    if (getenv('OFFICE_FINANCE_ENABLED')!=='enabled'
      || getenv('OFFICE_FINANCE_SCHEMA_VERIFIED')!=='enabled'
      || getenv('OFFICE_CRM_SESSION_MODE')!=='enabled') return false;
    try {
      foreach ([
        'OfficeMount.php',
        'WebsiteCrmOperatorContext.php',
        'WebsiteCrmOperatorSessionProviderInterface.php',
        'WebsiteOfficeCrmSessionRepository.php',
        'WebsiteOfficeCrmCookieSessionProvider.php',
      ] as $file) require_once __DIR__.'/'.$file;
      require_once dirname(__DIR__).'/Finance/OfficeFinanceAccess.php';
      $dsn=getenv('OFFICE_INTAKE_PDO_DSN');
      if (!is_string($dsn)||$dsn==='') return false;
      $db=new \PDO($dsn,getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',
        [\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,\PDO::ATTR_EMULATE_PREPARES=>false]);
      $provider=new WebsiteOfficeCrmCookieSessionProvider(
        new WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time());
      $operator=$provider->currentOperator();
      return $operator!==null
        && (new \Brebo\Office\Finance\OfficeFinanceAccess($db,$operator->operatorId))->allows('read');
    } catch (\Throwable $e) {
      return false;
    }
  }
  public static function materialsVisible():bool {
    if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_MATERIALS_ENABLED')!=='enabled'
        ||getenv('OFFICE_MATERIALS_CANONICAL_SCHEMA_VERIFIED')!=='enabled'||!self::routeAvailable('/office-test/materialen'))return false;
    try{
      foreach(['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php',
          'WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file)require_once __DIR__.'/'.$file;
      require_once dirname(__DIR__).'/Materials/OfficeMaterialAccess.php';
      $dsn=getenv('OFFICE_INTAKE_PDO_DSN');if(!is_string($dsn)||!str_starts_with($dsn,'mysql:'))return false;
      $db=new \PDO($dsn,getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);
      $operator=(new WebsiteOfficeCrmCookieSessionProvider(new WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
      return $operator!==null&&(new \Brebo\Office\Materials\OfficeMaterialAccess($db))->allows($operator->operatorId,'read');
    }catch(\Throwable $e){return false;}
  }
  public static function stockVisible():bool {
    if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_TEST_STOCK_ENABLED')!=='enabled'
        ||getenv('OFFICE_TEST_STOCK_SCHEMA_VERIFIED')!=='enabled'||!self::routeAvailable('/office-test/resources/voorraad'))return false;
    try{
      foreach(['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php',
          'WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file)require_once __DIR__.'/'.$file;
      require_once dirname(__DIR__).'/Resources/OfficeStockWorkspace.php';
      $dsn=getenv('OFFICE_INTAKE_PDO_DSN');if(!is_string($dsn)||!str_starts_with($dsn,'mysql:'))return false;
      $db=new \PDO($dsn,getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);
      if(!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','u213420663_office_test'],true))return false;
      $operator=(new WebsiteOfficeCrmCookieSessionProvider(new WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
      if($operator===null)return false;
      $actor=\Brebo\Office\Resources\OfficeStockWorkspace::integer($operator->operatorId,true);
      if(!\Brebo\Office\Resources\OfficeStockWorkspace::allows($db,$actor,'read'))return false;
      \Brebo\Office\Resources\OfficeStockWorkspace::verifySchema($db);
      return true;
    }catch(\Throwable $e){return false;}
  }
  public static function strategyVisible():bool {
    if(getenv('OFFICE_TEST_STRATEGY_ENABLED')!=='enabled'||!self::routeAvailable('/office-test/directie'))return false;
    try{
      foreach(['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php','WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file)require_once __DIR__.'/'.$file;
      require_once dirname(__DIR__).'/Strategy/OfficeStrategy.php';
      if(!\Brebo\Office\Strategy\OfficeStrategy::enabled())return false;
      $db=new \PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);
      $op=(new WebsiteOfficeCrmCookieSessionProvider(new WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
      return $op!==null&&\Brebo\Office\Strategy\OfficeStrategy::ready($db)&&(new \Brebo\Office\Strategy\OfficeStrategy($db))->allows((string)$op->operatorId);
    }catch(\Throwable){return false;}
  }
  public static function innovationVisible():bool {
    return getenv('OFFICE_BASE_PATH')==='/office-test'
      && getenv('OFFICE_TEST_INNOVATION_IDEAS_ENABLED')==='enabled'
      && self::routeAvailable('/office-test/ideeenbus');
  }
  public static function knowledgeVisible():bool {
    return getenv('OFFICE_BASE_PATH')==='/office-test'
      && getenv('OFFICE_TEST_AI_KNOWLEDGE_ENABLED')==='enabled'
      && getenv('OFFICE_TEST_AI_KNOWLEDGE_SCHEMA_VERIFIED')==='enabled'
      && getenv('OFFICE_NATIVE_PROJECTS_ENABLED')==='enabled'
      && getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')==='enabled'
      && self::routeAvailable('/office-test/beheer/ai-kennis');
  }
  public static function marketMonitorVisible():bool {
    if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_TEST_MARKET_MONITOR_ENABLED')!=='enabled'
        ||getenv('OFFICE_TEST_MARKET_MONITOR_SCHEMA_VERIFIED')!=='enabled'||!self::routeAvailable('/office-test/beheer/marktmonitor'))return false;
    try{
      foreach(['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php',
          'WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file)require_once __DIR__.'/'.$file;
      require_once dirname(__DIR__).'/Documents/OfficeMarketMonitor.php';
      $dsn=getenv('OFFICE_INTAKE_PDO_DSN');if(!is_string($dsn)||!str_starts_with($dsn,'mysql:'))return false;
      $db=new \PDO($dsn,getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);
      $operator=(new WebsiteOfficeCrmCookieSessionProvider(new WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
      return $operator!==null&&(new \Brebo\Office\Documents\OfficeMarketMonitor($db))->allows((string)$operator->operatorId);
    }catch(\Throwable){return false;}
  }
  public static function governanceVisible():bool {
    return getenv('OFFICE_BASE_PATH')==='/office-test'
      && getenv('OFFICE_TEST_GOVERNANCE_ENABLED')==='enabled'
      && getenv('OFFICE_TEST_GOVERNANCE_SCHEMA_VERIFIED')==='enabled';
  }
  public static function calculationVisible():bool {
    // Same feature/schema alternatives as the existing CRM-first workbench.
    return getenv('OFFICE_TEST_CRM_ENABLED')==='enabled'
      && getenv('OFFICE_CRM_AUTH_MODE')==='session_only'
      && ((getenv('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED')==='enabled'
        && getenv('OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED')==='enabled')
        || (getenv('OFFICE_CALC_CRM_DRAFT_LAUNCH_ENABLED')==='enabled'
          && getenv('OFFICE_CALC_CRM_SCHEMA_VERIFIED')==='enabled'))
      && self::routeAvailable('/office-test/calculatie');
  }
  public static function reportStudioVisible():bool {
    return getenv('OFFICE_TEST_REPORT_STUDIO_ENABLED')==='enabled'
      && getenv('OFFICE_TEST_REPORT_SCHEMA_VERIFIED')==='enabled'
      && self::routeAvailable('/office-test/rapportagestudio');
  }
  public static function projectManagerVisible():bool {
    return getenv('OFFICE_NATIVE_PROJECTS_ENABLED')==='enabled'
      && getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')==='enabled'
      && getenv('OFFICE_TEST_PROJECTMANAGER_ENABLED')==='enabled'
      && self::routeAvailable('/office-test/projecten/projectmanager');
  }
  public static function marketingVisible():bool {
    require_once dirname(__DIR__).'/Marketing/OfficeMarketingAvailability.php';
    return \Brebo\Office\Marketing\OfficeMarketingAvailability::enabled()
      && self::routeAvailable('/office-test/marketing');
  }
  public static function mainV2(string $path):string {
    // Only advertise modules whose existing test-environment gates are enabled.
    // This is presentation logic, never a substitute for per-request ACL checks.
    $crmAvailable=getenv('OFFICE_TEST_CRM_ENABLED')==='enabled'
      && getenv('OFFICE_CRM_AUTH_MODE')==='session_only';

    if ($crmAvailable) {
        try {
            foreach ([
                'WebsiteCrmOperatorContext.php',
                'WebsiteCrmOperatorSessionProviderInterface.php',
                'WebsiteOfficeCrmSessionRepository.php',
                'WebsiteOfficeCrmCookieSessionProvider.php'
            ] as $file) require_once __DIR__.'/'.$file;

            require_once dirname(__DIR__).'/Crm/OfficeCrmScope.php';

            $crmDb = new \PDO(
                getenv('OFFICE_INTAKE_PDO_DSN') ?: '',
                getenv('OFFICE_INTAKE_DB_USER') ?: '',
                getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );

            $crmOperator = (
                new WebsiteOfficeCrmCookieSessionProvider(
                    new WebsiteOfficeCrmSessionRepository($crmDb),
                    $_COOKIE,time()
                )
            )->currentOperator();

            $crmAvailable = $crmOperator !== null
                && (new \Brebo\Office\Crm\OfficeCrmScope($crmDb))
                    ->hasCrmRead((int)$crmOperator->operatorId);

        } catch (\Throwable) {
            $crmAvailable = false;
        }
    }

    $projectsAvailable=getenv('OFFICE_NATIVE_PROJECTS_ENABLED')==='enabled'
      && getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')==='enabled';
    $quoteLinks=[];
    foreach (['/office-test/crm/offertes','/office-test/offertes'] as $quotePath) {
      if (self::routeAvailable($quotePath)) {$quoteLinks[]=['Offertestudio',$quotePath];break;}
    }
    $informationLinks=[['Documenten','/office-test/documenten']];
    foreach (['/office-test/email','/office-test/mail','/office-test/communicatie'] as $mailPath) {
      if (self::routeAvailable($mailPath)) {$informationLinks[]=['E-mail',$mailPath];break;}
    }
    if (getenv('OFFICE_PERSONAL_MAIL_REVIEW_IDENTITY_VERIFIED') === 'enabled'
        && self::routeAvailable('/office-test/mail/controle')) {
      $informationLinks[] = ['Mailcontrole', '/office-test/mail/controle'];
    }
    // Dossiers own context; specialist workspaces get one canonical menu entry.
    // Never link a context-bound editor without its required project or building.
    $workbenchLinks=array_merge(
      self::calculationVisible() ? [['Calculatie','/office-test/calculatie']] : [],
      $quoteLinks,
      $projectsAvailable ? [['MJOP','/office-test/onderhoud']] : [],
      getenv('OFFICE_TEST_INSPECTION_UI_ENABLED')==='enabled'
        && getenv('OFFICE_TEST_INSPECTION_SCHEMA_VERIFIED')==='enabled' ? [['Inspectie','/office-test/inspecties']] : [],
      self::projectManagerVisible() ? [['Projectmanager','/office-test/documenten?view=projectmanager']] : [],
      $projectsAvailable && self::reportStudioVisible() ? [['Rapportagestudio','/office-test/documenten?view=reports']] : []
    );
    $groups=[
      ['Mijn werkplek','werkplek',array_merge([['Startpagina','/office-test/']], (getenv('OFFICE_PERSONAL_DASHBOARD_ENABLED')==='enabled' && getenv('OFFICE_DASHBOARD_PREFERENCES_SCHEMA_VERIFIED')==='enabled') ? [['Mijn dashboard','/office-test/mijn-dashboard']] : [])],
      ['Directie & Strategie','directie',self::strategyVisible()?[['Directieoverzicht','/office-test/directie'],['Ondernemingsplannen','/office-test/directie?view=business'],['Jaarplannen','/office-test/directie?view=plans'],['Investeringsdossiers','/office-test/directie?view=investments']]:[]],
      ['Marketing','marketing',array_merge(self::marketingVisible() ? [
        ['Resultaten','/office-test/marketing'],['Content & SEO','/office-test/marketing/content'],
        ['Campagnes & social','/office-test/marketing/campagnes'],['Websiteprojecten','/office-test/marketing/websiteprojecten'],
        ['12Build','/office-test/marketing/12build'],['Websitecontrole','/office-test/marketing/monitoring']
      ] : [],self::marketMonitorVisible()?[['Markt- & Kennismonitor','/office-test/beheer/marktmonitor']]:[])],
      ['Sales','sales',array_merge(
        $crmAvailable && getenv('OFFICE_CRM_LEADS_SCHEMA_VERIFIED')==='enabled' ? [['Leads','/office-test/crm/aanvragen']] : [],
        $crmAvailable && getenv('OFFICE_CRM_OPPORTUNITIES_SCHEMA_VERIFIED')==='enabled' ? [['Deals','/office-test/crm/verkoopkansen']] : [])],
      ['Relaties','relaties',$crmAvailable && getenv('OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED')==='enabled' ? [
        ['Relaties en contactpersonen','/office-test/crm/relaties'],['Klanten','/office-test/crm/relaties?role=customer'],['Leveranciers','/office-test/crm/relaties?role=supplier']
      ] : []],
      ['Gebouwen','gebouwen',$projectsAvailable?[['Gebouwenoverzicht','/office-test/gebouwen']]:[]],
      ['Projecten','projecten',$projectsAvailable?[
        ['Projectoverzicht','/office-test/projecten'],
        // Gantt and Kanban are views of the portfolio, not separate modules.
        // One project-led entry; planning, OnSite and review remain available
        // inside the existing Inzet workbench without duplicate sidebar links.
        ['Arbeid & Inzet','/office-test/projecten?view=inzet']
      ]:[]],
      ['Resources','resources',array_merge($projectsAvailable?[['Personeel','/office-test/personeel/medewerkers']]:[],self::materialsVisible()?[['Materialen en prijzen','/office-test/materialen']]:[],self::stockVisible()?[['Voorraad','/office-test/resources/voorraad']]:[])],
      ['Finance','bedrijfsvoering',array_merge(self::financeVisible()?[
        ['Finance overzicht','/office-test/finance'],
        ...(getenv('OFFICE_SALES_ENABLED')==='enabled'?[['Verkoopfacturen','/office-test/finance/verkoop']]:[]),
        ...(getenv('OFFICE_FINANCE_CENTER_ENABLED')==='enabled'?[['Inkoopfacturen','/office-test/finance/administratie?tab=purchases'],['Financiële administratie','/office-test/finance/administratie']]:[]),
        ['Bank','/office-test/finance/betaalcentrum'],
        // Legacy invoice creation remains in the Finance page's own navigation.
      ]:[],self::governanceVisible()?[['Inkoop','/office-test/inkoop']]:[])],
      ['Werkbanken','werkbanken',$workbenchLinks],
      ['Documenten & communicatie','informatie',$informationLinks],
      ['Kennis & kwaliteit','kennis',array_merge(self::knowledgeVisible()?[['AI & Kennismodel','/office-test/beheer/ai-kennis']]:[],self::governanceVisible()?[['Kwaliteit','/office-test/kwaliteit'],['Risico’s','/office-test/risicos']]:[])],
      ['Innovatie','innovatie',self::innovationVisible()?[['Ideeënbus','/office-test/ideeenbus']]:[]],
    ];
    $selected='werkplek';
    if(str_starts_with($path,'/office-test/calculatie')||str_starts_with($path,'/office-test/calc-')
      ||str_starts_with($path,'/office-test/crm/offertes')||str_starts_with($path,'/office-test/offertes')
      ||str_starts_with($path,'/office-test/inspectie')||str_starts_with($path,'/office-test/onderhoud')
      ||str_starts_with($path,'/office-test/projecten/projectmanager')||str_starts_with($path,'/office-test/rapportagestudio')
      ||($path==='/office-test/documenten'&&in_array($_GET['view']??null,['reports','projectmanager'],true)))$selected='werkbanken';
    elseif(str_starts_with($path,'/office-test/crm/aanvragen')||str_starts_with($path,'/office-test/crm/verkoopkansen'))$selected='sales';
    elseif(str_starts_with($path,'/office-test/crm/'))$selected='relaties';
    elseif(str_starts_with($path,'/office-test/documenten')||str_starts_with($path,'/office-test/email')||str_starts_with($path,'/office-test/mail')||str_starts_with($path,'/office-test/communicatie'))$selected='informatie';
    elseif($path==='/office-test/directie')$selected='directie';
    elseif(str_starts_with($path,'/office-test/marketing')||$path==='/office-test/beheer/marktmonitor')$selected='marketing';
    elseif(str_starts_with($path,'/office-test/inzet/')||str_starts_with($path,'/office-test/projecten'))$selected='projecten';
    elseif(str_starts_with($path,'/office-test/gebouwen'))$selected='gebouwen';
    elseif(str_starts_with($path,'/office-test/personeel')||in_array($path,['/office-test/materialen','/office-test/resources/voorraad'],true))$selected='resources';
    elseif(str_starts_with($path,'/office-test/ideeenbus'))$selected='innovatie';
    elseif(str_starts_with($path,'/office-test/inkoop')||str_starts_with($path,'/office-test/finance'))$selected='bedrijfsvoering';
    elseif(str_starts_with($path,'/office-test/informatie'))$selected='informatie';
    elseif(str_starts_with($path,'/office-test/kwaliteit')||str_starts_with($path,'/office-test/risicos')||$path==='/office-test/beheer/ai-kennis')$selected='kennis';
    // Select the canonical overview while the user is in one of its own tabs or actions.
    // Normalize only the navigation comparison; do not alter request parameters.
    $activePath=$path;
    $navQuery=$_GET;
    if($path==='/office-test/mijn-dashboard' && in_array($navQuery['view']??null,['projects','finance','quality','builder','wallboard'],true))unset($navQuery['view']);
    if($path==='/office-test/projecten' && in_array($navQuery['view']??null,['gantt','kanban'],true))unset($navQuery['view']);
    if(in_array($path,['/office-test/crm/aanvragen/nieuw','/office-test/crm/aanvragen/detail','/office-test/crm/aanvragen/bewerken'],true))$activePath='/office-test/crm/aanvragen';
    if($path==='/office-test/finance/nieuw')$activePath='/office-test/finance';
    if($selected==='werkbanken'){
      if(str_starts_with($path,'/office-test/calculatie')||str_starts_with($path,'/office-test/calc-')){
        $activePath='/office-test/calculatie';$navQuery=[];
      }elseif(str_starts_with($path,'/office-test/crm/offertes')||str_starts_with($path,'/office-test/offertes')){
        $activePath=$quoteLinks[0][1]??$path;$navQuery=[];
      }elseif(str_starts_with($path,'/office-test/onderhoud')){
        $activePath='/office-test/onderhoud';$navQuery=[];
      }elseif(str_starts_with($path,'/office-test/inspectie')){
        $activePath='/office-test/inspecties';$navQuery=[];
      }elseif(str_starts_with($path,'/office-test/projecten/projectmanager')){
        $activePath='/office-test/documenten';$navQuery=['view'=>'projectmanager'];
      }elseif(str_starts_with($path,'/office-test/rapportagestudio')){
        $activePath='/office-test/documenten';$navQuery=['view'=>'reports'];
      }
    }
    $requestQuery=array_filter($navQuery,static fn(mixed $value):bool=>is_string($value)||is_int($value));
    $html='<details class="office-menu-disclosure" open><summary class="office-menu-disclosure-toggle">Hoofdmenu <span aria-hidden="true">☰</span></summary><nav class="office-global-nav office-global-nav-v2" aria-label="Hoofdnavigatie">';
    foreach($groups as [$label,$key,$links]){
      $links=array_values(array_filter($links,static fn(array $link):bool=>self::routeAvailable($link[1])&&self::permissionLinkVisible($link[1])));
      if($links===[])continue;
      $open=$selected===$key;
      $html.='<details class="office-nav-group"'.($open?' open':'').' data-office-nav-area="'.self::h($key).'"><summary'.($open?' aria-current="page"':'').'>'.'<svg class="office-nav-icon" aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="'. (['werkplek'=>'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z','marketing'=>'M3 10v4h4l12 5V5L7 10z M7 14l2 7','sales'=>'M3 17l6-6 4 4 8-10 M15 5h6v6','relaties'=>'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2 M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8 M17 4a4 4 0 0 1 0 8 M22 21v-2a4 4 0 0 0-3-4','gebouwen'=>'M3 21h18 M5 21V3h10v18 M15 9h4v12 M8 7h4 M8 11h4 M8 15h4','projecten'=>'M3 7h7l2 2h9v12H3z M3 7V4h7l2 3','resources'=>'M3 16h18 M5 16v-3a7 7 0 0 1 14 0v3 M12 6v6 M3 19h18','bedrijfsvoering'=>'M3 6h18v14H3z M3 6l14-3v3 M16 12h5v4h-5z','informatie'=>'M5 3h14v18H5z M8 8h8 M8 12h8 M8 16h5','werkbanken'=>'M14 6l4 4 M3 21l6-6 M14 6a5 5 0 0 0-6 6L3 17v4h4l5-5a5 5 0 0 0 6-6l-4 4-4-4z','kennis'=>'M12 3l8 3v6c0 5-8 9-8 9s-8-4-8-9V6z M8 12l3 3 5-6'][$key]??'M4 4h16v16H4z') .'"></path></svg> '.self::h($label).'</summary><div class="office-nav-children">';
      foreach($links as [$name,$url]) {
        $linkPath=parse_url($url,PHP_URL_PATH);$linkQuery=[];parse_str((string)parse_url($url,PHP_URL_QUERY),$linkQuery);
        $active=rtrim($activePath,'/')===rtrim((string)$linkPath,'/') && array_diff_assoc($linkQuery,$requestQuery)===[]
          && (isset($linkQuery['view']) || !isset($navQuery['view']))
          && (isset($linkQuery['tab']) || !isset($navQuery['tab']) || isset($linkQuery['view']))
          && (isset($linkQuery['role']) || empty($navQuery['role']));
        $html.='<a'.($url==='/office-test/onderhoud'?' target="_blank" rel="noopener" title="Open MJOP in een nieuw tabblad"':'').($active?' aria-current="page"':'').' href="'.self::h($url).'">'.self::h($name).'</a>';
      }
      $html.='</div></details>';
    }
    return $html.'</nav></details>';
  }
  /**
   * Endpoint availability only: the existing module still checks flags, scope and ACL.
   * A context-bound endpoint (such as Rapportagestudio) is not a global landing page.
   */
  public static function routeAvailable(string $url):bool {
    // Immutable release router text is shared within this request only. Never cache
    // permissions, feature flags or target-file existence; runtime roots have distinct keys.
    static $routerSources=[];
    if (!str_starts_with($url,'/office-test')) return false;
    $route=parse_url($url,PHP_URL_PATH);
    if (!is_string($route) || !preg_match('~^/office-test(?:/[a-zA-Z0-9_/-]*)?$~D',$route)) return false;
    $private=dirname(__DIR__,2);
    $files=[$private.'/public/index.php'];
    $configured=getenv('OFFICE_PRIVATE_ROOT');
    $runtime=is_string($configured)&&$configured!==''?realpath($configured):false;
    if ($runtime && str_contains($runtime,'/office_calc_test/release-') && str_ends_with($runtime,'/private')) {
      $private=$runtime;
      $base=dirname($private,2);
      $files=array_merge([dirname($base).'/public_html/office-test/index.php'],glob($private.'/modules/*/routes.php')?:[]);
    }
    foreach ($files as $file) {
      if (is_link($file)||!is_file($file)) continue;
      if(!array_key_exists($file,$routerSources))$routerSources[$file]=file_get_contents($file);
      $source=$routerSources[$file];
      if (!is_string($source)) continue;
      $pattern="~['\"]".preg_quote($route,'~')."['\"]\\s*(?:=>|\\]\\s*=)\\s*['\"]([a-zA-Z0-9_.-]+\\.php)['\"]~";
      if (preg_match($pattern,$source,$match)===1 && is_file($private.'/public/'.$match[1])) return true;
      // These existing routes use guarded dispatch blocks instead of the route array.
      foreach (['/office-test/rapportagestudio'=>'office-report-studio.php','/office-test/calc-werkbank'=>'office-calc-browser-handoff.php'] as $guarded=>$target) {
        if ($route===$guarded && str_contains($source,"if (\$path === '".$guarded."')")
            && str_contains($source,"'/public/".$target."'") && is_file($private.'/public/'.$target)) return true;
      }
    }
    return false;
  }
  public static function projectId(string $path,array $query):?int {
    if(in_array($path,['/office-test/projecten/detail','/office-test/projecten/projectmanager','/office-test/projecten/werkpakketten','/office-test/projecten/onsite-meldingen','/office-test/inzet/projectkaart','/office-test/inzet/aanwezigheid','/office-test/inzet/onsite/uren-beoordelen'],true))$value=$query['id']??null;
    elseif($path==='/office-test/rapportagestudio'&&($query['context']??null)==='project')$value=$query['id']??null;
    elseif(in_array($path,['/office-test/calculatie-offertes','/office-test/finance','/office-test/finance/administratie','/office-test/finance/verkoop','/office-test/informatie','/office-test/documenten','/office-test/kwaliteit','/office-test/risicos','/office-test/inkoop'],true))$value=$query['project_id']??null;
    else return null;
    if(!is_string($value)||!preg_match('/^[1-9][0-9]{0,18}$/D',$value))return null;
    $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);return is_int($id)?$id:null;
  }
  public static function scope(int $id,string $area='projecten'):string {
    // Project detail has its own dossier tabs; keep this breadcrumb on connected modules.
    if ($area==='projecten') return '';
    $base='/office-test/projecten/detail?id='.$id;
    $links=[['projecten','Projectoverzicht',$base],['gebouwen','Gebouwen',$base.'&tab=gebouwen'],['calculatie-offertes','Werkbegroting',$base.'&tab=werkbegroting']];
    if(self::financeVisible())$links[]=['finance','Finance','/office-test/finance?project_id='.$id];
    $links[]=['informatie','Documenten','/office-test/documenten?project_id='.$id];
    if(self::reportStudioVisible())$links[]=['rapporten','Rapporten','/office-test/rapportagestudio?context=project&id='.$id];
    $html='<section class="office-project-context" aria-label="Projectnavigatie"><p><a href="/office-test/projecten">Projecten</a> / <a href="'.self::h($base).'">Project '.$id.'</a></p><nav aria-label="Projectonderdelen">';
    foreach($links as[$key,$label,$url]){
      if(!self::routeAvailable($url))continue;
      if(!self::permissionLinkVisible($url))continue;

      $html.='<a'.($key===$area?' aria-current="page"':'').' href="'.self::h($url).'">'.self::h($label).'</a>';
    }
    return $html.'</nav></section>';
  }
  public static function steering(?int $project):string {
    $context=$project===null?'Bedrijfssturing':'Projectsturing';
    $base=$project===null?null:'/office-test/projecten/detail?id='.$project;
    $query=$project===null?'':'?project_id='.$project;
    $projectsAvailable=getenv('OFFICE_NATIVE_PROJECTS_ENABLED')==='enabled'
      && getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')==='enabled';
    $links=['geld'=>[],'organisatie'=>[],'tijd'=>[],'informatie'=>[],'kwaliteit'=>[]];
    if($project!==null && $projectsAvailable)$links['geld'][]=['Werkbegroting',$base.'&tab=werkbegroting'];
    elseif(self::calculationVisible())$links['geld'][]=['Calculaties','/office-test/calculatie'];
    if(self::financeVisible())$links['geld'][]=['Finance','/office-test/finance'.$query];
    if($projectsAvailable){
      $links['organisatie']=$project===null
        ? [['Inzet en planning','/office-test/projecten?view=inzet&tab=planning']]
        : [['Arbeid en inzet',$base.'&tab=arbeid-inzet'],['Projectkaart en zones','/office-test/inzet/projectkaart?id='.$project]];
      $links['tijd']=$project===null
        ? [['Projectplanning','/office-test/projecten?view=gantt']]
        : [[getenv('OFFICE_TEST_PROJECT_PLANNING_ENABLED')==='enabled'?'Planning':'Uitvoering',$base.'&tab='.(getenv('OFFICE_TEST_PROJECT_PLANNING_ENABLED')==='enabled'?'planning':'uitvoering')]];
    }
    $links['informatie'][]=['Documenten','/office-test/documenten'.$query];
    if(self::governanceVisible())$links['kwaliteit'][]=['Kwaliteit','/office-test/kwaliteit'.$query];
    $html='<section class="office-steering" aria-label="GOTIK"><h2>'.$context.' volgens GOTIK</h2><div class="office-steering-grid">';
    $descriptions=['geld'=>'Begroting, verplichtingen, kosten, prognose en resultaat.','organisatie'=>'Verantwoordelijkheden, projectteam, inzet en OnSite.','tijd'=>'Planning, voortgang en mijlpalen.','informatie'=>'Documenten, correspondentie, afspraken en besluiten.','kwaliteit'=>'Eisen, controles, afwijkingen en oplevering.'];
    foreach(self::GOTIK as$key=>$label){
      $html.='<section id="gotik-'.$key.'"><h3>'.$label.'</h3><p>'.$descriptions[$key].'</p>';
      $available=[];
      foreach($links[$key] as[$name,$url])if(self::routeAvailable($url)&&self::permissionLinkVisible($url))$available[]='<a href="'.self::h($url).'">'.self::h($name).'</a>';
      $html.=$available===[]?'<p class="office-unavailable">Dit onderdeel is nog niet beschikbaar.</p>':implode(' · ',$available);
      $html.='</section>';
    }
    return $html.'</div></section>';
  }
  private static function wrapStandalonePage(string $html,string $nav):string {
    if (str_contains($html,'class="shell"')) return $html;
    $aside='<aside class="office-sidebar" aria-label="Zijmenu">'.OfficeBrand::homeLink().$nav.'</aside>';
    $html=preg_replace_callback('~<main\\b[^>]*>~i',static fn($m)=>'<div class="office-shell">'.$aside.$m[0],$html,1,$count)??$html;
    if($count)$html=preg_replace('~</main>~i','</main></div>',$html,1)??$html;
    return $html;
  }
  public static function decorate(string $html,string $path,array $query,int $status,string $type):string {
    if(!in_array($status,[200,400,409,422],true)||!str_starts_with(strtolower($type),'text/html')||!str_starts_with($path,'/office-test')||in_array($path,['/office-test/inloggen','/office-test/uitloggen'],true)||str_contains($path,'/api/')||!preg_match('/<html\b/i',$html))return $html;
    // The authenticated MJOP workbench owns its full-width shell and theme controls.
    if ($path==='/office-test/onderhoud' && str_contains($html,'data-mjop-standalone="1"')) return $html;
    if (in_array($path,['/office-test/calculatie','/office-test/calculatie/samenwerken'],true)
        && isset($query['print_profile']) && str_contains($html,'data-calc-print-page="1"')) return $html;
    if ($path==='/office-test/ideeenbus' && ($query['view']??'')==='feasibility-report'
        && str_contains($html,'data-innovation-print="1"')) return $html;
    if (str_contains($html,'data-office-theme="brebo-2026"')) return $html;
    require_once __DIR__.'/OfficeBrand.php';
    $standaloneCalc=in_array($path,['/office-test/calculatie','/office-test/calculatie/samenwerken'],true)
      && str_contains($html,'<body class="calc-standalone">')
      && str_contains($html,'<!--calc-standalone-controls-->');
    $current=self::current($path);
    if(!$standaloneCalc){
      $nav=getenv('OFFICE_TEST_NAV_V2_ENABLED')==='enabled'?self::mainV2($path):self::main($current);
      $count=0;$html=preg_replace_callback('~<nav\b[^>]*\baria-label="Hoofdnavigatie"[^>]*>.*?</nav>~si',static fn()=>$nav,$html,1,$count)??$html;
      if($count===0)$html=self::wrapStandalonePage($html,$nav);
      // Replace only the known application label at the start of an existing sidebar.
      // Document issuers and module content keep their own branding.
      $html=preg_replace_callback('~(<aside\b[^>]*>)\s*(?:<div class="(?:office-brand|brand)">(?:BREBO Office|CompanyControl)</div>|<strong>(?:BREBO Office|CompanyControl)</strong>)~i',static fn($m)=>$m[1].OfficeBrand::homeLink(),$html,1)??$html;
      }
    // Keep page-owned Module tabs. Removing them hides Projecten/Inzet navigation.
    require_once __DIR__.'/OfficeTheme.php';
    $css=OfficeBrand::icon().'<link rel="stylesheet" href="/office-test/assets/office-navigation.css" data-office-nav-style="external">'
      .'<link rel="stylesheet" href="/office-test/assets/office-theme.css" data-office-theme="brebo-2026">'
       .'<script src="/office-test/assets/office-theme.js" defer></script>';
    $html=preg_replace_callback('~<body\\b([^>]*)>~i',static function($m):string {
      $attrs=$m[1];
      if (preg_match('/\\bclass="([^"]*)"/i',$attrs)) $attrs=preg_replace('/\\bclass="([^"]*)"/i','class="$1 office-ui"',$attrs,1);
      else $attrs.=' class="office-ui"';
      return '<body'.$attrs.'>';
    },$html,1)??$html;
    $module=$current==='bedrijf'?'Mijn werkplek':(self::AREAS[$current][0]??'Mijn werkplek');
    if(str_starts_with($path,'/office-test/crm/aanvragen'))$module='Leads';
    elseif(str_starts_with($path,'/office-test/crm/verkoopkansen'))$module='Deals';
    elseif(str_starts_with($path,'/office-test/inzet/')||($path==='/office-test/projecten'&&($query['view']??'')==='inzet'))$module='Inzet';
    elseif($path==='/office-test/mijn-dashboard')$module='Mijn dashboard';
    elseif($path==='/office-test/beheer/ai-kennis')$module='AI & Kennismodel';
    elseif($path==='/office-test/beheer/marktmonitor')$module='Markt- & Kennismonitor';
    elseif($path==='/office-test/instellingen/voorraad')$module='Voorraadbeheer';
    elseif(in_array($path,['/office-test/instellingen/ontwikkelen','/office-test/instellingen/ontwikkelen/opdracht'],true))$module='Ontwikkelcentrum';
    $rolePreviewAllowed = false;

    try {
        foreach ([
            'WebsiteCrmOperatorContext.php',
            'WebsiteCrmOperatorSessionProviderInterface.php',
            'WebsiteOfficeCrmSessionRepository.php',
            'WebsiteOfficeCrmCookieSessionProvider.php'
        ] as $file) require_once __DIR__.'/'.$file;

        require_once dirname(__DIR__).'/Approval/OfficeTestSiteAdministratorAccess.php';

        $previewDb = new \PDO(
            getenv('OFFICE_INTAKE_PDO_DSN') ?: '',
            getenv('OFFICE_INTAKE_DB_USER') ?: '',
            getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );

        $previewOperator = (
            new WebsiteOfficeCrmCookieSessionProvider(
                new WebsiteOfficeCrmSessionRepository($previewDb),
                $_COOKIE,time()
            )
        )->currentOperator();

        $rolePreviewAllowed = OfficeMount::isTest()
            && $previewOperator !== null
            && (new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($previewDb))
                ->isAuthorized((string)$previewOperator->operatorId,true);

    } catch (\Throwable) {
        $rolePreviewAllowed = false;
    }

    // Test-only role preview: presentation context, never an authorization identity.
    // The real Office operator and project ACL continue to govern every request.
    require_once dirname(__DIR__).'/Approval/OfficeTestRolePermissionPolicy.php';
    $previewRoles=\Brebo\Office\Approval\OfficeTestRolePermissionPolicy::roles();
    $roleOptions='';
    foreach($previewRoles as $code=>$label) {
      $groups=\Brebo\Office\Approval\OfficeTestRolePermissionPolicy::previewGroups($code);
      $roleOptions.='<option value="'.self::h($code).'" data-office-preview-groups="'.self::h($groups===null?'*':implode(',',$groups)).'">'.self::h($label).'</option>';
    }
    $rolePreview=$rolePreviewAllowed ? '<label class="office-role-preview">Bekijk als <select id="office-role-preview" aria-label="Bekijk Office als functie">'.$roleOptions.'</select></label><span id="office-role-preview-status" role="status" aria-live="polite"></span>' : '';

    // Remove only the legacy home header, now replaced by the authenticated shared bar.
    if (in_array($path,['/office-test','/office-test/'],true) && getenv('OFFICE_LOGIN_ENABLED')==='enabled') {
      $html=preg_replace('~<header class="topbar"><strong>Mijn werkplek</strong><form method="post" action="[^"]*"><button type="submit">Uitloggen</button></form></header>~i','',$html,1)??$html;
    }
    $badge='<span class="office-env-badge">CompanyControl Sandbox · TESTOMGEVING</span>';
    $bar='<header class="office-app-bar"><div><strong>'.self::h($module).'</strong></div><div class="office-app-controls">'.$badge.$rolePreview.OfficeTheme::controls().OfficeTheme::accountControls(false,true).'</div></header>';
    if($standaloneCalc){
      $controls='<div class="office-app-controls">'.$badge.$rolePreview.OfficeTheme::controls().OfficeTheme::accountControls(false,true).'</div>';
      $html=str_replace('<!--calc-standalone-controls-->',$controls,$html);
    }else{
      $html=preg_replace_callback('~<main\\b[^>]*>~i',static fn($m)=>$m[0].$bar,$html,1)??$html;
    }
    $html=preg_replace_callback('~</head>~i',static fn()=>$css.'</head>',$html,1,$styled)??$html;
    if(!$styled)$html=preg_replace_callback('~<main\b[^>]*>~i',static fn($m)=>$css.$m[0],$html,1)??$html;
    $project=self::projectId($path,$query);
    $scope=$standaloneCalc||$project===null?'':self::scope($project,$current);
    $root=in_array($path,['/office-test','/office-test/'],true);
    if($root && getenv('OFFICE_TEST_NAV_V2_ENABLED')!=='enabled')$html=str_replace(['Mijn werkplek','Goedemorgen, welkom in Office'],['Bedrijfsoverzicht','Bedrijfsoverzicht'],$html);
    // V3 owns project context and tabs; do not inject legacy GOTIK or scope.
    $isV3Detail=$path==='/office-test/projecten/detail' && str_contains($html,'class="office-project-detail-v3"');
    if($isV3Detail)$scope='';
    // Project V3 has its own dashboard; never inject legacy GOTIK steering cards.
    $steering='';
    if($root){
      $links='<details class="office-steering-links"><summary>Onderdelen per GOTIK</summary>'.self::steering(null).'</details>';
      if(str_contains($html,'<!--office-overview-navigation-->'))$html=str_replace('<!--office-overview-navigation-->',$links,$html);
      else $html=preg_replace_callback('~</main>~i',static fn()=>$links.'</main>',$html,1)??$html;
    }
    if($scope!==''||$steering!=='')$html=preg_replace_callback('~</h1>~i',static fn() => '</h1>'.$scope.$steering,$html,1)??$html;
    return $html;
  }
  public static function register():void {
    if(getenv('OFFICE_BASE_PATH')!=='/office-test'||!in_array(($_SERVER['REQUEST_METHOD']??''),['GET','POST'],true))return;
    $path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);if(!is_string($path))return;
    // Personnel activation is a standalone public form.
        if($path==='/office-test/account-activeren')return;
        ob_start(static function(string $html)use($path):string{$type='';foreach(headers_list()as$header)if(str_starts_with(strtolower($header),'content-type:'))$type=trim(substr($header,13));$result=self::decorate($html,$path,$_GET,http_response_code()?:200,$type);
      $improve=str_starts_with(strtolower($type),'text/html')&&$result!==''&&str_contains($result,'data-office-improve-url="');
      if($improve){
        require_once __DIR__.'/OfficeTheme.php';
        $asset='<link rel="stylesheet" href="/office-test/assets/office-development-panel.css">';
        $result=preg_replace_callback('~</head>~i',static fn()=>$asset.'</head>',$result,1)??$result;
      }
      if((str_contains($result,'data-office-theme="brebo-2026"')||$improve)&&!headers_sent()) {
        foreach(headers_list() as $header) if(str_starts_with(strtolower($header),'content-security-policy:')) header('Content-Security-Policy: '.OfficeTheme::policy(trim(substr($header,24)),$improve,str_contains($result,'data-office-notifications="')));
      }
      return $result;});
  }
}
