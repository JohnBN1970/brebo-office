# BREBO Office - ontwikkelinstructies

Kern: Office-test is de ontwikkel- en acceptatieomgeving; maak daar zo nodig fictieve testdata aan. Bundel bouwen, integreren, seeden, end-to-end testen en herstellen in een run. Productie krijgt geen testdata. Meld een functie pas als gereed na echte Office-test-acceptatie; groen CI alleen is onvoldoende. Behoud de bestaande Office-architectuur, autorisaties en veiligheidsgrenzen.

Bij een ontwikkelopdracht is **een gebruikersopdracht een volledige uitvoeringsrun**. Vraag niet na elke commit om 'door' of 'en'. Voer binnen de beschikbare toolronde alle samenhangende stappen uit en rapporteer pas het verifieerbare eindresultaat of een echte blokkade. Vraag alleen om een beslissing wanneer die inhoudelijk of voor veiligheid vereist is. Werk niet zogenaamd op de achtergrond door na het afronden van een antwoord.

Gebruik de bestaande GitHub-workflows voor de ontwikkel- en testcontroles. Productie is een afzonderlijke goedgekeurde `release-*` tag via Environment `production`; een develop-merge mag geen remote productieacties starten. Herintroduceer geen automatische triggers in historische onderhoudsflows. Behoud geplande bedrijfsoperaties en reconcileer runtime-mounts vóór volledige bronvervanging.

De complete actuele uitvoeringsroute en uitzonderingen staan in [docs/OFFICE_TEST_DEVELOPMENT_PIPELINE.md](docs/OFFICE_TEST_DEVELOPMENT_PIPELINE.md). Nieuwe migraties en HTTP-scenario’s horen in de centrale installer en acceptatie; geen losse deploymentworkflow toevoegen. Controleer na elke develop-integratie het definitieve Hostinger-acceptatieresultaat en herstel fouten voordat de opdracht wordt afgerond.

## Samenwerking tussen meerdere ChatGPT-ontwikkelkanalen

Lees bij **iedere** nieuwe ontwikkelrun eerst [docs/OFFICE_DEVELOPMENT_STATUS.md](docs/OFFICE_DEVELOPMENT_STATUS.md) als overdracht, maar controleer daarna altijd live de actuele `develop`-HEAD, open PR's, overlappende branches en GitHub Actions. Het overdrachtsbestand is een gedateerde momentopname en vervangt de actuele repository- en Office-test-status niet. Voorkom dubbel werk, respecteer branchbeveiliging en rapporteer alleen bewezen tests, merges en VPS-/gebruikersacceptatie. Werk de overdracht bij bij wezenlijke voortgang; behoud de productiegrens.

### Centraal integratieslot voor functionele batches (alle ontwikkelkanalen)

Besluit opdrachtgever 13 december 2026: bundel samenhangende PR's vóór integratie; geen verplichte wachtrij of afzonderlijke merge per onderdeel. Eén leidende integratie-PR/branch per batch, één gecombineerde integratie-CI, één reguliere develop-merge, één bestaande Office-test-release. Parallel bouwen en individuele branchtests blijven mogelijk. Lees altijd het actuele [integratieslot #2408](https://github.com/JohnBN1970/brebo-office/issues/2408) en de ref `coordination/office-test-merge`. Leg opgenomen PR's, exacte heads, afhankelijkheden en beschikbaar test-/reviewbewijs vast; behoud bron, tests, historie en afzonderlijke autorisatie-/schemagates. Meld alleen de leidende PR aan met `READY #<nummer> <head-SHA>` en batchmanifest. Losse onderdelen mogen als `CANDIDATE` worden vermeld; geen eigen claim of merge. De oudste geldige batch krijgt het exclusieve slot, met behoud van eerdere prioriteit. Een aantoonbaar zelfstandige/urgente wijziging kan een batch van één zijn. Wacht niet op ongerelateerde of onrijpe onderdelen.

