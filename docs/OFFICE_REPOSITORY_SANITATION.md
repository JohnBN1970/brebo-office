# BREBO Office — repositorysanering 9 december 2026

## Scope en controlebasis

De opdracht betreft aantoonbaar vervallen Office-hulpmiddelen, dode patchketens en proefbestanden. Bestaande bedrijfslogica, autorisaties, gegevens, website, integratie-API en productie blijven behouden. De bestaande centrale Office-test-pipeline blijft de uitvoeringsroute. Geen branches, historische commits, databasegegevens of serverback-ups verwijderen.

De volledige broninventaris omvat **4.596 tracked bestanden** op `f87ef35fff10c649549d5ee0e5528d86bb6847c6`, waaronder **307 workflows**, **93 Hostinger-bestanden**, **640 zelfstandige bronbestanden** en **463 tests**. De daarna gemergede gebouw-/Finance-wijziging #2319 is geïntegreerd vanuit `d58e0eef58d805e390d1d8063ae794021b3d479c`. Geen verwijderkandidaat is tussentijds inhoudelijk gewijzigd. De actuele Git-boom en PR-diff blijven leidend voor aantallen na integratie.

De referentiecontrole gebruikt de volledige uitgecheckte bron, bestandsnamen, workflows, scripts, configuratie en gedeclareerde symbolen; geen afhankelijkheid van een mogelijk achterlopende zoekindex. Historische featurebranches zijn afzonderlijk gecontroleerd. De verwijdergroepen zijn onafhankelijk opnieuw beoordeeld.

## Verwijderbesluit in PR #2323

| Groep | Bestanden | Reden |
| --- | ---: | --- |
| Historische schema-/activatieworkflows | 10 | Alleen handmatige bediening van de voormalige shared-hostingomgeving; historische PHP/SQL-bronnen blijven in Git |
| Verdere oude of dubbele handmatige workflows | 22 | Oude diagnostiek, UI-staging en deploywrappers; dubbele VPS-ingang vervangen door dispatch van dezelfde centrale bronpoort |
| Eenmalige patch-/staginghelpers | 14 | Geen consument in centrale/fallback installer; oude uitvoerende wrappers verdwijnen tegelijk |
| Uitsluitend bijbehorende patchtests | 3 | Testen synthetische oude pagina’s en patchgedrag; actuele module- en autorisatietests blijven |
| Zoneprototypes | 2 | Losse fictieve ontwerpen zonder opslag of route; actuele geauthenticeerde kaart en zonehandelingen blijven |
| Oude pilotseeders | 2 | Ongebruikte hardcoded proef-/pilotsets; bestanden verwijderen zonder scripts uit te voeren of gegevens te wissen |
| Ongebruikte bron-doublures | 3 | Geen consumenten; actuele issuequery, native project-ACL en governancefotoweergave zijn behouden |
| **Totaal** | **56** | Samenhangende verwijdering met referentiecorrecties |

### Exacte verwijderpaden

#### Handmatige workflows

