# CompanyControl — calculatie-afbouw 9 december 2026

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

## Overige afgesproken functies die open blijven

| Afspraak | Concrete resterende aansluiting |
| --- | --- |
| Calculatiespecialist/AI | De goedgekeurde kennis moet via de bestaande AI-engine leiden tot samenhangende, menselijk beoordeelde receptvoorstellen. Statische vraagkeuzes en een bronadapter bewijzen deze verbinding niet. |
| Tekeningen en documenten | Inlezen, bronpositie/merk/hoeveelheid als voorstel, menselijke controle en herleidbare verwerking in de zelfstandige calculatie zijn nog geen gesloten native flow. |
| Concrete woningtoepassingen | Het voorbereiden en koppelen van bestaande project-woningtypescopes is hersteld. Die scopes kennen `quantity_per_dwelling` en een projectaantal; Deal-bouwdelen kennen scope-totalen. De keuze van afzonderlijke woningen en uitzonderingen ontbreekt nog: de legacy application-objectidentiteit is niet dezelfde native regel-/versieautoriteit. Geen onbewezen identiteitsbrug of stilzwijgende vermenigvuldiging. |

Deze restpunten komen uit de bestaande architectuur-, continuïteits- en receptafspraken. Zij zijn geen nieuw ontworpen scope en blijven zichtbaar totdat implementatie én acceptatie zijn aangetoond.

## Afgebakende afhankelijkheid AI en tekeningen

De native `OfficeAiProposalClient` verwijst naar `/v1/agent/propose`, maar de huidige router van de bestaande `integration-api` biedt die route nog niet. De huidige `AgentEngine` sluit de `KnowledgeEngine` evenmin aan. De bestaande kennisautorisatie accepteert alleen projectcontext; een CRM-calculatie vóór projectstart krijgt daarmee niet automatisch toegang tot Deal- of bedrijfskennis.

De concept-PR #2274 bevat een deel van de route en voorstelopslag, maar verbiedt kennis in een request met `calculationDraftId`, toont advies alleen als tekst en sluit de menselijke review niet aan op `save()` of `saveBuildingRecipe()`. De voorstelopslag heeft geen gecontroleerde apply-stap. Deze PR blind overnemen zou de afgesproken kennisgestuurde calculatiespecialist dus niet opleveren. De noodzakelijke batch moet de bestaande route, kennisrechten, actuele revisiecontrole en menselijke toepassing gezamenlijk aansluiten.

Voor tekeningen bestaan het native documentregister met onveranderlijke originals, contextrechten en de bestaande bouwelementbron. De tussenliggende herkenningsfeiten, bronposities, revisies, reviewbesluiten en publicatie naar die bron vormen nog geen native keten. De oudere documentset-/factservices en PR #1025 gebruiken Drupal-identiteiten; native document- of gebouw-ID's mogen niet rechtstreeks in hun `*_nid`-velden worden geplaatst. Geen ongebruikte helper of tweede financiële bron toegevoegd om deze afhankelijkheid te maskeren.

Dit zijn vastgestelde code-/integratieafhankelijkheden. Een ontbrekend providersecret of ontbrekende providerrechten zijn hiermee niet aangetoond. De bestaande integratieservice en de gecontroleerde reviewopslag moeten binnen hun eigen bestaande uitrolcontract bereikbaar zijn voordat volledige AI-/tekeningenacceptatie mogelijk is.

## Ingelogde controle en gerichte vervolgbatch

Op de actieve `a59d0459`-release is calculatie C-000009-01 daadwerkelijk geopend. De drie bestaande regels en het totaal van € 1.200,00 bleven gelijk. De hoeveelhedencontrole toont de juiste gebouwcontext zonder ontbrekende hoeveelheden als nul te veronderstellen. De ingelogde vergelijking van registratie #1 met actueel toont één gewijzigde regel en € 1.550,00 → € 1.200,00. Alleen gelezen; geen calculatiegegevens, revisies of offertes gewijzigd.

De staart toont expliciet dat opslag van commerciële percentages nog niet is vrijgegeven. Deze concrete live-uitkomst bevestigt de hierboven beschreven activatiegrens. Een screenshot toonde daarnaast lichte tekst op vaste witte vlakken in nachtmodus. De vervolgbatch vervangt die calculatiekleuren door de bestaande Office-themetokens; de bestaande Chromium-proef controleert nu twaalf representatieve tekst-/achtergrondcombinaties in zowel dag- als nachtmodus, inclusief formulier, elementenboom, tabelstrepen, vaste kolommen en controlestatussen.

De referentielezer vergelijkt uitsluitend exact gebonden goedgekeurde offerteversies. Actuele bronregels mogen alleen als historische bron dienen bij dezelfde volledige hash; anders is een controleerbare oude auditmomentopname vereist. Huidige goedkeuring wordt nooit op een andere historische versie toegepast. De MariaDB/HTTP-proef bewijst dat een later gewijzigde bron (16 → 18) de goedgekeurde referentie (16) niet verandert en dat vergelijking geen audit- of offertebytes wijzigt.

Tussen verschillende calculaties worden alleen unieke canonieke leverancierartikelen met dezelfde eenheid als overeenkomstige regels behandeld. Andere regels blijven expliciet alleen in de ene of andere calculatie staan. Regelhoeveelheden, uren en componenten worden per eenheid vergeleken, zonder ze als fysieke bouwelementtotalen uit te leggen.

`OfficeHousingCalculationScopeWriterTest.php` en `OfficeHousingCalculationScopeHttpTest.php` bewijzen dat Office-calculatie 9001 niet wordt verwisseld met lokaal Calc-ID 41, dat een projectgrant zonder exact calculatiegrant onvoldoende is, en dat bulk-/auditfouten terugrollen. De bestaande hoeveelhedenlezer rekent 1,1250 per woning × 8 woningen = 9,0000; financiële en bronregels blijven gelijk. De HTTP-fixture vereist een lege loopback-CI-database, ruimt uitsluitend eigen tabellen op en draait vóór de bestaande Rapportagestudio-bootstrap.

De vervolgcode en zijn tests horen bij `feature/calculation-reference-completion-20261209`. De bijbehorende PR, checks en definitieve centrale uitrol bepalen zijn vrijgave; bovenstaand livebewijs geldt voor de eerste gemergede release, niet automatisch voor de vervolgbatch.