Integreer actuele develop uitsluitend onder het eigen slot en test de volledige batch. Bij een actieve reservering: geen tweede claim of eigen develop-integratie; behoud de gereserveerde samenstelling. Controleer alle relevante gecombineerde CI, reviewvoorwaarden, actuele head en branchregels vóór de gewone PR-merge met expected_head_sha. Slotwijzigingen blijven een fast-forward commit met onveranderde tree en verwachte ref-SHA. Na aantoonbare merge, intrekking of blokkade vrijgeven met bewijs. Geen directe push op develop, tijdgebaseerde lock-steal, force-push, adminbypass of extra uitrolworkflow. Onderliggende PR's pas na bewezen gezamenlijke merge administratief afsluiten. De oude actieve claims worden afgerond; eerdere READY-meldingen gelden als kandidaatbewijs. Volledige procedure: [centrale ontwikkelstraat](docs/OFFICE_TEST_DEVELOPMENT_PIPELINE.md#centrale-mergewachtrij). Dit blijft een gezamenlijke werkafspraak, geen technisch afgedwongen GitHub Merge Queue.

### Bouwstatus CompanyControl bijhouden

De opdrachtgever heeft gevraagd de bouwstatus doorlopend bij te houden en bij te werken zodra weer een onderdeel af is. Gebruik hiervoor uitsluitend de bestaande centrale [ontwikkelstatus](docs/OFFICE_DEVELOPMENT_STATUS.md); maak geen tweede voortgangsbestand of parallelle pipeline.

- Werk de betrokken onderdelen en het wijzigingsoverzicht bij bij iedere afgeronde functionele batch, geslaagde praktijkacceptatie en nieuwe of opgeloste blokkade, voordat de uitvoeringsrun wordt afgesloten.
- Onderscheid `in bouw`, `in controle`, `uitgerold`, `gereed`, `geblokkeerd` en `nog niet vastgesteld`. Beschrijf steeds de exacte deelfunctie; een geslaagde leesproef maakt niet de hele module gereed.
- Leg per wijziging vast: datum/tijd in Europe/Amsterdam, wat aantoonbaar werkt, PR en commit, relevante test- en uitrolreferenties, ingelogde acceptatie, resterende beperking en eerstvolgende stap. Gebruik geen geschatte voltooiingspercentages.
- Markeer een functie pas `gereed` na de afgesproken echte Office-test-keten. Een open PR, groene CI of merge zonder die acceptatie blijft als tussenstap herkenbaar.
- Lees vlak vóór een statuswijziging de actuele centrale status en neem bijdragen van andere ontwikkelkanalen over. Bundel statuswijzigingen waar mogelijk met de bijbehorende functionele PR; respecteer ook voor een afzonderlijke status-PR de bestaande controles en branchregels.
- Houd na merge het definitieve uitrol- en acceptatiebewijs in de beschrijving van diezelfde PR bij. Maak geen nieuwe statuscommit uitsluitend om de SHA van een statuscommit zelf bij te schrijven. Een automatische statuscontrole mag geen lus van eigen status-PR's veroorzaken en meldt alleen betekenisvolle wijzigingen.


## Verplichte CompanyControl-brede CSS-standaard