- `.github/workflows/calc-office-test-api-compatibility.yml`
- `.github/workflows/calc-office-test-existing-bridge-audit.yml`
- `.github/workflows/calc-office-test-grant-return-audit.yml`
- `.github/workflows/calc-office-test-grant-return-expression.yml`
- `.github/workflows/calc-office-test-grant-shape-audit.yml`
- `.github/workflows/calc-office-test-grant-shape-detail.yml`
- `.github/workflows/calc-office-test-grant-single-key-audit.yml`
- `.github/workflows/calc-office-test-release-discovery.yml`
- `.github/workflows/deploy-complete-office-test-vps.yml`
- `.github/workflows/office-2-test-deploy-preflight.yml`
- `.github/workflows/office-inspection-schema-install.yml`
- `.github/workflows/office-moneybird-bank-stage.yml`
- `.github/workflows/office-offertestudio-schema.yml`
- `.github/workflows/office-personal-dashboard-host-preflight.yml`
- `.github/workflows/office-project-budget-kpis-test-mount.yml`
- `.github/workflows/office-test-buildings-targeted-repair.yml`
- `.github/workflows/office-test-bundled-recovery-preflight.yml`
- `.github/workflows/office-test-calc-activation.yml`
- `.github/workflows/office-test-calc-hourly-rates-activation.yml`
- `.github/workflows/office-test-calc-hourly-rates.yml`
- `.github/workflows/office-test-calc-labor-activation.yml`
- `.github/workflows/office-test-calc-labor-rate-code-activation.yml`
- `.github/workflows/office-test-calc-labor-rate-code.yml`
- `.github/workflows/office-test-calc-labor-schema.yml`
- `.github/workflows/office-test-calc-schema-migration.yml`
- `.github/workflows/office-working-budget-hostinger-install.yml`
- `.github/workflows/office-working-budget-hostinger-preflight.yml`
- `.github/workflows/onsite-approved-hours-guarded-deploy.yml`
- `.github/workflows/onsite-controlled-trial-preflight.yml`
- `.github/workflows/onsite-live-structure-compare.yml`
- `.github/workflows/onsite-missing-dependencies-guarded-install.yml`
- `.github/workflows/project-dashboard-office-test-deploy.yml`

#### Patch-/staginghelpers en uitsluitend patchspecifieke tests

- `office-independent/deployment/hostinger/audit-working-budget-test-mount.py`
- `office-independent/deployment/hostinger/install-office-governance-code-test.php`
- `office-independent/deployment/hostinger/integrate-onsite-approval-live-guarded.py`
- `office-independent/deployment/hostinger/integrate-project-portfolio-v3.py`
- `office-independent/deployment/hostinger/merge-project-dashboard-v2.py`
- `office-independent/deployment/hostinger/mount-finance-governance-widget.py`
- `office-independent/deployment/hostinger/mount-governance-project-links.py`
- `office-independent/deployment/hostinger/mount-office-governance-routes-test.php`
- `office-independent/deployment/hostinger/mount-project-budget-kpis.py`
- `office-independent/deployment/hostinger/mount-work-budget-tab-ui.py`
- `office-independent/deployment/hostinger/mount-work-budget-tab-v3.py`
- `office-independent/deployment/hostinger/mount-work-budget-tab.py`
- `office-independent/deployment/hostinger/mount-working-budget-panel.py`
- `office-independent/deployment/hostinger/refine-project-dashboard-v2.py`
- `office-independent/deployment/hostinger/test-working-budget-mount.py`
- `office-independent/tests/test_project_dashboard_merger.py`
- `office-independent/tests/test_work_budget_tab_v3.py`

#### Prototypes en pilotseeders

- `office-independent/public/onsite-zone-circle-preview.php`
- `office-independent/public/onsite-zone-map-preview.php`
- `scripts/seed-calculation-proof.php`
- `scripts/seed-loevesteinlaan.php`

#### Ongebruikte doublures in broncode

- `office-independent/src/Inzet/OfficeInzetIssueContextReader.php`: dezelfde issue-/worksheet-/bronregelquery wordt in het gebruikte `OfficeInzetImportReviewReadRepository::summary()` uitgevoerd.
- `office-independent/src/Inzet/OfficeInzetProjectAccess.php`: ongebruikte delegatie naar de behouden `OfficeNativeProjectAccess`; actuele routes gebruiken de native rechtencontrole rechtstreeks.
- `office-independent/src/Governance/OfficeRestpointPhotoView.php`: niet geladen oude weergave; de actuele governancecontroller verwerkt upload, documentcontext, foto-/tekeningmarkeringen, revisies en rechten al rechtstreeks.

Alle drie hebben geen inkomende bestands- of exacte symboolverwijzing in de volledige tracked bron, configuratie, router, tests of expliciete laadlijsten. Geen aanroepers, schema’s, gegevens of actuele autorisatieregels hoeven aangepast te worden.

