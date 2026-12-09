# BREBO Office — centrale ontwikkelstatus

**Bijgewerkt 9 december 2026.** GitHub en de actieve Office-test-release blijven leidend. Deze overdracht scheidt aangetoond bron-/uitrolbewijs van nog niet uitgevoerde gebruikersacceptatie.

## Calculatie — functionele afbouwbatch #2325

- [PR #2325](https://github.com/JohnBN1970/brebo-office/pull/2325) integreert de voorbereiding uit #2288 op `develop 4cea997d`, inclusief de sanering #2323, werkplek #2324, Inzet-herstel #2326 en Marketing #2327. Branch: `feature/calculation-completion-20261209`. De actuele head, verplichte checks en uiteindelijke merge staan in de PR; een tussentijdse groene bronpoort is geen volledige vrijgave.
- Gebouwd: gekoppelde bouwdeelrecepten met afhankelijke regels, exacte normen/uren/prijzen en bewaakte snapshots; materiaalkeuze en verpakking/verbruik; centrale en lokale staartkosten; bijzondere regeltypen; btw/controlestatus per regel; hoofdgroepen en drie paragraafniveaus; revisievergelijking; hoeveelhedencontrole per gebouw/type/merk/eenheid; externe CSS/JavaScript. De bestaande canonieke regels, rechten, CSRF, versiebeveiliging, offerte-/werkbegrotingsketen en audit blijven leidend.
- De nieuwe MariaDB/HTTP-fixture test daadwerkelijke sessies en formulieren, inclusief ongeldige rechten, verouderde revisies, receptafhankelijkheden, paragraaftoewijzing, regeltypen, controlemarkeringen en alleen-lezen hoeveelhedencontrole. De bronpoort draait deze en de nieuwe financiële ketentests in de **bestaande centrale pipeline**. De eerdere dubbele receptworkflows uit #2288 zijn niet overgenomen.
- **Vrijgaveblokkade:** de actuele VPS-release-route wisselt bronreleases en controleert HTTP/assets, maar voert de bestaande migratie-/activatie-installer niet uit. De nieuwe commerciële en paragraafschema's zijn additief en geregistreerd; hun schemaflags worden uitsluitend na verificatie geactiveerd. De aanwezige installer heeft nog een shared-hostingomgevingcontract. Geen ontbrekende VPS-databaserechten omzeilen, geen nieuwe sudo-/deployroute maken en geen geactiveerde schema's of ingelogde live-acceptatie claimen.
- Hele receptblokken en losse regels delen nu dezelfde native sorteerstroom onder eindparagrafen. De laatste HTTP- en echte browserdragproef bewijzen de verplaatsing met behoud van alle hoeveelheden, prijzen, brongegevens en totalen, plus afwijzing van verkeerde doelen en verouderde revisies.
- Voor de uitrol is de bestaande ingelogde Office-test-sessie opnieuw gecontroleerd: calculatie C-000009-01 opent met Gebouw #3 en drie regels voor € 1.200,00. Alleen gelezen; dit bewijst nog geen activatie of acceptatie van de nieuwe batch.
- De volledige module blijft open voor de precies afgebakende afspraken in [het calculatie-afbouwdossier](CALCULATION_COMPLETION_20261209.md): AI/tekeningen, vergelijking met een andere goedgekeurde calculatie, concrete woningtoepassingen/uitzonderingen en ingelogde VPS-vrijgave. De uitvoering in #2325 sluit deze punten niet stilzwijgend af.

## Marketing aansluiten — 9 december 2026

- Marketingaansluiting [PR #2327](https://github.com/JohnBN1970/brebo-office/pull/2327) is gemerged als `4cea997db28d771c8fe7c7c3a9344b8caf12d884`, op de actuele basis `8ee640380542350338016d4c83f97c12c0956223` inclusief werkplekbatch #2324 en Inzet-herstel #2326. De bestaande Marketing-route bevatte nog placeholders. Een echte fout in `OfficeCanonicalIntakeBuildingHandoff` liet de al gevalideerde campagne-attributie weg bij opslag; dat argument wordt nu doorgegeven en de bestaande MySQL-handoff- en HMAC-receiverproeven controleren behoud, retries en conflicten.
- Marketing leest nu de bestaande CRM-bronnen, campagnenamen, ontvangenjaarscohorten en gekoppelde deals. Geconverteerde en gearchiveerde leads blijven in de resultaten; junk is zichtbaar maar telt niet mee in de conversienoemer. CRM-doorkliks bewaren jaar, bron en exacte campagne en hebben een afzonderlijke resultaatweergave. Intake-attributie wordt uitsluitend via de bestaande gecontroleerde koppeltabel getoond, zonder tekstmatching of dubbeltelling.
- Gedeelde beschikbaarheid voor menu, startpagina en controller; de exacte VPS-testrouter activeert deze leesprojectie alleen bij bestaande CRM-, sessie- en schemagates en een nog niet ingestelde Marketingflag. Een expliciete uitgeschakelde flag blijft uit. Geen schrijfflags, ontvangers, transports, FPM-configuratie of databaseschema's worden hiermee geactiveerd.
- Leads tonen hun gecontroleerde intakeherkomst en een link naar hun deal; deals verwijzen terug naar hun oorspronkelijke lead. De bestaande intake-koppelroute krijgt gecontroleerde contextvoorinvulling met behoud van CSRF, identiteitbevestiging en CRM-rechten. Documenten en projectreferenties openen bestaande geautoriseerde dossiers.
- De ontvangstroute behoudt de strikte gedeelde-hostinggrens en accepteert daarnaast alleen de exacte VPS-testhost, routerflag, database en databasegebruiker. Ontvangst blijft afzonderlijk beveiligd met de bestaande receiverflag, bronsecret, HMAC en replaycontrole; deze batch activeert geen extern websiteverkeer.
- Alle 27 PR-workflows slaagden op de definitieve head `b907faaac03b0feb5fb585ba003925d30f820f2d`. De [centrale bronpoort 48419125915](https://github.com/JohnBN1970/brebo-office/actions/runs/48419125915) bevestigt MySQL8-cohortreconciliatie, echte CRM edit/save/audit, bestaande regressies en 36 Chromium-scenario's met fictieve gegevens, zonder fouten. De Marketingweergave is ook visueel beoordeeld op 1440 px in dagmodus en 390 px in nachtmodus. De afzonderlijke [MySQL-handoff](https://github.com/JohnBN1970/brebo-office/actions/runs/48419126072), [HMAC-receiver](https://github.com/JohnBN1970/brebo-office/actions/runs/48419125407) en [intake-integratie](https://github.com/JohnBN1970/brebo-office/actions/runs/48419125528) slaagden eveneens.
- De [centrale develop-uitrol 48420058112](https://github.com/JohnBN1970/brebo-office/actions/runs/48420058112) en [VPS-job 148719899256](https://github.com/JohnBN1970/brebo-office/actions/runs/48420058112/job/148719899256) slaagden: `VPS_RELEASE_DEPLOYED=4cea997db28d771c8fe7c7c3a9344b8caf12d884`, `VPS_ACTIVE_RELEASE_SHA_MATCH=PASS`, vijftien CSS-assets en `VPS_MARKETING_RUNTIME=LOGIN_REQUIRED`. Dit is vastgesteld op 9 december om 23:27 CET.
- Ingelogde gegevensacceptatie op die release, 9 december om 23:29 CET: Marketing verschijnt in menu en startpagina; bronfilter wordt in het nieuwe-leadformulier overgenomen; een herkenbaar fictieve lead is geregistreerd en teruggelezen; Marketing en CRM tonen dezelfde jaar-/bron-/campagneselectie. Campagne is vervolgens bewerkt, opnieuw teruggelezen en de testlead is gearchiveerd. Marketing en Alle resultaten behouden het historische resultaat; de gewone Werkvoorraad bevat de testlead daarna niet meer. Geen echte relaties/gebouwen gewijzigd of berichten verzonden.
- De eerste live schermproef vond nog ontbrekende gedeelde navigatie en opmaak op Marketing zelf. Oorzaak: de controller zette geen expliciete HTML-`Content-Type`, waardoor de bestaande navigatiebuffer de pagina oversloeg. De controller zet die header nu; de HTTP-fixture gebruikt voortaan de echte `OfficeNavigation::register()` in plaats van geforceerde HTML-decoratie. De regressie is eerst rood en na herstel groen aangetoond voor gevulde, lege en ontbrekende gegevens. De bestaande 36 browsergevallen controleren nu ook expliciet de unieke shell, hoofdnavigatie en daadwerkelijk geladen gedeelde CSS/themascript. Het definitieve herstel-, uitrol- en visuele acceptatiebewijs staat bij de [Marketingvrijgave #2327](https://github.com/JohnBN1970/brebo-office/pull/2327); een alleen-documentatie-SHA leidt niet tot een nieuwe functionele vrijgavelus.
- Live open: de afzonderlijke gecontroleerde intakeherkomst meldt nog niet beschikbaar. De vereiste bestaande intake-/koppelschemagates en externe ontvangst zijn op de VPS niet functioneel vrijgegeven. De geslaagde MySQL-handoff-/receivertests zijn geïsoleerd ketenbewijs, geen bewijs van werkelijk websiteverkeer. Geen flags of schema's omzeilen.
- [Marketingdossier](marketing/office-test-marketing-foundation.md) beschrijft de gegevensgrenzen en wat wel/niet wordt gemeten. Oudere campagnebeheer-PR #2033 en Drupal-publicatie-PR #425 zijn beoordeeld als afzonderlijke onvoltooide ontwikkelingen; geen blinde merge of tweede CRM. Campagneplanning, budgetbeheer en website-/social-publicatie zijn geen onderdeel van deze lees- en ketenaansluiting.

## Ingelogde saneringsacceptatie — 9 december 2026

- De gebruiker heeft in de overgedragen Office-test-browser aangemeld. De sessie toont de echte werkplek en bestaande projectrechten. De eerdere aanmeldblokkade is daarmee opgeheven.
- Ingelogd gelezen: werkplek en projectdashboard; projectenlijst, zoeken, Gantt en Kanban; testproject en werkbegroting; gebouwenlijst, gebouwendossier en projectkoppeling; Inzet-planning, OnSite-apparatenoverzicht en urencontrole; Finance-overzicht, inkoopregister en nieuw-inkoopformulier. Projectzoeken is daadwerkelijk toegepast; projectdetails in de urencontrole zijn uitgeklapt. Er zijn geen gegevens, rechten, activaties, boekingen of betalingen gewijzigd.
- Twee gerichte fouten gevonden: de projecturen-caller cast de stringidentiteit ten onrechte naar int; de projectkaart geeft diezelfde string juist aan een int-parameter. Beide komen vóór de databasequery in de bestaande foutafhandeling terecht. Review vindt dezelfde typefout bij de native beheerrechtencontrole vóór zoneopslag. De betrokken code stond ongewijzigd in de saneringsbasis en bleef ook na #2324 aanwezig. Herstel via [PR #2326](https://github.com/JohnBN1970/brebo-office/pull/2326) op `fix/office-test-inzet-identity-types-20261209`: de stringidentiteit blijft intact voor de urenlezer; de twee native int-grenzen valideren een canoniek positief geheel getal zonder rechtenverruiming. Vrijgave vereist de bijbehorende PR-controles, uitrol en nieuwe ingelogde proef. De definitieve PR-status en het uitrolbewijs blijven leidend.
- Kwaliteit blijft geblokkeerd. Browserincident `cae4994e41629709` op `/office-test/kwaliteit?project_id=1` is door [VPS-job 148702629341](https://github.com/JohnBN1970/brebo-office/actions/runs/48415265585/job/148702629341) bevestigd als `PDOException`, SQLSTATE `42S02`, in `PdoOfficeGovernanceStore.php:19`. Dit wijst op een ontbrekende tabel; de specifieke tabel is zonder bevoegde schema-inspectie niet vastgesteld. De bestaande deployidentiteit heeft daarvoor geen beschikbare beperkte VPS-diagnostiek. Geen schema of autorisaties aangepast; foto-/markeracceptatie is hierdoor niet uitgevoerd.
- Lege weeklijsten en ontbrekende begrotings-/kostenbronnen zijn zichtbaar als leeg of niet beschikbaar. Deze leesproef bewijst geen volledige OnSite-registratie/goedkeuring, kostenreconciliatie of negatieve rechtenproef met een tweede identiteit. De concrete acceptatieresultaten en opvolging staan bij [sanerings-PR #2323](https://github.com/JohnBN1970/brebo-office/pull/2323).

## CompanyControl-werkplek — 9 december 2026

- De gebouw-/Finance-batch [PR #2319](https://github.com/JohnBN1970/brebo-office/pull/2319) is gemerged als `d58e0eef58d805e390d1d8063ae794021b3d479c`. Alle 23 PR-workflows slaagden. Centrale [push-run 48410438749](https://github.com/JohnBN1970/brebo-office/actions/runs/48410438749) bevestigt een geslaagde bronpoort en VPS-release van die exacte SHA, inclusief CSS-responscontroles. De loginredirect is bereikbaar; ingelogde gebruikersacceptatie is niet uitgevoerd.
- Vervolgbatch [PR #2324](https://github.com/JohnBN1970/brebo-office/pull/2324) is gemerged als `077a589d0a523f97e657785da8d799bfa6b1fb71`: gedeelde navigatie, leesbare dashboards, logische CRM-formulieren, gebouwcontext op iedere projecttab en geautoriseerde projectdocument-/rapportage-ingangen. Zie [de werkplekstructuur](COMPANYCONTROL_WORKSPACE_STRUCTURE.md) voor de samenhang en de begrenzing.
- De batch herstelt tevens een variabeleoverschrijving die Dashboardbouwer/Wallboard kon laten vastlopen, behoudt formulierinvoer bij validatiefouten en scheidt onbekende financiële gegevens van bevestigde nulwaarden. De bestaande autorisaties, CSRF, revisies, financiële opslag en offerteketen blijven leidend. De Financecockpit begint direct met één financiële hoofdweergave; dubbele generieke Finance-kaarten zijn verwijderd. Actieve dashboardtabs behouden ook in nachtmodus voldoende tekstcontrast.
- Alle 32 PR-workflows slaagden op de definitieve head `3f5794e9658f5dee131b904a76f884928cf03b99`. De centrale [bronpoort 48414704126](https://github.com/JohnBN1970/brebo-office/actions/runs/48414704126) controleerde PHP 8.3, MariaDB/MySQL, 42 Rapportagestudio-testbestanden en 24 echte Chromium-scenario's op 1440/390 px in dag-/nachtmodus. Artefact `companycontrol-workspace-browser` bevat schermafbeeldingen en meetresultaten. De [centrale uitrol 48415265585](https://github.com/JohnBN1970/brebo-office/actions/runs/48415265585) bevestigt `VPS_RELEASE_DEPLOYED=077a589d0a523f97e657785da8d799bfa6b1fb71`, `VPS_ACTIVE_RELEASE_SHA_MATCH=PASS` en veertien CSS-assets. Dit is geen ingelogde runtimeacceptatie.
- Open: ingelogde Office-test-acceptatie; ontbrekende native inspectie-/losse Offertestudio-handler; niet-aangesloten algemene documentcreatie buiten projecten. Een in het eerdere VPS-log aanwezige governance-fout `42S02` is geen bewijs van een werkende kwaliteitsmodule. Geen migratie, website- of productie-uitrol binnen deze batch.

## Actuele bron en vrijgave

| Onderdeel | Aangetoond bij deze actualisatie |
| --- | --- |
| Ontwikkelbasis | `develop a59d045944171ddbc7ccdaaecb448d88b47d6d00`, inclusief gebouw-/Finance-PR #2319, sanering #2323, werkplek #2324, Inzet-herstel #2326, Marketing #2327 en calculatiebatch #2325 |
| Functioneel gecontroleerde Marketingrelease | [Run 48420058112](https://github.com/JohnBN1970/brebo-office/actions/runs/48420058112): bronpoort en VPS-job geslaagd; `VPS_RELEASE_DEPLOYED` en `VPS_ACTIVE_RELEASE_SHA_MATCH=PASS` voor `4cea997db28d771c8fe7c7c3a9344b8caf12d884`, gemeten 9 december om 23:27 CET. Afsluitende opmaakherstelrelease en browserbewijs bij [#2327](https://github.com/JohnBN1970/brebo-office/pull/2327). |
| HTTP en assets | Login HTTP 200; anonieme dashboard-/hoofdroute en Marketing HTTP 302; vijftien CSS-assets PASS in hetzelfde releaselog |
| Sanering in deze wijziging | [PR #2323](https://github.com/JohnBN1970/brebo-office/pull/2323) bundelt batches 11–13. Verwijderbesluiten en behouden afhankelijkheden staan in [de repositoryaudit](OFFICE_REPOSITORY_SANITATION.md). Lees de actuele PR- en Actions-status voor de uiteindelijke merge en release; bovenstaande SHA is het gecontroleerde vertrekpunt. |
| Ingelogde acceptatie | Marketing/CRM: fictieve lead registreren, campagne bewerken, teruglezen, archiveren en behoud in historische resultaten bewezen. Eerdere project-/Inzet-/Finance-leesproef en concrete resterende blokkades staan hierboven. |
| Productie en website | Buiten scope; geen productie-uitrol of website-/integratie-API-bronwijzigingen in deze sanering |

## Verplicht voor iedere ontwikkelchat

1. Lees `AGENTS.md` en `docs/OFFICE_TEST_DEVELOPMENT_PIPELINE.md`.
2. Controleer **opnieuw** de actuele `develop`-HEAD, open PR's, overlappende wijzigingen en Actions. Vertrouw nooit blind op vorige chats of deze momentopname.
3. Hergebruik bestaande code. Werk via een eigen branch en PR. Omzeil branchbeveiliging of verplichte checks nooit.
4. Volg de bestaande centrale Office-test-pipeline; maak geen parallelle deployworkflow. Controleer na merge de VPS-release-SHA en de echte ingelogde gebruikersketen. Groene CI of SHA-match is geen functionele acceptatie.
5. Rapporteer `werkt / getest / blokkeert`, inclusief PR, merge-SHA, run, VPS-acceptatie en open punten. Werk deze overdracht bij bij wezenlijke wijzigingen, steeds met actuele GitHub-verificatie.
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
