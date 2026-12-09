# CompanyControl — centrale bouw- en ontwikkelstatus

**Bijgewerkt 9 december 2026, 23:38 CET.** Dit is het centrale bouwstatusoverzicht voor alle ontwikkelkanalen. GitHub en de actieve Office-test-release blijven leidend. De hoofdactiviteit is nu functioneel afbouwen en verbinden; de uitgevoerde sanering en concrete herstelpunten blijven hieronder traceerbaar.

## Bouwstatus per onderdeel

Een status geldt voor de genoemde deelfunctie of batch. `In bouw` betekent dat implementatie loopt; `in controle` dat tests, integratie of acceptatie nog lopen; `uitgerold` dat de betreffende release op Office-test is bevestigd; `gereed` dat ook de afgesproken functionele praktijkproef is geslaagd. `Geblokkeerd` benoemt een aantoonbare verhindering. `Nog niet vastgesteld` betekent dat actueel bewijs ontbreekt, niet dat de functie ontbreekt. Er wordt geen totaalpercentage geschat.

| Onderdeel en afbakening | Status | Aangetoond | Resterend / eerstvolgende stap |
| --- | --- | --- | --- |
| Repo-sanering, batches 11–13 | Gereed binnen saneringsscope | [#2323](https://github.com/JohnBN1970/brebo-office/pull/2323): 56 vervallen bestanden verwijderd; review, 14 workflows en echte uitrol bevestigd | Behoudbesluiten en onzekere afhankelijkheden blijven gelden; functionele herstelpunten afzonderlijk behandelen |
| Werkplek, navigatie, dashboards en formulieren | Uitgerold; leesacceptatie uitgevoerd | [#2324](https://github.com/JohnBN1970/brebo-office/pull/2324), opgenomen in release `8ee6403`; werkplek, projectzoeken, Gantt en Kanban ingelogd gecontroleerd | Volledige schrijvende gebruikersketens per module controleren |
| Gebouwendossier en projectcontext | Uitgerold; leesacceptatie uitgevoerd | Gebouwenlijst, testgebouw, bouwdelen/opnames en projectkoppelingen geopend; [bewijs #2323/#2326](https://github.com/JohnBN1970/brebo-office/pull/2326) | Bestaande schrijf-/revisieketens afzonderlijk accepteren; kaartlocatie hieronder geblokkeerd |
| Projecturen: weergeven binnen Arbeid & Inzet | Gereed voor deze herstelproef | [#2326](https://github.com/JohnBN1970/brebo-office/pull/2326): 17 workflows, echte HTTP-regressie, merge, VPS-uitrol en ingelogde urencontroletabel zonder eerdere foutmelding | De lege live tabel bewijst geen nieuwe OnSite-registratie, goedkeuring of boeking |
| OnSite → Inzet → urenbeoordeling | In controle | Weekplanning, apparatenoverzicht en urencontrole ingelogd geopend; CI bewaakt identiteit, projectisolatie en toegang | Volledige registratie → beoordeling → boeking met fictieve gegevens op Office-test nog aantonen |
| Projectkaart en personeelszones | Geblokkeerd op Office-test | Typefouten hersteld in #2326; kaart-/zoneopslag en teruglezing slagen in de CI-fixture | Live kaart project 1 geeft HTTP 404. Bevoegd diagnose uitvoeren op beheerrechten, actieve gebouwlocatie en database; oorzaak nog niet onderscheiden |
| Kwaliteit en foto's | Geblokkeerd op Office-test | Incident `cae4994e41629709` bevestigd in VPS-log als PDOException / `42S02` | Specifieke ontbrekende tabel via bevoegde schema-inspectie vaststellen; foto-/markerketen nog niet geaccepteerd |
| Marketing → CRM → intake en resultaten | Uitgerold; praktijkacceptatie nog in controle | [#2327](https://github.com/JohnBN1970/brebo-office/pull/2327), merge `4cea997db28d771c8fe7c7c3a9344b8caf12d884`; 27 PR-workflows en 36 Chromiumgevallen geslaagd; [centrale uitrol](https://github.com/JohnBN1970/brebo-office/actions/runs/48420058112) bevestigt actieve SHA-match | Ingelogde doorklik-/herkomstproef nog bevestigen in het PR-dossier |
| Calculatie, gekoppelde recepten en offerteketen | Bronbatch gemerged; functionele vrijgave geblokkeerd | [#2325](https://github.com/JohnBN1970/brebo-office/pull/2325) gemerged als `a59d045944171ddbc7ccdaaecb448d88b47d6d00`, inclusief Marketingintegratie. MariaDB-login/formulieren, browser en commerciële offerteketen in CI beproefd; definitieve headcontroles in het PR-dossier | Echte uitrol afzonderlijk bevestigen; VPS-schema-/flagactivering en liveacceptatie blijven geblokkeerd. AI/tekeningen, vergelijking met andere goedgekeurde calculaties en specifieke woningtoepassingen blijven open |
| CompanyControl-logo in werkplek en aanmeldscherm | In controle; definitieve vrijgave in het PR-dossier | [#2328](https://github.com/JohnBN1970/brebo-office/pull/2328): exact goedgekeurd beeldbestand in gedeelde vormgeving en login; lokale PHP-/HTTP-controles geslaagd; head en definitieve controles volgen in dezelfde PR | Bestaande VPS-uitrol en ingelogde visuele acceptatie bevestigen; de automatische screenshots vertonen een bredere opnamebeperking en gelden niet zelfstandig als visuele vrijgave |
| Finance, inkoop en werkbegroting | Uitgerold; leesacceptatie uitgevoerd | [#2319](https://github.com/JohnBN1970/brebo-office/pull/2319) en #2324; Finance-overzicht, inkoopregister, nieuw-inkoopformulier en werkbegrotingspanelen ingelogd geopend | Geen live boeking, upload, betaling of verzending beproefd; volledige kostenreconciliatie blijft open |
| Projectplanning / Take-off | In bouw; afzonderlijke draft | [#2295](https://github.com/JohnBN1970/brebo-office/pull/2295) staat als draft open; dit bewijst geen nieuwe vrijgave | Bestaande implementatie en overlap actualiseren, daarna gereedheids-/blokkeringsproef |
| Engineering | In bouw; afzonderlijke drafts | [#2287](https://github.com/JohnBN1970/brebo-office/pull/2287) en [#2278](https://github.com/JohnBN1970/brebo-office/pull/2278) staan als draft open | Bron-/schema-/backupcontracten en Office-test-acceptatie nog niet opnieuw vastgesteld |
| Projectmanager | Actuele eindvrijgave nog niet vastgesteld | [#2270](https://github.com/JohnBN1970/brebo-office/pull/2270) staat open; een open PR bewijst niet dat alle onderdelen elders ontbreken | Bestaande integratie reconciliëren; mobiele foto's/import, PDF en rapportagetaak controleren |
| Rapportagestudio en AI-/kennismodel | Actuele eindvrijgave nog niet vastgesteld | De bestaande centrale bronpoort bewaakt 42 Rapportagestudio-testbestanden; dit is CI-bewijs | Huidige moduleketens, autorisatie en liveacceptatie afzonderlijk vaststellen |
| MJOP / meerjarenonderhoudregistratie | Actuele repo-/livevrijgave nog niet vastgesteld | Geen volledige MJOP-vrijgave bewezen in deze recente PR-inventarisatie | Bronbatch, jaarlijnen, scenario's, rapportages en praktijkacceptatie koppelen zodra concreet bewijs beschikbaar is |

### Laatste aantoonbare voortgang

| Datum / tijd (Europe/Amsterdam) | Wijziging | Bewijs |
| --- | --- | --- |
| 9 december 2026, 22:49 CET | Saneringsrelease #2323 daadwerkelijk uitgerold | [Run 48413111960](https://github.com/JohnBN1970/brebo-office/actions/runs/48413111960) |
| 9 december 2026, 23:01 CET | Werkplekbatch #2324 uitgerold | [Run 48415265585](https://github.com/JohnBN1970/brebo-office/actions/runs/48415265585) |
| 9 december 2026, 23:15 CET | Inzet-herstel #2326 uitgerold; aansluitende ingelogde projecturenproef geslaagd | [Run 48417805345](https://github.com/JohnBN1970/brebo-office/actions/runs/48417805345) en [acceptatiedossier](https://github.com/JohnBN1970/brebo-office/pull/2326) |
| 9 december 2026, controle rond 23:25 CET | Calculatie #2325 bereikt 28/28 geslaagde PR-workflows; nog geen live vrijgave | [Centrale proef](https://github.com/JohnBN1970/brebo-office/actions/runs/48419515200/job/148716636512) |
| 9 december 2026, controle rond 23:26 CET | Marketing #2327 gemerged na 27 geslaagde PR-workflows; uitrol-/praktijkbewijs nog te volgen | [PR #2327](https://github.com/JohnBN1970/brebo-office/pull/2327) |
| 9 december 2026, 23:27 CET | Marketingrelease `4cea997d` daadwerkelijk uitgerold, actieve SHA-match en 15 CSS-assets PASS | [VPS-job 148719899256](https://github.com/JohnBN1970/brebo-office/actions/runs/48420058112/job/148719899256) |
| 9 december 2026, 23:38 CET | Logo #2328 geïntegreerd met Calculatie #2325 en de gedeelde status #2329; browsertest behoudt de bewezen synchrone laad-/layoutcontroles; de extra decode-/framewacht is teruggenomen wegens incompatibiliteit met virtuele tijd | [PR #2328](https://github.com/JohnBN1970/brebo-office/pull/2328); definitieve uitrol- en ingelogde acceptatie worden na merge in ditzelfde PR-dossier vastgelegd |

### Bijwerken zodra een onderdeel af is

Bij betekenisvolle voortgang werkt iedere ontwikkelrun de betrokken regels en bovenstaande voortgang bij vóór afronding, ook als het resultaat een nieuwe of opgeloste blokkade is. Leg de exacte scope, PR/commit, tests, echte Office-test-uitrol, ingelogde acceptatie en eerstvolgende stap vast. Bundel dit met de functionele batch en behoud gelijktijdige bijdragen. Definitief bewijs na merge blijft in dezelfde PR-beschrijving staan; maak geen reeks statuscommits uitsluitend voor de eigen nieuwe SHA. Zie de vaste updateplicht in [AGENTS.md](../AGENTS.md).

## Goedgekeurd CompanyControl-logo — 9 december 2026

- De door de opdrachtgever gekozen afbeelding is ongewijzigd opgenomen in `office-independent/resources/companycontrol-logo.png` (SHA-256 `1d6b214f7fb39f165c6cd06a5a880a8b27d38232f4571a6c8040a4a99a581b8f`). Company staat boven Control met de inspringing bij de p; het bestaande CC-teken blijft behouden. Het browsertabblad gebruikt een zelfstandig SVG-zichtvenster op exact dezelfde bronpixels.
- Eén gedeelde `OfficeBrand`-weergave plaatst het logo in de Office-test-zijbalk en op het aanmeldscherm. Uitsnede, afmetingen, focus en donkere weergave staan in de bestaande centrale CSS. Het logo linkt in de werkplek terug naar de startpagina. De vaste asset-allowlist levert PNG/SVG met het juiste MIME-type; uitsluitend deze openbare merkbestanden krijgen browsercache. De bestaande CSP staat daarvoor alleen dezelfde bron toe.
- Bestaande sessies, rechten, CSRF, routes en modulefuncties blijven behouden. De BREBO-logo's op facturen en bedrijfsdocumenten, de website en productie zijn niet aangepast. De productie-login houdt zijn bestaande uitvoer.
- Bronbatch: [PR #2328](https://github.com/JohnBN1970/brebo-office/pull/2328), branch `feature/companycontrol-approved-logo-20261209`, vanaf `develop 8ee640380542350338016d4c83f97c12c0956223`, geïntegreerd met Marketing-PR #2327 en Calculatie-PR #2325 op `a59d045944171ddbc7ccdaaecb448d88b47d6d00`, gevolgd door de centrale statusactualisatie #2329 op `b26e9331414604d72e7a8d2db771e74214ce0e56`. De bestaande calculatie-assets en hun JavaScript-MIME-type blijven behouden. Lokale PHP 8.4-controles voor navigatie, login, dashboards en beide ingelogde HTTP-fixtures slagen; de gewijzigde PHP-bronnen zijn gelint.
- Alle 22 PR-workflows slaagden op de eerste head `7c249158185047241ef1410191286918c3f51c15`, inclusief [centrale bronpoort 48420533474](https://github.com/JohnBN1970/brebo-office/actions/runs/48420533474) en 36 Chromium-scenario's. De bestaande browseracceptatie controleert laden, leesbare afmetingen, de werkpleklink en plaatsing van het logo in dag-/nachtmodus op desktop en mobiel. De definitieve controles op de bijgewerkte head, merge en centrale VPS-release blijven leidend; ingelogde logoacceptatie wordt na uitrol afzonderlijk bevestigd.

## Calculatie — functionele afbouwbatch #2325

- [PR #2325](https://github.com/JohnBN1970/brebo-office/pull/2325) is gemerged als `a59d045944171ddbc7ccdaaecb448d88b47d6d00` en integreert de voorbereiding uit #2288 op `develop 4cea997d`, inclusief de sanering #2323, werkplek #2324, Inzet-herstel #2326 en Marketing #2327. Branch: `feature/calculation-completion-20261209`. Definitieve headcontroles en uitrolbewijs staan in de PR; bronintegratie is geen volledige functionele vrijgave.
- Gebouwd: gekoppelde bouwdeelrecepten met afhankelijke regels, exacte normen/uren/prijzen en bewaakte snapshots; materiaalkeuze en verpakking/verbruik; centrale en lokale staartkosten; bijzondere regeltypen; btw/controlestatus per regel; hoofdgroepen en drie paragraafniveaus; revisievergelijking; hoeveelhedencontrole per gebouw/type/merk/eenheid; externe CSS/JavaScript. De bestaande canonieke regels, rechten, CSRF, versiebeveiliging, offerte-/werkbegrotingsketen en audit blijven leidend.
- De nieuwe MariaDB/HTTP-fixture test daadwerkelijke sessies en formulieren, inclusief ongeldige rechten, verouderde revisies, receptafhankelijkheden, paragraaftoewijzing, regeltypen, controlemarkeringen en alleen-lezen hoeveelhedencontrole. De bronpoort draait deze en de nieuwe financiële ketentests in de **bestaande centrale pipeline**. De eerdere dubbele receptworkflows uit #2288 zijn niet overgenomen.
- **Vrijgaveblokkade:** de actuele VPS-release-route wisselt bronreleases en controleert HTTP/assets, maar voert de bestaande migratie-/activatie-installer niet uit. De nieuwe commerciële en paragraafschema's zijn additief en geregistreerd; hun schemaflags worden uitsluitend na verificatie geactiveerd. De aanwezige installer heeft nog een shared-hostingomgevingcontract. Geen ontbrekende VPS-databaserechten omzeilen, geen nieuwe sudo-/deployroute maken en geen geactiveerde schema's of ingelogde live-acceptatie claimen.
- Hele receptblokken en losse regels delen nu dezelfde native sorteerstroom onder eindparagrafen. De laatste HTTP- en echte browserdragproef bewijzen de verplaatsing met behoud van alle hoeveelheden, prijzen, brongegevens en totalen, plus afwijzing van verkeerde doelen en verouderde revisies.
- Voor de uitrol is de bestaande ingelogde Office-test-sessie opnieuw gecontroleerd: calculatie C-000009-01 opent met Gebouw #3 en drie regels voor € 1.200,00. Alleen gelezen; dit bewijst nog geen activatie of acceptatie van de nieuwe batch.
- De volledige module blijft open voor de precies afgebakende afspraken in [het calculatie-afbouwdossier](CALCULATION_COMPLETION_20261209.md): AI/tekeningen, vergelijking met een andere goedgekeurde calculatie, concrete woningtoepassingen/uitzonderingen en ingelogde VPS-vrijgave. De uitvoering in #2325 sluit deze punten niet stilzwijgend af.

## Marketing aansluiten — 9 december 2026

- De aansluiting is gemerged via [PR #2327](https://github.com/JohnBN1970/brebo-office/pull/2327) als `4cea997db28d771c8fe7c7c3a9344b8caf12d884`, op de basis `8ee6403` inclusief werkplekbatch #2324 en Inzet-herstel #2326. De bestaande Marketing-route bevatte nog placeholders. Een echte fout in `OfficeCanonicalIntakeBuildingHandoff` liet de al gevalideerde campagne-attributie weg bij opslag; dat argument wordt nu doorgegeven en de bestaande MySQL-handoff- en HMAC-receiverproeven controleren behoud, retries en conflicten.
- Marketing leest nu de bestaande CRM-bronnen, campagnenamen, ontvangenjaarscohorten en gekoppelde deals. Geconverteerde en gearchiveerde leads blijven in de resultaten; junk is zichtbaar maar telt niet mee in de conversienoemer. CRM-doorkliks bewaren jaar, bron en exacte campagne en hebben een afzonderlijke resultaatweergave. Intake-attributie wordt uitsluitend via de bestaande gecontroleerde koppeltabel getoond, zonder tekstmatching of dubbeltelling.
- Gedeelde beschikbaarheid voor menu, startpagina en controller; de exacte VPS-testrouter activeert deze leesprojectie alleen bij bestaande CRM-, sessie- en schemagates en een nog niet ingestelde Marketingflag. Een expliciete uitgeschakelde flag blijft uit. Geen schrijfflags, ontvangers, transports, FPM-configuratie of databaseschema's worden hiermee geactiveerd.
- Leads tonen hun gecontroleerde intakeherkomst en een link naar hun deal; deals verwijzen terug naar hun oorspronkelijke lead. De bestaande intake-koppelroute krijgt gecontroleerde contextvoorinvulling met behoud van CSRF, identiteitbevestiging en CRM-rechten. Documenten en projectreferenties openen bestaande geautoriseerde dossiers.
- De ontvangstroute behoudt de strikte gedeelde-hostinggrens en accepteert daarnaast alleen de exacte VPS-testhost, routerflag, database en databasegebruiker. Ontvangst blijft afzonderlijk beveiligd met de bestaande receiverflag, bronsecret, HMAC en replaycontrole; deze batch activeert geen extern websiteverkeer.
- [Marketingdossier](marketing/office-test-marketing-foundation.md) beschrijft de gegevensgrenzen en wat wel/niet wordt gemeten. Oudere campagnebeheer-PR #2033 en Drupal-publicatie-PR #425 zijn beoordeeld als afzonderlijke onvoltooide ontwikkelingen; geen blinde merge of tweede CRM. Alle 27 PR-workflows op head `b907faaac03b0feb5fb585ba003925d30f820f2d` zijn geslaagd, inclusief [centrale MySQL-/HTTP-/Chromiumcontrole](https://github.com/JohnBN1970/brebo-office/actions/runs/48419125915). [VPS-job 148719899256](https://github.com/JohnBN1970/brebo-office/actions/runs/48420058112/job/148719899256) bevestigt daadwerkelijke uitrol van `4cea997d`, actieve SHA-match en vijftien CSS-assets om 23:27 CET. Live ingelogde acceptatie blijft afzonderlijk te bevestigen.

## Ingelogde saneringsacceptatie — 9 december 2026

- De gebruiker heeft in de overgedragen Office-test-browser aangemeld. De sessie toont de echte werkplek en bestaande projectrechten. De eerdere aanmeldblokkade is daarmee opgeheven.
- Ingelogd gelezen: werkplek en projectdashboard; projectenlijst, zoeken, Gantt en Kanban; testproject en werkbegroting; gebouwenlijst, gebouwendossier en projectkoppeling; Inzet-planning, OnSite-apparatenoverzicht en urencontrole; Finance-overzicht, inkoopregister en nieuw-inkoopformulier. Projectzoeken is daadwerkelijk toegepast; projectdetails in de urencontrole zijn uitgeklapt. Er zijn geen gegevens, rechten, activaties, boekingen of betalingen gewijzigd.
- Drie typefouten hersteld via [PR #2326](https://github.com/JohnBN1970/brebo-office/pull/2326): de stringidentiteit blijft intact voor de urenlezer; de kaart- en zonegrenzen valideren een canoniek positief geheel getal zonder rechtenverruiming. Alle 17 PR-workflows slaagden op `0fde316b0d269d1f7185b957a0628c1b23d238e1`; merge `8ee640380542350338016d4c83f97c12c0956223` is via de bestaande centrale pipeline uitgerold. De ingelogde projecturenproef toont nu de urencontroletabel met lege aanwezigheidssessies en geen afwijkingen, zonder de eerdere foutmelding.
- De projectkaart blijft afzonderlijk geblokkeerd: de ingelogde hertest geeft HTTP 404 met de melding over beheerrechten en gebouwcoördinaten. De bestaande catch kan ook PDOException afvangen en schrijft geen onderscheidend incidentlog. Er is dus geen bewijs dat uitsluitend coördinaten of rechten ontbreken. De geslaagde CI-kaart-/zoneproef vervangt deze live acceptatie niet; geen live zones, rechten of coördinaten aangepast.
- Kwaliteit blijft geblokkeerd. Browserincident `cae4994e41629709` op `/office-test/kwaliteit?project_id=1` is door [VPS-job 148702629341](https://github.com/JohnBN1970/brebo-office/actions/runs/48415265585/job/148702629341) bevestigd als `PDOException`, SQLSTATE `42S02`, in `PdoOfficeGovernanceStore.php:19`. Dit wijst op een ontbrekende tabel; de specifieke tabel is zonder bevoegde schema-inspectie niet vastgesteld. De bestaande deployidentiteit heeft daarvoor geen beschikbare beperkte VPS-diagnostiek. Geen schema of autorisaties aangepast; foto-/markeracceptatie is hierdoor niet uitgevoerd.
- Lege weeklijsten en ontbrekende begrotings-/kostenbronnen zijn zichtbaar als leeg of niet beschikbaar. Deze leesproef bewijst geen volledige OnSite-registratie/goedkeuring, kostenreconciliatie of negatieve rechtenproef met een tweede identiteit. De concrete acceptatieresultaten en opvolging staan bij [sanerings-PR #2323](https://github.com/JohnBN1970/brebo-office/pull/2323).

## CompanyControl-werkplek — 9 december 2026

- De gebouw-/Finance-batch [PR #2319](https://github.com/JohnBN1970/brebo-office/pull/2319) is gemerged als `d58e0eef58d805e390d1d8063ae794021b3d479c`. Alle 23 PR-workflows slaagden. Centrale [push-run 48410438749](https://github.com/JohnBN1970/brebo-office/actions/runs/48410438749) bevestigt een geslaagde bronpoort en VPS-release van die exacte SHA, inclusief CSS-responscontroles. Destijds was alleen de loginredirect gecontroleerd; de latere ingelogde leesacceptatie staat hierboven.
- Vervolgbatch [PR #2324](https://github.com/JohnBN1970/brebo-office/pull/2324) is gemerged als `077a589d0a523f97e657785da8d799bfa6b1fb71`: gedeelde navigatie, leesbare dashboards, logische CRM-formulieren, gebouwcontext op iedere projecttab en geautoriseerde projectdocument-/rapportage-ingangen. Zie [de werkplekstructuur](COMPANYCONTROL_WORKSPACE_STRUCTURE.md) voor de samenhang en de begrenzing.
- De batch herstelt tevens een variabeleoverschrijving die Dashboardbouwer/Wallboard kon laten vastlopen, behoudt formulierinvoer bij validatiefouten en scheidt onbekende financiële gegevens van bevestigde nulwaarden. De bestaande autorisaties, CSRF, revisies, financiële opslag en offerteketen blijven leidend. De Financecockpit begint direct met één financiële hoofdweergave; dubbele generieke Finance-kaarten zijn verwijderd. Actieve dashboardtabs behouden ook in nachtmodus voldoende tekstcontrast.
- Alle 32 PR-workflows slaagden op de definitieve head `3f5794e9658f5dee131b904a76f884928cf03b99`. De centrale [bronpoort 48414704126](https://github.com/JohnBN1970/brebo-office/actions/runs/48414704126) controleerde PHP 8.3, MariaDB/MySQL, 42 Rapportagestudio-testbestanden en 24 echte Chromium-scenario's op 1440/390 px in dag-/nachtmodus. Artefact `companycontrol-workspace-browser` bevat schermafbeeldingen en meetresultaten. De [centrale uitrol 48415265585](https://github.com/JohnBN1970/brebo-office/actions/runs/48415265585) bevestigt `VPS_RELEASE_DEPLOYED=077a589d0a523f97e657785da8d799bfa6b1fb71`, `VPS_ACTIVE_RELEASE_SHA_MATCH=PASS` en veertien CSS-assets. Dit is geen ingelogde runtimeacceptatie.
- Open: volledige schrijvende Office-test-ketens; ontbrekende native inspectie-/losse Offertestudio-handler; niet-aangesloten algemene documentcreatie buiten projecten. De uitgevoerde ingelogde leesproef is hierboven begrensd. De bevestigde governance-fout `42S02` blokkeert de kwaliteitsmodule. Geen migratie, website- of productie-uitrol binnen deze batch.

## Actuele bron en vrijgave

| Onderdeel | Aangetoond bij deze actualisatie |
| --- | --- |
| Ontwikkelbasis | `develop a59d045944171ddbc7ccdaaecb448d88b47d6d00`, inclusief Calculatie #2325, Marketing #2327, Inzet-herstel #2326, werkplek #2324 en sanering #2323. Dit is de gecontroleerde integratiebasis voor deze statusactualisatie, niet de SHA van de status-PR zelf. |
| Laatste gecontroleerde centrale uitrol | [Run 48420058112](https://github.com/JohnBN1970/brebo-office/actions/runs/48420058112) / [VPS-job 148719899256](https://github.com/JohnBN1970/brebo-office/actions/runs/48420058112/job/148719899256): release `4cea997db28d771c8fe7c7c3a9344b8caf12d884`, actieve SHA-match PASS, gemeten 9 december om 23:27 CET. Deze bevat ook de eerdere Inzet-herstelrelease `8ee6403`. |
| HTTP en assets | Login HTTP 200; anonieme dashboard-/hoofdroute HTTP 302; vijftien CSS-assets PASS in hetzelfde releaselog |
| Sanering | [PR #2323](https://github.com/JohnBN1970/brebo-office/pull/2323) bundelt de gemergede en uitgerolde batches 11–13. Verwijderbesluiten en behouden afhankelijkheden staan in [de repositoryaudit](OFFICE_REPOSITORY_SANITATION.md). |
| Ingelogde acceptatie | Aangemelde leesproef uitgevoerd; herstel van projecturenweergave bevestigd. Projectkaart en Kwaliteit blijven geblokkeerd; volledige overige gebruikersketens niet algemeen vrijgegeven. |
| Productie en website | Buiten scope; geen productie-uitrol of website-/integratie-API-bronwijzigingen in deze sanering |

## Verplicht voor iedere ontwikkelchat

1. Lees `AGENTS.md` en `docs/OFFICE_TEST_DEVELOPMENT_PIPELINE.md`.
2. Controleer **opnieuw** de actuele `develop`-HEAD, open PR's, overlappende wijzigingen en Actions. Vertrouw nooit blind op vorige chats of deze momentopname.
3. Hergebruik bestaande code. Werk via een eigen branch en PR. Omzeil branchbeveiliging of verplichte checks nooit.
4. Volg de bestaande centrale Office-test-pipeline; maak geen parallelle deployworkflow. Controleer na merge de VPS-release-SHA en de echte ingelogde gebruikersketen. Groene CI of SHA-match is geen functionele acceptatie.
5. Rapporteer `werkt / getest / blokkeert`, inclusief PR, merge-SHA, run, VPS-acceptatie en open punten. Werk het moduleoverzicht en de voortgang bij zodra een batch af is of een blokkade verandert, steeds met actuele GitHub-verificatie en vóór afsluiting van de run.
6. Alleen fictieve testdata op Office-test; productie uitsluitend na afzonderlijke goedgekeurde release.

## Sanering: uitgevoerd en behouden

Sanering en functioneel herstel blijven afzonderlijke werkzaamheden. Verwijder aantoonbaar vervallen Office-hulpmiddelen; behoud actieve of onzekere afhankelijkheden totdat hun functie is gereconcilieerd. Website, integratie-API, databasegegevens, bestaande bedrijfslogica, autorisaties en productie blijven beschermd. Geen branches verwijderen.

| Eerdere sanering | Gemergede PR's | Resultaat |
| --- | --- | --- |
| Historische workflows en tijdelijke bestanden | #2306 | 46 workflows en twee tijdelijke bestanden verwijderd |
| Materiaalprijzen | #2308 | Zelfstandige materiaalprijsregressie en behouden legacy-adaptertest beide in centrale bronpoort |
| Dashboardpatches | #2310 | Historische v22/v23-patches verwijderd |
| Demo, projectoverzicht en Gantt | #2315, #2316, #2317 | Oude patches/uitrolwrappers verwijderd; actuele portfolio-/Gantt-tests centraal behouden |
| Oude shared-hostingpreflights en modulewrappers | #2318, #2320, #2321, #2322 | Oude uitvoeringsroutes gepensioneerd; geen actuele bedrijfsservices of schemas verwijderd |

De eerdere statusmeldingen “voorbereid” en “PR staat open” voor deze gemergede batches zijn vervallen. Het oude batch-6-behoudbesluit voor de V3-patch is opnieuw onderzocht: de patch had uitsluitend nog een patchtest als consument. Deze wijziging verwijdert de patch en behoudt directe controles op de actuele bron.

**Batches 11–13:** tien oude schema-/activatieworkflows, tweeëntwintig verdere oude of dubbele handmatige workflows, veertien eenmalige patchhelpers, drie uitsluitend patchspecifieke tests, twee zoneprototypes en twee pilotseeders verdwijnen. Daarnaast worden drie ongebruikte doublures verwijderd: de oude Inzet-issuequery, Inzet-rechtenwrapper en restpuntfotoweergave. De actuele query, native project-ACL en governancecontroller blijven ongewijzigd. Alle functionele PHP-regressies, automatische checks, drie geplande bedrijfsoperaties, centrale installers, operationele reconciler, migraties en back-up-/herstelbronnen blijven behouden. De afzonderlijke handmatige VPS-deploywrapper vervalt; dezelfde handmatige uitrol blijft via de volledige centrale bronpoort beschikbaar.

Het ontbreken van een bron op develop bewijst niet dat een workflow met een gepinde featurebranch defect is. De historische Calc-, Offertestudio- en inspectiebronnen zijn bevestigd en blijven beschikbaar:

| Historische bron | Vast bronpunt |
| --- | --- |
| Calc | `85274213e8c98392b90263cc64b9238e86bb69ff` |
| Offertestudio | `2ad5f0eeb65d95c4825514171c941c5a83b7e0de` |
| Inspectie | `03675329692293824c82c80210c56588c6c2a28c` |

De oudere branch `sanitation/office-batch-12` blijft behouden als bronreferentie; de drie wijzigingen daarvan zijn opgenomen in PR #2323. Geen tweede PR of tweede deployment nodig.

## Concrete resterende afhankelijkheden

1. **VPS-schema en runtime.** De VPS-deployer bouwt Git-archives en voert noch `office_test_migrate.php` noch `prepare_office_test_release.py` uit. Alleen de shared-hostingfallback heeft de beschreven migratie-/driewegsamenvoeging. Volledige schema-/activatievervanging en behoud van willekeurige runtime-only aanpassingen zijn niet bewezen. Behoud de bijbehorende bronnen en voer voor gerichte wijzigingen de bestaande bevoegde preflight uit.
2. **Documentroutes.** Werkplek-PR #2324 registreert `documenten` en `documenten/nieuw` in de native indexrouter en verbindt geautoriseerde projecten met de bestaande Rapportagestudio/Projectmanager. De HTTP-fixture controleert project-/gebouwisolatie, ingetrokken rechten en ongeldige invoer. De live mount en ingelogde acceptatie blijven te bevestigen; oudere herstel-/inventarisvoorzieningen worden in deze functionele batch niet verwijderd.
3. **OnSite-legacygrens.** Tokenuitgifte en presence-policy blijven behouden totdat de zelfstandige keten is bewezen. `OfficeOnSiteInvitationContractTest.php` gebruikt deze bron nog. `LegacyMaterialPriceAdapterTest.php` gebruikt bovendien de gedeelde Drupal-artikeladapter.
4. **Niet-statisch-verwezen bedrijfsbron.** De verdiepte audit beoordeelt 39 exacte symbolen: drie ongebruikte doublures verdwijnen; 36 componenten blijven met een concrete behoudreden. Het gaat om afgesproken voorbereide functionaliteit, compatibiliteit met actief gelezen tabellen en modellen met eigen opslag-/statussemantiek. Externe cron, dynamische consumers en gegevensmigraties vragen gerichte reconciliatie.
5. **Open ontwikkeling.** De inventaris begon met 196 open PR's. Van 194 niet-actieve PR's zijn alle 2.868 gewijzigde paden vergeleken; alleen #718 is exact inhoudelijk gelijk aan develop. Die raakt oude `web/`-bron en is buiten de Office-bestandsanering gehouden. De overige 193 zijn niet bewezen integraal overgenomen. Unieke of onvoltooide ontwikkelingen en alle branches blijven behouden.
6. **Gebruikersacceptatie.** Controleer na de uiteindelijke merge de actieve SHA en ingelogde OnSite-/project-/budget-/Finance-keten met fictieve gegevens. Een bereikbare login en groene regressies maken de modules niet automatisch functioneel vrijgegeven.

## Lopende functionele overdracht

De gebouw-/Finance-wijziging is via #2319 gemerged en de release is hierboven bevestigd. Het [oorspronkelijke batchdossier](OFFICE_BUILDING_FINANCE_BATCH_HANDOFF.md) bewaart de implementatiebesluiten: bestaand gebouwendossier met sectienavigatie, betalingen bij inkoopfacturen, bank-/ontvangstenroutes behouden, gedeelde CSS, bestaande Ledger/CSRF/revisie/ACL. De daarin genoemde oude openstaande merges zijn historisch; de ingelogde acceptatie blijft afzonderlijk te bewijzen.

De offerteketenregressie staat in de bestaande `quotation-chain`-job van `office-deal-regression.yml`: `OfficeIssuedQuotationChainMariaDbTest.php` gebruikt een verse MariaDB 10.11-fixture, fictieve acteurs en `buyer@example.invalid`. De proef controleert offerteversie, O-nummer, PDF-hash, één lokale mailaflevering, exacte kostprijsregels en vergrendelde werkbegroting. Dit blijft fixture-/loopbackbewijs, geen live acceptatie. Ook Deal-termijnen, revisiecontrole, CRM-projectoverdracht, Projectmanager en OnSite→Inzet behouden hun bestaande functionele acceptatieplicht.

Oudere modulemomentopnamen, PR-lijsten en testdetails zijn herleidbaar in [de vorige status op vaste commit](https://github.com/JohnBN1970/brebo-office/blob/f87ef35fff10c649549d5ee0e5528d86bb6847c6/docs/OFFICE_DEVELOPMENT_STATUS.md). Ze worden niet als actuele release- of functiestatus herhaald.

## Overdrachtsformat per run

| Veld | Vastlegging |
| --- | --- |
| Module | Route en functionele scope |
| Bron | Actuele develop-SHA en overlappende PR's |
| Code | Branch, PR, merge-SHA |
| Tests | CI-run, bronpoort en functionele scenario's |
| Office-test | Actieve VPS-SHA, HTTP en ingelogde acceptatie |
| Restpunten | Concrete blokkade en eerstvolgende actie |