## Behouden functionele controles

- Geen automatische workflow of geplande bedrijfsoperatie verwijderd. De drie bestaande schedules blijven byte-identiek.
- Alle functionele PHP-regressies die oude wrappers aanriepen blijven in behouden workflows uitgevoerd. De elf budgetcontracttests blijven behouden, evenals OnSite-weekgrenzen, accountkoppeling, vierogencontrole, rolloutcontrole en goedkeuringsketen.
- De centrale bronpoort behoudt berekeningen, vergrendelde werkbegrotingen, inkoop/kosten, Finance-projectautorisatie, CRM, portfolio/Gantt, Projectmanager, Rapportagestudio en Calc-browsercontroles.
- De portfoliojob controleert nu rechtstreeks de actuele `office-projects.php` en de bestaande `OfficeProjectPagesV3Test.php` met ingeschakelde assertions. Dashboardstructuur en demo-isolatie blijven actief.
- Alleen verwijzingen naar vervallen patchscripts/tests verdwijnen uit bestaande pathfilters en jobs. Geen nieuwe workflow, alternatieve pipeline of aangepaste branchbeveiliging.
- `mount-project-detail-v3.py` blijft operationeel: de bestaande shared-hostingfallback roept dit na reconciliatie aan. `prepare_office_test_release.py`, de centrale installers, migraties, checkpoints en terugrolvoorzieningen blijven.

## Expliciet behouden grenzen

| Groep | Bewijs en behoudbesluit |
| --- | --- |
| `web/`, `config/`, Composer | Website/Drupal, declaratieve moduleconfiguratie en gedeelde services. Geen brede verwijdering mogelijk binnen de websitegrens. |
| Integration API, iOS, packages | Bestaande externe contracten, mobiele apps en gedeelde Finance/mailbibliotheken. |
| OnSite legacy | `OfficeOnSiteInvitationContractTest.php` gebruikt tokenuitgifte, activatie, presence en uitnodigingscontroller. Zelfstandige keten nog niet live bewezen. |
| Artikeladapter | `LegacyMaterialPriceAdapterTest.php` vereist de gedeelde Drupal-artikelquery. |
| Schema/activatie/back-up/herstel | Bron- en runtimeafhankelijkheden worden behouden; afwezigheid van develop-bestanden bewijst geen ontbrekende gepinde bron. |
| `audit-building-quantity-schema.php` | Ondersteunt de actuele VPS, ondanks de mapnaam `hostinger`; behouden. |
| Mailworkers, cron, CLI, Android-entry | Externe aanroepen kunnen buiten Git bestaan; geen verwijdering op basis van nul interne verwijzingen. |
| Diagnostiektimer en collector | Bestaande operationele service/timer met concrete aanroepers. |
| Documentroutes | Projectlinks bestaan, routerregistraties ontbreken in beide huidige bronrouters. Oude herstel-/inventarisvoorzieningen blijven tot gerichte runtimecontrole. |
| Historische documentatie | Besluiten en bewijs blijven; README verwijst naar de huidige centrale status en gedateerde handleidingen zijn als historisch aangeduid. |

Er zijn geen exact dubbele bestanden groter dan 100 bytes of tracked tijdelijke/back-up-/log-/archiefbestanden gevonden. Drupal vindt `page--front.html.twig` via templateconventies; dit is geen verweesd bestand. Alle gecontroleerde Drupal CSS-/JS-assets hebben verwijzingen.

### Historische schema- en activatiebronnen

De tien gepensioneerde workflows gebruikten bestaande gepinde featurebranches. De bronnen zijn bevestigd op:

- Calc: `85274213e8c98392b90263cc64b9238e86bb69ff` (`feature/calc-wpcalc-grid-20261114`).
- Offertestudio: `2ad5f0eeb65d95c4825514171c941c5a83b7e0de` (`feature/office-offertestudio-20261111`).
- Inspectie: `03675329692293824c82c80210c56588c6c2a28c` (`feature/office-inspection-foundation-20261103`).