Besluit opdrachtgever 14 december 2026 ([#2037](https://github.com/JohnBN1970/brebo-office/issues/2037)): alle CompanyControl-webmodules gebruiken de bestaande externe centrale stylesheets. Dit geldt ook voor nieuwe schermen, formulieren, tabbladen, chevrons, dashboards, overzichten en werkbanken.

- Gedeelde basis: `office-independent/resources/office-theme.css` (thema/tokens), `office-navigation.css` (shell/menu), `office-forms.css` (formulieren en dossiercomponenten). Hergebruik bestaande externe modulespecifieke CSS uitsluitend voor unieke modulecomponenten. Geen nieuwe lokale thema's of dubbele componenten.
- Geen nieuwe of gewijzigde inline CSS: geen `<style>`-blokken, `style=`-attributen of JavaScript-injectie van presentatiestijlen. Gebruik classes, semantische HTML en centrale themavariabelen; SVG-geometrie is brondata, geen CSS. Native iOS/Android gebruiken hun eigen gedeelde native themacomponenten, geen CSS voor native views.
- De bestaande centrale workflow controleert nieuwe/gewijzigde inline bronpatronen ten opzichte van de exacte PR-base of vorige develop-SHA. Een negatieve CSS-controle blokkeert de reguliere integratie en ontwikkeluitrol. Geen nieuwe workflow, branchrechten of bypass.
- Bestaande ongewijzigde inline CSS is tijdelijke technische schuld, niet toegestaan als voorbeeld voor nieuw werk. Inventariseer en verwijder per module met behoud van werking, dag-/nachtcontrast, desktop/mobiel, toegankelijkheid, rechten en tests. Geen massale ongeteste herstyling. Eventueel noodzakelijke afwijkingen voor bijvoorbeeld document-/e-mailrendering vereisen vooraf expliciete beoordeling en afzonderlijk vastgelegd bewijs; geen automatische uitzondering in de controle.
- De statische bronpoort is geen volledige DOM-audit: ook dynamische output en daadwerkelijke browserweergave blijven onderdeel van functionele acceptatie. Legacy Drupal/website-thema's buiten de native Office-werkruimte vallen niet onder deze eerste bronpoort; eventuele actieve CompanyControl-legacy-ingangen moeten afzonderlijk worden geïnventariseerd.

## Vaste ontwikkelmethodiek: functionele batches

Werk in grote, samenhangende batches, in deze voorkeursvolgorde (pas uitsluitend aan bij aantoonbare afhankelijkheden of urgente regressies):

1. Inzet, OnSite, urenregistratie en goedkeuring.
2. CRM, Leads, Deals, Calculatie en Offertes.
3. Projecten, Take-off, werkbegroting en planning.
4. Finance, inkoop, verkoop en facturatie.
5. Projectmanager, Engineering en Rapportagestudio.
6. AI-engine, kennismodel en calculatierecepten.

Per batch: controleer actuele develop, overdracht, open PR's en overlap; implementeer de afgesproken functionaliteit met behoud van architectuur, autorisaties, databasestructuur en bedrijfslogica; vereenvoudig werklijsten, plaats management-KPI's op dashboards en centraliseer statische CSS. Behoud operationele controles en relevante context in werklijsten.

Maak samenhangende commits en PR's en bundel compatibele deel-PR's in één leidende batch-PR. Voer de bestaande regressie- en gecombineerde integratiecontroles uit, herstel fouten zelfstandig en merge de gehele batch één keer naar develop onder het centrale integratieslot zodra alle verplichte controles slagen en branchbeveiliging dit toestaat. Gebruik uitsluitend de bestaande centrale Office-test-uitrolroute. Controleer de VPS-release en voer ingelogde praktijktests uit met fictieve gegevens. Werk de centrale ontwikkelstatus bij met bewijslinks, commit, testresultaten en resterende blokkades.

Bereid tijdens lopende CI waar mogelijk de volgende onafhankelijke batch voor; voorkom overlappende wijzigingen en parallelle deploymentpipelines. Controleer afhankelijkheden en integreer de actuele develop opnieuw voor vrijgave. Wacht niet passief op CI wanneer ander nuttig werk mogelijk is. Vraag niet telkens om een nieuwe opdracht; ga binnen de beschikbare uitvoeringsrun zelfstandig verder. Stop bij een echte blokkade of wanneer de beschikbare uitvoering eindigt; rapporteer dan exact wat is uitgevoerd en wat nog openstaat. Claim geen achtergrondwerk.

Een batch is pas volledig gereed als functionaliteit, behoud van bestaande werking, schermopschoning, regressietests, merge, Office-test-uitrol, ingelogde praktijkacceptatie en bijgewerkte continuiteit aantoonbaar zijn afgerond. Een groene CI of VPS-release alleen is geen bewijs van gebruikersacceptatie. Geen ongecontroleerde migraties, geen productie-uitrol zonder afzonderlijke goedkeuring en geen nieuwe architectuur of tweede pipeline.
