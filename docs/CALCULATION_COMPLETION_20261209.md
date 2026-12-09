# CompanyControl — calculatie-afbouw 9–10 december 2026

## Status en bron

Uitvoeringsopdracht: de calculatiemodule afronden conform de gemaakte afspraken, met behoud van bestaande architectuur, gegevens, rechten en de centrale Office-test-pipeline.

[PR #2325](https://github.com/JohnBN1970/brebo-office/pull/2325) is na 31 geslaagde controles gemerged als `a59d045944171ddbc7ccdaaecb448d88b47d6d00`. De eerdere voorbereiding uit #2288 en develop-batches #2323, #2324, #2326 en #2327 zijn geïntegreerd. De centrale uitrol is geslaagd via [run 48420854624](https://github.com/JohnBN1970/brebo-office/actions/runs/48420854624), met `VPS_RELEASE_DEPLOYED=a59d045944171ddbc7ccdaaecb448d88b47d6d00`, `VPS_ACTIVE_RELEASE_SHA_MATCH=PASS` en de nieuwe calculatiestylesheet. Het uiteindelijke jobresultaat en de actieve release blijven leidend. Dit dossier maakt onderscheid tussen geïmplementeerde bron, geïsoleerde ketentests en daadwerkelijke Office-test-vrijgave. **De gehele module is nog niet functioneel vrijgegeven.**

## Functioneel aangesloten

| Onderdeel | Gedrag en borging |
| --- | --- |
| Gebouw en bouwdeel | Het bestaande Deal-gebouw en zijn bouwdeelrevisie blijven de bron. Een afwijkend calculatieaantal verandert de gebouwgegevens niet. |
| Gekoppelde recepten | Aantal, maatvoering, normen, materiaalverbruik, verlies en verpakkingen rekenen gezamenlijk door. Een bronregel mag andere regels aansturen. Onbekende verwijzingen en cycli blokkeren. |
| Prijs- en normbronnen | Artikel-/prijsversie en tarief worden als snapshot behouden. Een expliciete prijsactualisering haalt nieuwe waarden op. Gewone wijzigingen verwijderen geen andere kostencomponenten of bestaande correcties. |
| Receptafwijkingen | Handmatige aantallen en nulregels blijven bewaard en herstelbaar. Afhankelijke bronregels worden gezamenlijk via het recept gewijzigd; een losse bewerking die afgeleide bedragen inconsistent zou maken, wordt geweigerd. |
| Commerciële opbouw | Centrale AK, risico en winst; lokale percentages per recept; zichtbare overerving en herstel; optionele toelichting; één centrale commerciële correctie. Geen tweede opslag over al toegerekende opslagen. |
| Bijzondere regeltypen | Normaal, stelpost, optie, notitie, verdisconterend en verrekenbaar volgen de bestaande domeinbetekenis. Opties blijven buiten de basis, notities dragen geen bedrag bij, werkelijke aantallen zijn expliciet en verdelingen tellen hun bronbedrag eenmaal. |
| Controle en btw | Btw van de kostenregel en de handmatige OK-status zijn bewerkbaar. Een inhoudelijke regel-/receptwijziging maakt de eerdere controle ongeldig. Wijzigingen blijven auditbaar. |
| Indeling | Bestaande hoofdgroepen met NL-SfB/STABU/vrije code zijn uitgebreid met maximaal drie paragraafniveaus. Regels worden aan eindparagrafen gekoppeld. Het onderverdelen van een bestaande groep neemt zijn directe regels mee naar de nieuwe eindparagraaf, binnen dezelfde transactie. |
| Blokvolgorde | Hele recepten en losse regels delen één sorteerstroom en kunnen binnen of tussen eindparagrafen worden verplaatst. Alle subregels blijven bij elkaar. Formulier- en browserproeven controleren slepen, handmatig verplaatsen en exact bron-/bedragbehoud. |
| Vergelijking | Twee betrouwbare revisiemomenten van dezelfde calculatie, of een moment tegenover actueel, tonen verschillen in hoeveelheden, normen, prijzen, componenten, commerciële gegevens en indeling. De vervolgbatch voegt een andere goedgekeurde offerte-/calculatieversie toe met afzonderlijke dossierautorisatie, exacte bronhash en historische momentopname. Ontbrekende historische waarden blijven onbekend. |
| Projectscope | De bestaande project → gebouw → woningtype → Office-calculatiekoppeling is hersteld met atomische bulk, bestaand gebouwauditlog, revisiecontrole en exact calculatiegrant. Office-ID en lokaal Calc-ID blijven gescheiden. Geen financiële kopie of nieuw woningmodel. |
| Hoeveelhedencontrole | Aanvraag tegenover gebouwbron per gebouw/blok, woningtype, merk en eenheid; afzonderlijke totalen voor stuks, m en m². Geen aanvraag is onbekend; expliciet nul is nul. Meerdere werkzaamheden tellen een fysieke bouwdeelbron niet dubbel. |
| Offerte en werkbegroting | Het exacte commerciële resultaat komt in het nieuwe offerteconcept. Eerder uitgegeven versies blijven onveranderlijk. Opties/notities en werkelijke aantallen worden in de overdracht consequent verwerkt; de vergrendelde werkbegroting bevat directe kosten. |
| Werkplek | Gemeenschappelijke externe CSS en JavaScript; materiaal kiezen/vervangen; inklappen/pinnen; receptregels verplaatsen met slepen of toetsenbordknoppen; duidelijke foutmeldingen en behoud van invoer waar mogelijk. |

De berekening gebruikt BCMath en de bestaande vijf kostencomponenten. Recept- en regelgedrag worden als versiegebonden metadata bij de bestaande canonieke regels bewaard; er is geen tweede financiële regelopslag. Wijzigingen moeten de bestaande autorisatie, conceptstatus, CSRF en revisiecontrole passeren.

## Exacte acceptatievoorbeelden

- Het gekoppelde recept met 16 elementen rekent 24 arbeidsuren. Na expliciet wijzigen naar 17 wordt dit 25,5 uur; de gebouwbron blijft 16. In de volledige kostenfixture veranderen de directe kosten van € 2.640 naar € 2.812,50, met afzonderlijke verbruiks- en verpakkingshoeveelheden.
- De regeltypenfixture houdt € 300 opties buiten de basis, geeft een notitie geen financieel effect, verwerkt een expliciet werkelijk aantal en verdeelt € 30 precies eenmaal. € 885 directe kosten gaat via € 973,50 verkoop naar een vergrendelde werkbegroting van € 885.
- De De Zalmen-referentie rekent 279 stuks, 1.151,0367 m² en 2.262,1200 m. De tussentijdse oppervlakte houdt acht decimalen; afronding per stuk vóór vermenigvuldiging is hersteld.
- De daadwerkelijke HTTP-proeven gebruiken fictieve gebruikers, bestaande sessies/CSRF en een lege MariaDB-testdatabase. Zij controleren ook 403/409/422, audit-terugrol, ongewijzigde gebouwgegevens en ongewijzigde historie bij alleen-lezen vergelijking.

Deze voorbeelden zijn testgegevens, geen nieuwe bedrijfsnormen, prijzen of standaardpercentages.

## Test- en deploymentbewijs

De nieuwe regressies staan in `OfficeCalcBuildingRecipeIntegrationTest`, `OfficeCalcBuildingRecipeDependenciesTest`, `OfficeCalcCommercial*Test`, `OfficeCalcLineRules*Test`, `OfficeCalcHeadingDraftIntegrationTest`, `OfficeCalcStructureRepositoryTest`, `OfficeCalcBlockOrder*Test`, `OfficeCalcDraftComparisonTest`, `OfficeCalcQuantityControl*Test`, `OfficeCalcTypedQuantitySourceTest` en `OfficeCalcDeZalmenQuantityRegressionTest`.

`scripts/ci/test_calc_workbench_http.php` oefent de werkelijke login- en formulierhandlers op MariaDB. De bestaande `OfficeIssuedQuotationChainMariaDbTest.php` blijft de uitgifte-/PDF-/acceptatie-/werkbegrotingsketen controleren. De fixture is aangevuld met het bestaande canonieke `line_type`-veld; financiële of autorisatiecontroles zijn niet versoepeld. De bestaande Chromium-controles beoordelen de werkplek met externe assets en CSP.

De centrale `.github/workflows/office-test-all-modules-auto.yml` is uitgebreid. Geen tweede deploymentpipeline. De uiteindelijke PR-checks, merge-SHA en centrale push-run zijn de bron voor de release-uitkomst; een lokale test of een eerdere groene commit is daarvoor onvoldoende.

## Schema en daadwerkelijke blokkade

Twee additieve uitbreidingen zijn geregistreerd in de bestaande installer:

1. Commerciële versievelden en expliciete receptpercentages in `office-calc-commercial-20261209.sql`.
2. Een optionele parentverwijzing in de bestaande hoofdgroeptabel, via `office-calc-structure-20261209.sql`.

De helpers controleren database-identiteit, migratiechecksum en schema. De commerciële en structuurflags worden pas na verificatie gezet. De migraties zijn met dezelfde MariaDB-fixture tweemaal uitgevoerd om herhaalbaarheid te controleren.

De actuele VPS-deployer is `scripts/deployment/deploy_office_test_vps.sh`, als `brebo-deploy` onder `/srv/brebo/office-test`. Deze wisselt een exacte Git-release, voert HTTP-/assetcontroles uit en kan bij een mislukte healthcheck terugrollen. Hij voert geen database-installer of flagactivering uit. De bestaande `office_test_environment.php` beperkt zijn configuratie tot de oudere shared-hostingomgeving. De beschikbare VPS-route biedt geen bestaande bevoegdheid om de root-beheerde database-/FPM-configuratie te lezen of te wijzigen.

**Eerstvolgende noodzakelijke stap:** met de bestaande bevoegde VPS-beheerroute het actuele testconfiguratie-/migratiecontract verifiëren, de geregistreerde uitbreidingen installeren en de flags controleren. Geen geheime configuratie naar logs kopiëren en geen nieuwe privileges of tweede deploymentroute aanmaken. Daarna met een aangemelde Office-gebruiker de gehele keten op de actieve release doorlopen. Een bereikbare login en een SHA-match gelden niet als deze acceptatie.

## Derde functionele bronbatch: AI, documentreview en woningen

De derde batch is via [#2334](https://github.com/JohnBN1970/brebo-office/pull/2334) gemerged als `629ecd37356fba2eb76882a2d14bd4d0a3827361`, na 13 geslaagde workflows. [Centrale run 48430300385](https://github.com/JohnBN1970/brebo-office/actions/runs/48430300385) en [VPS-job 148756468914](https://github.com/JohnBN1970/brebo-office/actions/runs/48430300385/job/148756468914) bevestigen de exacte actieve release en assets op 10 december om 00:29 CET. Ingelogd rond 00:31 CET: drie bestaande regels voor € 1.200,00 en de revisievergelijking intact, nieuwe document- en AI-panelen zichtbaar. De specialist en commerciële opslag melden niet vrijgegeven; documentopname/bouwdelenregister meldt voor dit account geen toegang. Geen gegevens of rechten gewijzigd. **Bron uitgerold; volledige functionele Office-test-vrijgave blijft geblokkeerd.** Het definitieve bewijs staat in dezelfde PR.

| Onderdeel | Aangesloten gedrag | Bewijs en begrenzing |
| --- | --- | --- |
| AI-route | Bestaande `/v1/agent/propose` met bestaande HMAC, replay-, gebruiks- en budgetbewaking. De engine krijgt alleen geselecteerde calculatieregels, een bouwdeel en expliciet toegankelijke goedgekeurde projectkennis. | 57 bestaande en nieuwe Integration API-tests; typecheck en pakketproef zonder deployment. Geen algemene Deal-/bedrijfskennisrechten toegekend. |
| AI-beoordeling | Regel-, norm- of receptvoorstel blijft apart opgeslagen totdat een mens toepast, aanpast of afwijst. Onbekende norm/prijs blijft null. Toepassing loopt door dezelfde canonieke repository, bron-/revisiecontrole, kostenkern en audittransactie. | SQLite-integratie met echte repository en kernel, rechtintrekking, stale/provider-race, idempotency en auditrollback. Twee echte MariaDB-verbindingen bewijzen dat een oude kennis-snapshot geen intrekking of nieuwe kennisrevisie omzeilt. |
| Documentmeetstaat | Bestaand documentregister en onveranderlijk origineel → herkenning → expliciete review → bestaand gebouwbreed bouwdeel → receptmaten. Alle documentcontexten moeten toegankelijk blijven. | Echte MariaDB/login/HTTP-proef: herkennen 16, bewust corrigeren naar 17, oorspronkelijke 16 en bronregel/pagina behouden, revisie-update, SHA-byteafwijking en ingetrokken toegang afwijzen. Financiële calculatie blijft tijdens bronpublicatie onveranderd. |
| Tekeningenbegrenzing | Parser verwerkt gestructureerde tabellen met merk/positie, aantal en expliciete maateenheden; PDF/afbeelding gebruikt de bestaande beheerde tekstherkenning. | Geen claim van autonome CAD-/plattegrondinterpretatie. Ontbrekende of dubbelzinnige eenheden blijven onbekend. Bouwdelen met woningtypehoeveelheden worden niet met gebouwtotalen overschreven. |
| Broncontrole | Reviewgegevens blijven tijdelijk server-side; aanvaarde herkenning en correctie staan in het bestaande gebouwauditlog. Herbeoordeling wordt geweigerd bij gewijzigde documenthash/context of bronrevisie. | Geen nieuwe documenttabellen of `nid`-conversies. Volledige-formuliermarker en daadwerkelijke twee-PDO-raceproef blokkeren gedeeltelijke publicatie en dubbele merken. |
| Concrete woningen | Bestaande native woning-ID's, expliciete typehoeveelheid, geselecteerde woningen en afwijkende aantallen/uren per receptregel. Leeg erft; nul is nul. | Pure/SQLite/MariaDB en echte HTTP-proeven. Woningtypefilter, apart gebouwrecht, gewijzigde bron/intrekking, behouden snapshots en rollback. Verlies/verpakkingen eenmaal over het totaal. |
| Schermbediening | Bron opnieuw controleren zonder opslag, gecontroleerde documentmaten laden, expliciet kiezen/herzien, invoer behouden, overgrote formulieren blokkeren. | Chromium onder bestaande CSP; wijzigen van bouwdeel wist oude maatvoering; woningmodus verzendt geen verborgen inactieve velden. Veertien tekst-/achtergrondcombinaties in dag en nacht. Native review- en woningformulieren ook visueel gecontroleerd. |

## Schema, migratie en uitrolgrens van deze batch

De bestaande installer bevat nu ook `calc-ai-proposals-20261210-v1` met exact gereviewde SQLbytes. De bestaande tabelidentiteiten `office_calc_ai_proposals` en `office_calc_ai_proposal_events` blijven behouden; afwijkende oude/partiële experimentele schema's blokkeren vóór DDL. De migratie- en preflightproeven controleren typen, defaults, indexes, foreign keys, historiebehoud, herhaling en callertransacties op MariaDB. De AI-opslagflag wordt uitsluitend na verificatie gezet en activeert geen provider.

De bestaande VPS-preflight heeft afzonderlijke alleen-lezen `--plan-workbench` / `--check-workbench` en `--plan-ai-proposals` / `--check-ai-proposals`. De plannen tonen uitsluitend geregistreerde migraties, checksums en schema-acties. Zij wijzigen geen gegevens, configuratie, privileges of PHP-FPM. De huidige VPS-brondeployer voert deze migraties nog steeds niet uit. De bestaande shared-hostingomgevinggrens is niet verbreed.

De sessie heeft geen callable Hostinger/VPS-beheerverbinding met de bestaande root-beheerde configuratie. De concreet voorbereide migraties moeten daarom via die bestaande bevoegde route worden geïnstalleerd en geverifieerd voordat volledige Office-test-vrijgave mogelijk is. Ook de nieuwe agentroute vereist een afzonderlijke release via het bestaande Integration API-contract; in deze batch wordt geen productie-Worker gedeployd. Een ontbrekend providersecret is niet vastgesteld en wordt niet verondersteld.

De normale leveranciersofferte-/materiaalimport blijft via het bestaande materiaalregister en de gecontroleerde cataloguskeuze werken. Documentmeetstaten zijn geen vervanging van die prijsimport. De vierde batch hieronder sluit de exacte fysieke materiaal- en arbeidsurenmetadata in de uitgifte → werkbegroting-overdracht aan. Dit bewijst geen complete bestellijst, deelleveringen of inkoopketen.

## Vierde functionele bronbatch: exacte uitvoeringsoverdracht

[PR #2335](https://github.com/JohnBN1970/brebo-office/pull/2335), branch `feature/calculation-execution-handoff-20261210`, gestart op `629ecd37356fba2eb76882a2d14bd4d0a3827361` en geïntegreerd met actuele develop `296b318d0c650840e091b75105f550bca1e3a34f` inclusief Marketing #2333. Status **in controle**: implementatie, onafhankelijke review en gerichte regressies geslaagd; definitieve GitHub-checks, uitrol en echte Office-test-keten blijven afzonderlijke stappen.

De geaccepteerde offerteversie is de onveranderlijke bron voor de werkbegroting. Een nieuwe `execution_snapshot` staat naast de bestaande financiële `lines` in het bestaande `cost_json`. De offerte bewaart uitsluitend een schemamarker voor deze binding; interne uitvoeringsmetadata komt niet in de klant-PDF. Er zijn geen nieuwe tabellen, budgetkolommen of alternatieve financiële regels.

| Onderdeel | Vastgelegd gedrag |
| --- | --- |
| Fysieke bron | Eén unieke bronregel met contract- en effectieve hoeveelheid, eenheid, oorspronkelijke netto-invoer, regeltype en basisdeelname. Meerdere financiële componentregels tellen de fysieke bron eenmaal. Nulprijsregels en uitgesloten opties blijven behouden. |
| Arbeid | Exacte bronuren, contracturen, norm, normdriver, tariefcode en normbron. Echte receptarbeid toont factor plus meetbasis; een materiaalfactor wordt niet als arbeidsnorm gebruikt. Ontbrekende uren blijven onbekend en het totaallabel noemt een gedeeltelijk budget. |
| Materiaal | Canonieke leverancierartikel-/prijsversie en opgeslagen prijsbron. Totalisatie uitsluitend per artikelidentiteit en eenheid; geen matching op vrije omschrijving. Behoefte, aankoophoeveelheid, verpakkingsgrootte en aantal verpakkingen blijven afzonderlijk. |
| Precisie | De fysieke uitvoeringssnapshot gebruikt vier decimalen. Een afleiding als 1,2345 verpakking × 0,3333 kg = 0,41145885 kg wordt niet naar vier decimalen afgerond: fysieke hoeveelheid onbekend met verklaring, canoniek verpakkingsaantal intact. |
| Historie | Lezen via exacte acceptatierevisie, uitgegeven offertehash, kostenhash, calculatie-identiteiten en vastgestelde financiële baseline. Geen actuele calculatie- of cataloguswaarden achteraf invullen. Oude uitgiften zonder snapshot blijven financieel bruikbaar en tonen uitvoering onbekend. |
| Acceptatie | De native transfer valideert de binding opnieuw binnen de bestaande project-/acceptatietransactie. Een nieuwe schemamarker zonder verplichte metadata, hashafwijking of gewijzigde baseline blokkeert. |
| Werkbegrotingsscherm | Geautoriseerd overzicht van vastgelegde hoeveelheden, normuren en materiaalbronnen; opties buiten de basis; contract/werkelijk/netto expliciet. Gedeelde externe CSS, geen nieuwe schrijfacties of bestelknoppen. |

De bestaande materiaalprojectie voor bestellingen/ontvangsten gebruikte soms het oude integerplaatsvulveld terwijl een exacte decimale hoeveelheid beschikbaar was. Zij gebruikt nu die decimale hoeveelheid, maar blijft een model in duizendsten: 1,2340 wordt exact 1234 duizendsten; 1,2345 krijgt een expliciete niet-match en wordt niet afgerond. Het uitvoeringspaneel ondersteunt die vierde decimaal wel. De afzonderlijke bestel- en ontvangstmodule is hiermee niet volledig op vier decimalen vrijgegeven.

### Gerichte bewijzen

23 gerichte regressies en lint van de 14 gewijzigde/nieuwe domein-PHPbestanden slagen. De onafhankelijke review bevestigt bronbinding, oude uitgiften, late prijswijzigingen, ontbrekende metadata, unieke fysieke regels, opties, nulwaarden, HTML-escaping, artikelidentiteiten, normbetekenis en decimale exactheid.

De uitgebreide bestaande `OfficeIssuedQuotationChainMariaDbTest.php` doorloopt echte login/CSRF, concept, prijsversie, O-nummer, PDF, één lokale mailcapture, klantacceptatie, native project/baseline en echte `ProjectBudgetPanel::render`. Eén fysieke bron van **1,2345 m en 0,6172 uur** met artikel 77/prijs 88 behoudt twee financiële componentregels zonder dubbeltelling. Een trigger corrumpeert de kostenhash midden in de echte acceptatie. Project, memberships, acceptatie, transfer, baseline en regels rollen terug en de oorspronkelijke bronbytes blijven intact. Daarna slaagt de normale keten. Alle data is fictief; geen externe mail.

De vier nieuwe proeven `OfficeCalcExecutionSnapshotTest`, `OfficeCalcExecutionHandoffReadModelTest`, `OfficeCalcMaterialQuantityPrecisionTest` en `ProjectBudgetExecutionPanelTest` staan in de bestaande centrale bronpoort. De bestaande offertecontext- en volledige MariaDB-keten blijven in `office-deal-regression`. De bestaande rapport→calculatie→budgetterugrol is eveneens op echte MariaDB geslaagd. Definitieve release- en acceptatiegegevens worden na merge in dezelfde functionele PR vastgelegd.

De daadwerkelijke schermreview vond nog witte geneste secties met lichte nachttekst in het budgetpaneel. Ook veroorzaakten twee bestaande financiële tabellen 96 px paginaoverflow op een viewport van 390 px. Deze zijn binnen dezelfde batch hersteld met de bestaande themakleuren en eigen focusbare tabelscrollregio's. De gerichte hertest van de echte renderer en gedeelde navigatie op 1600 en 390 px slaagt in dag en nacht: documentbreedte gelijk aan viewport, laagste gemeten contrast 4,76:1 in dag en 7,80:1 in nacht, werkende bronuitklappers en geen JavaScriptfouten. De bestaande werkplek-browserpoort bevat nu ook deze native budgetfixture. Alle 40 gevallen op 1440/390 px in dag en nacht slagen lokaal. Deze rendererproef is visueel bewijs; de afzonderlijke echte MariaDB/HTTP-acceptatie bewijst de rechten en financiële keten.

Na integratie met develop `296b318d` zijn alle vijf aanvullende Marketing-scenario's en de volledige uitvoeringstoets behouden. De samengevoegde bestaande browsergate slaagt lokaal voor **60/60 gevallen**: 15 scenario's op 1440/390 px in dag en nacht. De centrale bronpoort bewaart beide moduleketens. Definitieve GitHub-checks worden op deze geïntegreerde head opnieuw uitgevoerd.

## Ingelogde controle en gerichte vervolgbatch

Op de actieve `a59d0459`-release is calculatie C-000009-01 daadwerkelijk geopend. De drie bestaande regels en het totaal van € 1.200,00 bleven gelijk. De hoeveelhedencontrole toont de juiste gebouwcontext zonder ontbrekende hoeveelheden als nul te veronderstellen. De ingelogde vergelijking van registratie #1 met actueel toont één gewijzigde regel en € 1.550,00 → € 1.200,00. Alleen gelezen; geen calculatiegegevens, revisies of offertes gewijzigd.

De staart toont expliciet dat opslag van commerciële percentages nog niet is vrijgegeven. Deze concrete live-uitkomst bevestigt de hierboven beschreven activatiegrens. Een screenshot toonde daarnaast lichte tekst op vaste witte vlakken in nachtmodus. De vervolgbatch vervangt die calculatiekleuren door de bestaande Office-themetokens; de bestaande Chromium-proef controleert nu twaalf representatieve tekst-/achtergrondcombinaties in zowel dag- als nachtmodus, inclusief formulier, elementenboom, tabelstrepen, vaste kolommen en controlestatussen.

De referentielezer vergelijkt uitsluitend exact gebonden goedgekeurde offerteversies. Actuele bronregels mogen alleen als historische bron dienen bij dezelfde volledige hash; anders is een controleerbare oude auditmomentopname vereist. Huidige goedkeuring wordt nooit op een andere historische versie toegepast. De MariaDB/HTTP-proef bewijst dat een later gewijzigde bron (16 → 18) de goedgekeurde referentie (16) niet verandert en dat vergelijking geen audit- of offertebytes wijzigt.

Tussen verschillende calculaties worden alleen unieke canonieke leverancierartikelen met dezelfde eenheid als overeenkomstige regels behandeld. Andere regels blijven expliciet alleen in de ene of andere calculatie staan. Regelhoeveelheden, uren en componenten worden per eenheid vergeleken, zonder ze als fysieke bouwelementtotalen uit te leggen.

`OfficeHousingCalculationScopeWriterTest.php` en `OfficeHousingCalculationScopeHttpTest.php` bewijzen dat Office-calculatie 9001 niet wordt verwisseld met lokaal Calc-ID 41, dat een projectgrant zonder exact calculatiegrant onvoldoende is, en dat bulk-/auditfouten terugrollen. De bestaande hoeveelhedenlezer rekent 1,1250 per woning × 8 woningen = 9,0000; financiële en bronregels blijven gelijk. De HTTP-fixture vereist een lege loopback-CI-database, ruimt uitsluitend eigen tabellen op en draait vóór de bestaande Rapportagestudio-bootstrap.

De vervolgcode en zijn tests horen bij `feature/calculation-reference-completion-20261209`. De bijbehorende PR, checks en definitieve centrale uitrol bepalen zijn vrijgave; bovenstaand livebewijs geldt voor de eerste gemergede release, niet automatisch voor de vervolgbatch.

## Definitieve vrijgave van referentie-/scope-/nachtbatch #2331

[PR #2331](https://github.com/JohnBN1970/brebo-office/pull/2331) is gemerged als `867dc1645e5d135e8220164c60237af00feada4e` na 23 geslaagde headcontroles en vier correct overgeslagen omgevingsjobs. [Centrale run 48424925951](https://github.com/JohnBN1970/brebo-office/actions/runs/48424925951) en [VPS-job 148737107036](https://github.com/JohnBN1970/brebo-office/actions/runs/48424925951/job/148737107036) bevestigen op 9 december om 23:55 CET de exacte actieve SHA en calculatiestylesheet. De ingelogde hercontrole bevestigt ongewijzigde bestaande regels, werkende revisievergelijking/zoeking en leesbare nachtmodus. Er waren voor deze gebruiker geen toegankelijke goedgekeurde referenties; de positieve vergelijking met een andere goedgekeurde versie is daarom uitsluitend in MariaDB bewezen. Commerciële opslag bleef zichtbaar niet vrijgegeven. De definitieve bewijsgegevens zijn op 10 december om 00:00 CET in dezelfde PR vastgelegd.