De workflows worden bewust gepensioneerd. Ze zijn niet als defect aangemerkt alleen omdat de bronnen op develop ontbreken. Volledige schema-/activatievervanging is niet bewezen.

### Bedrijfsclasses zonder statische naamverwijzing

De aanvankelijke 38 bestandsnamen zijn aangevuld met `OperationalInzet.php`, dat door een substringovereenkomst eerst buiten de lijst viel. Exacte symboolcontrole beoordeelt dus 39 klassen: drie bewezen ongebruikte doublures zijn verwijderd en **36 componenten worden bewust behouden**. Niet iedere behouden component is gekoppeld of live geaccepteerd.

| Groep | Aantal | Concrete behoudreden |
| --- | ---: | --- |
| CRM-revisieschrijvers | 3 | Vastgelegd contract voor commerciële wijzigingshistorie en snapshots; rijrevisies/offerteversies zijn geen volledige vervanging |
| Dossierarchief | 5 | Afgesproken sleutelbeheer, beleid, persistente lifecycle en herstel; compressie alleen dekt dit niet |
| Finance-schema | 1 | Schema voor bestaande grants en native projectmapping, gekoppeld aan actieve autorisatie |
| Teamleesmodel | 1 | Eigen leesrechten, rolweergave en historie; beheerselecties en weekfilters zijn niet gelijkwaardig |
| Oude klokevents | 4 | `OfficeInzetHoursOverview` leest de bijbehorende eventtabel nog als fallback; geen bewezen migratie |
| Leveranciersimport en beoordeling | 7 | Eigen bronhash, Excel-normalisatie en beoordeling; de bijbehorende tabellen worden door het projectregister gelezen |
| Onderaannemers-/factuurcontrole | 4 | Eigen goedkeurings-, periode-, tarief- en centenvergelijking; urenboeking vervangt dat niet |
| Planningidentiteit en overdracht | 3 | Expliciete medewerker-/project-/zonekoppeling en revisiecontrole bij overdracht tussen bronnen |
| Zoneacties/autorisatie | 2 | Afzonderlijk idempotentie-/requesttokencontract; geen bewezen volledige vervanging |
| Presence-projectie | 1 | Andere identiteit, status en uitzonderingsafhandeling dan de huidige intervalprojector |
| OperationalInzet SQLite-variant | 3 | Statisch geïsoleerd, maar eigen registratie-/auditopslag en statusovergangen; geen bewezen gegevens-/contractmigratie |
| Commerciële mailbeoordeling | 2 | Eigen bronidentiteit, commerciële bedoeling en menselijke beslissing; bestaande classificatie-/pushcode dekt dit niet volledig |

Exacte behouden bestanden:

- `office-independent/src/Crm/OfficeDealEvaluationChangeWriter.php`
- `office-independent/src/Crm/OfficeDealReleaseSnapshotWriter.php`
- `office-independent/src/Crm/OfficeExternalRevisionWriter.php`
- `office-independent/src/Documents/OfficeDossierArchiveKeyring.php`
- `office-independent/src/Documents/OfficeDossierArchivePolicy.php`
- `office-independent/src/Documents/OfficeDossierArchiveRepository.php`
- `office-independent/src/Documents/OfficeDossierArchiveSchema.php`
- `office-independent/src/Documents/OfficeDossierArchiveService.php`
- `office-independent/src/Finance/OfficeFinanceSchema.php`
- `office-independent/src/Inzet/OfficeInzetReadRepository.php`
- `office-independent/src/Inzet/OnSiteClockEventAuthorization.php`
- `office-independent/src/Inzet/OnSiteClockEventSchema.php`
- `office-independent/src/Inzet/OnSiteClockEventStore.php`
- `office-independent/src/Inzet/OnSiteClockEventValidator.php`
- `office-independent/src/Inzet/OnSiteExcelWeekImportPipeline.php`
- `office-independent/src/Inzet/OnSiteInvoiceEligibility.php`
- `office-independent/src/Inzet/OnSiteInvoicePeriodControl.php`
- `office-independent/src/Inzet/OnSiteOfficeShiftProjection.php`
- `office-independent/src/Inzet/OnSiteOfficeShiftReconciliation.php`
- `office-independent/src/Inzet/OnSiteOfficeZonePostAction.php`
- `office-independent/src/Inzet/OnSitePlanningImport.php`
- `office-independent/src/Inzet/OnSitePresenceReconciler.php`
- `office-independent/src/Inzet/OnSiteSubcontractorAssignment.php`
- `office-independent/src/Inzet/OnSiteSubcontractorInvoiceMatch.php`
- `office-independent/src/Inzet/OnSiteSupplierHoursReconciliation.php`
- `office-independent/src/Inzet/OnSiteSupplierImportPreflightPresenter.php`
- `office-independent/src/Inzet/OnSiteSupplierWeekReviewPresenter.php`
- `office-independent/src/Inzet/OnSiteSupplierWeekReviewSchema.php`
- `office-independent/src/Inzet/OnSiteSupplierWeekReviewService.php`
- `office-independent/src/Inzet/OnSiteSupplierWeekWorkbench.php`
- `office-independent/src/Inzet/OnSiteZoneAuthorization.php`
- `office-independent/src/Inzet/OperationalInzet.php`
- `office-independent/src/Inzet/OperationalInzetDashboard.php`
- `office-independent/src/Inzet/OperationalInzetStore.php`
- `office-independent/src/Mail/OfficeMailInboxRepository.php`
- `office-independent/src/Mail/OfficeMailInboxSchema.php`

## Open PR’s en branches

Op de oorspronkelijke inventaris waren 196 PR’s open: 104 draft en 92 niet-draft. #2319 en #2323 zijn als actieve werkzaamheden beschermd. Van de overige 194 PR’s zijn alle 2.868 gewijzigde paden gepagineerd en vergeleken met de volledige developboom `d58e0eef58d805e390d1d8063ae794021b3d479c`.

Alleen #718 heeft voor alle gewijzigde bestanden exact dezelfde blobs als develop. Deze oude `web/`-wijziging is buiten de Office-bestandsanering gehouden. De andere 193 PR’s zijn niet bewezen integraal overgenomen. Verschillende blobs bewijzen niet automatisch unieke functionaliteit, maar rechtvaardigen evenmin bulkafsluiting. Alle ontwikkelbranches en niet-bewezen dubbel werk blijven behouden.

## Verificatie en technische grens

De bestaande PR-controles moeten op de volledige geïntegreerde wijziging slagen vóór merge. De centrale push-run op develop levert vervolgens bewijs van de actieve release-SHA, HTTP en CSS. Raadpleeg [PR #2323](https://github.com/JohnBN1970/brebo-office/pull/2323) en de [centrale ontwikkelstatus](OFFICE_DEVELOPMENT_STATUS.md) voor de vrijgave.

De huidige VPS-deployer bouwt nieuwe Git-archives. Hij voert `office_test_migrate.php` en `prepare_office_test_release.py` niet uit; de shared-hostingfallback doet dat wel. Geen claim dat onbekende runtime-only aanpassingen op de VPS automatisch behouden worden. Deze sanering verwijdert geen actuele handlers, bedrijfsservices of schemas; obsolete helpers en prototypes verdwijnen wel uit nieuwe bronarchieven.

De broninventaris is afgerond voor alle categorieën; volledige runtime-reconciliatie en ingelogde gebruikersacceptatie zijn daarmee niet bewezen. De beschikbare browser toont het aanmeldformulier. Geen productie- of databasehandelingen uitgevoerd en geen tests met echte berichten, betalingen of facturen verzonden.
