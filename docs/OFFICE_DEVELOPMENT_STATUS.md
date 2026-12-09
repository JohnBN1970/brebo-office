# BREBO Office — centrale ontwikkelstatus

**Momentopname 20 november 2026.** Dit bestand is een overdrachtshulp, geen realtime-feed. GitHub en Office-test zijn leidend.

## CompanyControl-werkplek — 9 december 2026

- De gebouw-/Finance-batch [PR #2319](https://github.com/JohnBN1970/brebo-office/pull/2319) is gemerged als `d58e0eef58d805e390d1d8063ae794021b3d479c`. Alle 23 PR-workflows slaagden. Centrale [push-run 48410438749](https://github.com/JohnBN1970/brebo-office/actions/runs/48410438749) bevestigt een geslaagde bronpoort en VPS-release van die exacte SHA, inclusief CSS-responscontroles. De loginredirect is bereikbaar; ingelogde gebruikersacceptatie is niet uitgevoerd.
- Vervolgbatch [PR #2324](https://github.com/JohnBN1970/brebo-office/pull/2324) op `fix/companycontrol-coherent-workspace-20261209`: gedeelde navigatie, leesbare dashboards, logische CRM-formulieren, gebouwcontext op iedere projecttab en geautoriseerde projectdocument-/rapportage-ingangen. Zie [de werkplekstructuur](COMPANYCONTROL_WORKSPACE_STRUCTURE.md) voor de samenhang en de begrenzing.
- De batch herstelt tevens een variabeleoverschrijving die Dashboardbouwer/Wallboard kon laten vastlopen, behoudt formulierinvoer bij validatiefouten en scheidt onbekende financiële gegevens van bevestigde nulwaarden. De bestaande autorisaties, CSRF, revisies, financiële opslag en offerteketen blijven leidend.
- Lokaal zijn de gewijzigde HTTP-, navigatie-, dashboard-, CRM-, Finance-, project- en rapportweergaveregressies uitgevoerd met PHP 8.4. De centrale [bronpoort 48412975817](https://github.com/JohnBN1970/brebo-office/actions/runs/48412975817) slaagde op `b842e7e569ea424a8c1cd61ab7a7363df9e7f607`: PHP 8.3, MariaDB/MySQL, 42 Rapportagestudio-testbestanden en 24 echte Chromium-scenario's op 1440/390 px in dag-/nachtmodus. Artefact `companycontrol-workspace-browser` bevat schermafbeeldingen en meetresultaten. Twee aanvullende oudere broncontracten zijn daarna bijgewerkt met behoud van hun context-/toegangsgates en extra HTTP-isolatieproeven. Lees de definitieve headcontroles, merge en VPS-release opnieuw uit PR #2324 en de centrale Actions-run; deze broncontrole is geen ingelogde runtimeacceptatie.
- Open: ingelogde Office-test-acceptatie; ontbrekende native inspectie-/losse Offertestudio-handler; niet-aangesloten algemene documentcreatie buiten projecten. Een in het eerdere VPS-log aanwezige governance-fout `42S02` is geen bewijs van een werkende kwaliteitsmodule. Geen migratie, website- of productie-uitrol binnen deze batch.

## Office-test-verificatie 7 december 2026

- De ketenregressie maakt een offerte aan via de Deal-route, legt de verkoopprijs in versie 2 vast en laat een tweede bevoegde CRM-medewerker goedkeuren. Nieuwe concepten gebruiken het Office-calculatie-ID. Bij goedkeuring wordt een bestaand concept met het eerdere interne ID aan de hand van de vastgelegde bron gecontroleerd en gekoppeld. De proef gebruikt acteurs 7, 8 en 9, fictieve calculatieregels en `buyer@example.invalid`. De bestaande mailadapter levert de MIME-boodschap af bij een lokaal opvangcommando.
- Voer de ketenproef uit met `php office-independent/tests/OfficeIssuedQuotationChainMariaDbTest.php` en een verse MariaDB 10.11-fixture volgens de bestaande job `quotation-chain` in `.github/workflows/office-deal-regression.yml`. De test controleert offerteversie, O-nummer, PDF-hash, één aflevering, exacte kostprijsregels en vergrendelde werkbegroting. Bereik van de proef is de geïsoleerde database en HTTP op loopback.
- `develop` staat op `f2bc6198654ffec663212811db974f7d9518380c`. De actieve VPS-release `1ebb5d6a6d22ca16ab841aaa61263df15b9ca4db` is een voorouder van de werkbranch van [PR #2267](https://github.com/JohnBN1970/brebo-office/pull/2267). Houd deze bronbasis aan bij de vergelijking met de werkelijke runtimebestanden. Zie de [VPS-integriteitscontrole](https://github.com/JohnBN1970/brebo-office/actions/runs/47763067252).
- De migratie van de gedeelde serienummers is gecontroleerd op een tijdelijke MariaDB 10.11-database. De regressie doorloopt twee installaties en controleert het behoud van bestaande C- en G-nummers, de unieke offertebron en de commerciële keten met fictieve gegevens.
- [PR #2270](https://github.com/JohnBN1970/brebo-office/pull/2270) registreert Projectmanager V27 in de centrale installer. De gezamenlijke ingelogde Office-test-acceptatie en de terugzetproef staan open.

## Verplicht voor iedere ontwikkelchat

1. Lees `AGENTS.md` en `docs/OFFICE_TEST_DEVELOPMENT_PIPELINE.md`.
2. Controleer **opnieuw** de actuele `develop`-HEAD, open PR's, overlappende wijzigingen en Actions. Vertrouw nooit blind op vorige chats of deze momentopname.
3. Hergebruik bestaande code. Werk via een eigen branch en PR. Omzeil branchbeveiliging of verplichte checks nooit.
4. Volg de bestaande centrale Office-test-pipeline; maak geen parallelle deployworkflow. Controleer na merge de VPS-release-SHA en de echte ingelogde gebruikersketen. Groene CI of SHA-match is geen functionele acceptatie.
5. Rapporteer `werkt / getest / blokkeert`, inclusief PR, merge-SHA, run, VPS-acceptatie en open punten. Werk deze overdracht bij bij wezenlijke wijzigingen, steeds met actuele GitHub-verificatie.
6. Alleen fictieve testdata op Office-test; productie uitsluitend na afzonderlijke goedgekeurde release.

## Calculatiewerkbank · 5 december 2026

PR #2267 bevat op de werkbranch de AJAX-regelbediening en de controle op gelijktijdige wijzigingen. In een lokale browserproef bleef hoeveelheid 1,2345 exact bij openen en opslaan. Een tweede browserpagina met een verouderde revisie kreeg HTTP 409. De verwijderproef behield de eerdere regel in de historie. De gezamenlijke werkbank gebruikt hiervoor de bestaande samenwerkings- en schemavlaggen. Gebruikersacceptatie op Office-test staat open.

## GitHub-momentopname

- `develop` HEAD tijdens inventarisatie: `e1ce58fb411e943f7dbe9c7f498ea1571645e95d`.
- PR #2008, #2009, #2017: gemerged, VPS-release-SHA bevestigd; inhoudelijke controle van financiële bedragen tegen Office-administratie blijft open.
- Open tijdens inventarisatie: #2026 (projectdetail HTTP 503), #2023 (gegunde CRM-verkoopkans naar project), #2021 (financiële datumgrenzen), #2020 (projectoverzicht contrast), #2015 (leadtrechter), #2013 (leadverantwoordelijke), #2001 (VPS-inventaris), #1999 (inkoop-schema installer). **Niet volledig:** controleer alle actuele PR's, ook Calc, OnSite en Werkbegroting.
- PR #2021: de source-gate-job slaagde, maar een mergepoging kreeg HTTP 405: verplichte check `Office-test source gate` werd nog verwacht. Controleer actuele check-context en branchregels, niet omzeilen.

## Functionele aandachtspunten — niet automatisch als gereed markeren

1. Projectdetail 503 herstellen en projectgebruikersketen op Office-test accepteren.
2. Gegunde verkoopkans → project, relatieaanmaak, lead-eigenaarschap en echte trechter controleren.
3. Financecockpit: omzet, debiteuren, crediteuren en vervallen bedragen vergelijken met Office-bronadministratie.
4. OnSite, Calculatie, Offertestudio en Werkbegroting vanuit bestaande PR's end-to-end afronden.

## Overdrachtsformat per run

| Veld | Vastlegging |
| --- | --- |
| Module | Route en functionele scope |
| Bron | Actuele develop-SHA en overlappende PR's |
| Code | Branch, PR, merge-SHA |
| Tests | CI-run, bronpoort en functionele scenario's |
| Office-test | Actieve VPS-SHA, HTTP en ingelogde acceptatie |
| Restpunten | Concrete blokkade en eerstvolgende actie |

**Belangrijk:** dit document werkt zichzelf niet bij. Iedere chat moet live GitHub opnieuw controleren.

## Integratiebatch 01 — 9 december 2026

Tijdelijke branch `feature/office-integratiebatch-01-20261209`. De integratie combineert develop `76bce7c1` met #2271 `1157b054`. De tip van #2267 `77e4a8b1` is een voorouder van #2271. De 225 commits op develop zijn meegenomen. De conflicten betroffen de databasefixtures van de bronpoort, de Deal-tabs en het projectdetail. Beide databases hebben een eigen hostpoort.

Vrijgave staat open. Controleer de regressies op de geïntegreerde versie en de ingelogde keten inclusief Deal-termijnschema, offerteacceptatie en projectoverdracht op Office-test. Een projecttermijnschema alleen bewijst de overdracht vanaf de Deal niet.

Vervolg op PR #2289. Develop `7f6718d5` is opgenomen. In de Deal, tab Offertes, wordt het termijnschema bij de verkoopprijs in een nieuwe offerteversie opgeslagen. De klant-PDF en de projecttermijnen gebruiken die versie. De MariaDB-ketentest controleert drie termijnbedragen en afwijzing van een onvolledig schema. De bestaande financiële projecttabellen verzorgen de opslag. CI en ingelogde Office-test-acceptatie moeten voor deze wijziging nog worden bevestigd.

## Repositorysanering — 9 december 2026

- #2306: 46 historische workflows en twee tijdelijke bestanden verwijderd; merge `a804683a985a622c875527ba242c5a947ed58e60`. Centrale run 48394721906: bronpoort en VPS-release geslaagd; ingelogde acceptatie niet uitgevoerd.
- #2308: zelfstandige materiaalprijsregressie gescheiden van de behouden legacy-adaptertest; beide opgenomen in de centrale bronpoort. Zeven PR-workflows geslaagd. Merge `196d079079c07b42b412463c9d77ca7db4513fb1`; push-run 48396188161: bronpoort en VPS-release geslaagd, acceptatie overgeslagen.
- #2310: twee historische dashboardpatches v22/v23 verwijderd op werkbranch; gemerged als `d84d8bd38674af4d219360db4c09bc22a92cdb6f`; VPS-acceptatie niet opnieuw bevestigd. Centrale workflow bevat geen verwijzingen naar deze scripts. Runtime-only afhankelijkheden op VPS moeten nog expliciet worden gereconcilieerd.
- Scope: uitsluitend Office-sanering. Website, website-integratie, actieve database en productie blijven buiten scope. Drupal-modules niet integraal verwijderen zonder aantoonbare onafhankelijkheid van website en Office-runtime.

### Uitvoeringsvolgorde sanering
Sanering en functioneel herstel afzonderlijk uitvoeren. Aantoonbaar ongebruikte Office-code verwijderen; actieve of onzekere afhankelijkheden behouden en registreren voor herstel. OnSite: legacy tokenuitgifte en presence-policy blijven behouden totdat de zelfstandige keten is bewezen (OfficeOnSiteInvitationContractTest.php). Dit blokkeert geen onafhankelijke saneringsbatches. Website en API-grens behouden.

### Saneringsbatch 4 — 9 december 2026

- Verwijder de historische 232-woningen Hostinger-demopatch samen met de uitsluitend handmatige deployworkflow voor de release van 30 oktober 2026. De zelfstandige projectpagina bevat de demoplanning al.
- Verwijder de tijdelijke Calc-proxy-capability-probe voor de oude shared-hostingroute. De centrale bronpoort en release-installers verwijzen niet naar deze scripts. Codezoekresultaten en de wijzigingen sinds de geïndexeerde bron zijn gecontroleerd; runtime-only bestanden worden niet op de VPS verwijderd.
- Behoud de actieve diagnostiektimer, centrale installer, OnSite legacy-afhankelijkheden, website en integratie-API. Geen schemawijzigingen of productie-uitrol. #2315 gemerged als `a0269c7a3a134b5fde84cd2e9accb16e608d2468`; zeven PR-workflows geslaagd. Centrale push-run 48406843065: bronpoort en VPS-release geslaagd; ingelogde acceptatie overgeslagen.

### Saneringsbatch 5 — gemerged

- Verwijder drie uitsluitend handmatig gestarte Hostinger-deployworkflows voor de oude release van 30 oktober 2026: project-Kanban, projectstoplichten en Gantt-interface. De huidige `office-projects.php` gebruikt alle drie de zelfstandige implementaties; hun PHP-bronnen en regressies blijven behouden. De centrale installer blijft leidend.
- #2316 gemerged als `41574970ddc67c479dc8f312984beadebfc4b77b`; zeven PR-workflows geslaagd. VPS-release en ingelogde acceptatie nog niet bevestigd.

### Saneringsbatch 6 — 9 december 2026

- Verwijder de verouderde handmatige Gantt compact-update, Gantt shared-hosting-preflight en portfolio-V3 deployworkflow. De huidige projectlijst gebruikt de zelfstandige Gantt- en V3-renderers. De bestaande Gantt- en portfolioregressies worden opgenomen in de centrale bronpoort; de V3-integratiepatch en bijbehorende test blijven behouden. Werk de legacy-workflowinventaris bij.
- Geen website-, API-, database- of productiewijzigingen. #2317 gemerged als `36dc150854d7f921115958761a42691c8fccdf80`; zeven PR-workflows geslaagd. VPS-release nog te bevestigen.

### Saneringsbatch 7 — 9 december 2026

- Verwijder vier handmatige preflightworkflows voor de oude Hostinger shared-hostingomgeving: CRM, verkoopkansen, inspectie en governance. De CRM-preflight gebruikt een vastgezette historische broncommit; de overige workflows controleren uitsluitend de oude shared-hostingpaden. De onderliggende audit-PHP-bestanden en functionele regressies blijven beschikbaar. Geen geplande workflows verwijderd.
- Voor later functioneel herstel: OnSite legacy-tokenuitgifte en presence-policy behouden. Historische CRM- en governance-schema-audits niet als bewijs van actuele VPS-schema's behandelen; eventuele runtime-afhankelijkheden afzonderlijk inventariseren. Geen wijzigingen aan website, API, database of productie. CI en VPS-release nog te bevestigen.

### Saneringsbatch 8 — voorbereid op batch 7

- Verwijder zes uitsluitend handmatige shared-hostingworkflows: inspectiemenu, inspectieformulier, inspectie-rewrite-audit, Offertestudio Apache-rewrite, Finance-presentatie staging en installatie. De huidige centrale bronpoort bewaart de navigatieregressie; Nginx gebruikt de centrale indexrouter. De oude inspectieformulierbron en Finance-presentatieweergave ontbreken op develop, waardoor de betreffende historische workflows geen actuele broninstallatie kunnen uitvoeren. Geen functionele bronbestanden verwijderd.
- Bewaar oude activatie-, schema- en herstelvoorzieningen waar runtime-afhankelijkheden niet zijn uitgesloten. De eventuele runtime-only inspectie- en Finance-bestanden vallen onder latere inventarisatie; dit is geen bewijs dat deze modules functioneel zijn hersteld.
- Batch 8 pas ter review aanbieden na merge van #2318. Geen productie-, database-, website- of API-wijzigingen; CI en VPS-verificatie staan open.

### Saneringsbatch 9 — voorbereid op batch 8

- Verwijder vier historische handmatige shared-hostingworkflows: inspectie-503-diagnose, inspectie-aanmaakdiagnose, inspectie-runtime-deploy en Finance-batchrechten-deploy. De eerste twee gebruiken de oude Hostinger-configuratie. De twee deployworkflows vereisen bronnen die niet meer op develop aanwezig zijn (office-inspection-create.php, office-finance-batch-permissions.php, modules/finance-rights/routes.php); ook de drie bijbehorende Finance-batchrechtentests ontbreken.
- Registreer deze ontbrekende bronnen en tests als functionele herstelpunten, niet als geaccepteerde functionaliteit. Bewaar runtime-only bestanden, back-up-, schema- en activatievoorzieningen totdat hun afhankelijkheden afzonderlijk zijn vastgesteld. Geen actieve broncode verwijderd en geen website-, API-, database- of productiewijzigingen.
- Pas na merge van #2320 ter review aanbieden; bestaande centrale pipeline blijft leidend.

### Saneringsbatch 10 — voorbereid op batch 9

- Verwijder drie uitsluitend handmatige shared-hosting-deployworkflows voor Calc-grid, regelcorrecties en navigatie. De oude grid- en adjustment-installers ontbreken op develop; ook OfficeCalcCrmWorkbenchRouteTest.php ontbreekt. Registreer dit laatste als herstelpunt voor routeacceptatie, niet als geaccepteerde functionaliteit.
- De centrale bronpoort bevat OfficeCalcGridLayoutContractTest, OfficeCalcQuantityAdjustmentsTest, OfficeNavigationV2Test en de Chromium-proef van de Calc-werkbank. Deze blijven behouden. Geen functionele broncode, schema, activatievoorzieningen of runtime-only bestanden verwijderd. Geen website-, API-, database- of productiewijzigingen.
- Batch 10 pas na merge van batch 9 ter review aanbieden via de bestaande centrale pipeline.
