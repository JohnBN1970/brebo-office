# CompanyControl — calculatie-afbouw 9 december 2026

## Status en bron

Uitvoeringsopdracht: de calculatiemodule afronden conform de gemaakte afspraken, met behoud van bestaande architectuur, gegevens, rechten en de centrale Office-test-pipeline.

[PR #2325](https://github.com/JohnBN1970/brebo-office/pull/2325) integreert de eerdere voorbereiding uit #2288 op develop, inclusief #2323, #2324 en #2326. Lees de huidige headcontroles in de PR voordat deze batch wordt gemerged. Dit dossier maakt onderscheid tussen geïmplementeerde bron, geïsoleerde ketentests en daadwerkelijke Office-test-vrijgave. **De gehele module is nog niet functioneel vrijgegeven.**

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
| Vergelijking | Twee betrouwbare revisiemomenten van dezelfde calculatie, of een moment tegenover actueel, tonen verschillen in hoeveelheden, normen, prijzen, componenten, commerciële gegevens en indeling. Onbekende historische velden worden niet als nul uitgelegd. |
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
| Andere goedgekeurde calculatie als referentie | Er is nog geen bronselectie met de benodigde leesrechten op een ander geaccepteerd dossier en zijn exacte momentopname. De huidige vergelijking blijft binnen hetzelfde concept. |
| Concrete woningtoepassingen | Bestaande projectscopes kennen `quantity_per_dwelling` en een projectaantal; Deal-bouwdelen kennen scope-totalen. De native keuze van afzonderlijke woningen met toepassing en uitzonderingen ontbreekt. Die twee betekenissen mogen niet stilzwijgend worden vermenigvuldigd. |

Deze restpunten komen uit de bestaande architectuur-, continuïteits- en receptafspraken. Zij zijn geen nieuw ontworpen scope en blijven zichtbaar totdat implementatie én acceptatie zijn aangetoond.
