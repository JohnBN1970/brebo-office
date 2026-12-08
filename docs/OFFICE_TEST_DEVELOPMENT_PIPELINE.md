# BREBO Office — centrale ontwikkelstraat

De opdrachtgever geeft een functionele opdracht, beoordeelt het resultaat op Office-test en geeft afzonderlijk productieakkoord. De uitvoerende sessie verzorgt branches, PR, controles, integratie, uitrol en foutcorrecties binnen dezelfde opdracht.

## Technische route

1. Werk vanaf de actuele `develop` op `feature/*` of `fix/*`. Open een PR naar `develop`.
2. De bestaande workflow `office-test-all-modules-auto.yml` voert de bronpoort uit: samenvoegtests, PHP-lint en startdossier-regressies. Feature- en PR-jobs krijgen geen Hostinger-secrets.
3. Integreer uitsluitend nadat alle relevante checks geslaagd zijn en volgens de daadwerkelijk ingestelde branchregels. De ChatGPT-sessie voert dit uit; vraag de opdrachtgever niet om een handmatige merge.
4. Een push op `develop` start dezelfde centrale workflow met Environment `office-test`, een serverlock en een exacte commitrelease.
5. De installer bewaart bestaande runtime-aanpassingen met een driewegsamenvoeging. Een conflict blokkeert vóór activering. De laatst aangeboden repositorybron wordt per release bijgehouden; runtime-only afhankelijkheden blijven beschikbaar.
6. Installeer uitsluitend geregistreerde additieve schemawijzigingen op `u213420663_office_test`. Checksums voorkomen dat een reeds toegepaste migratie wordt herschreven. Nieuwe migraties worden in deze route expliciet toegevoegd; geen blind uitvoeren van SQL-bestanden.
7. Bewaar de vorige configuratie en release. Activeer de nieuwe private root atomair, voer echte HTTP-acceptatie uit en zet bij mislukking de vorige configuratie/release terug. Additieve tabellen blijven aanwezig; destructieve downmigraties zijn niet toegestaan.
8. Publiceer het runresultaat en de artefacten `office-test-inventory.txt` en `office-test-acceptance.txt`. Een groene bronpoort of inventarisatie betekent geen functionele acceptatie.

## Eerste acceptatiescenario

De fictieve CI-projecten hebben code `BREBO-CI-<commitprefix>` en een herkenbare titel. Vier afgebakende testaccounts gebruiken per run nieuwe willekeurige wachtwoorden. Het scenario controleert echte login, anonieme toegang, projectrechten, leesrechten, onbevoegde toegang, CSRF, dossiercreatie, opslaan/teruglezen, verouderde revisies, vragen en besluiten, afwijzen, twee verschillende goedkeurders en server-side uitvoeringsstart. Materiële wijzigingen trekken de vrijgave en actieve uitvoeringsstatus in. Accounts en sessies worden na afloop uitgeschakeld.

Testgegevens blijven uitsluitend in de testdatabase. Testactivatie schakelt de geconfigureerde externe mail-, Zoho-, bank-, webhook- en betaaltransporten uit. Tests verzenden geen echte berichten, facturen of betalingen. Koppelingen met externe systemen hebben een afzonderlijke acceptatie nodig.

## Productie

De voormalige productie-pushtrigger op `develop` is verwijderd. De productieworkflow blijft uitgeschakeld. De code accepteert alleen een expliciete dispatch op een `release-*` tag met `RELEASE-PRODUCTION` en de beschermde Environment `production`. Die omgeving heeft een verplichte reviewer, weigert zelfreview en staat geen beheerdersbypass toe. Ook historische handmatige workflows met productiepaden gebruiken deze beschermde omgeving.

89 historische remote workflows hebben geen automatische ontwikkeltriggers meer. Drie reeds bestaande geplande operaties blijven bestaan: debiteurensynchronisatie en twee read-only Office-test-audits. Zij zijn geen ontwikkeldeployment.

## Grensgevallen

- De branchbeveiliging op `develop` is actief en teruggelezen na opslag: PR verplicht, statuscheck `Office-test source gate` verplicht, branch actueel vóór merge en geen beheerdersbypass. Force-pushes en branchverwijdering zijn niet toegestaan. De bronpoort controleert daarnaast de workflowbestanden.
- De bestaande Hostinger-toegang gebruikt repositorysecrets en dezelfde bestaande SSH-identiteit. Er zijn geen nieuwe credentials of rechten aangemaakt. Een aparte beperkt bevoegde serveridentiteit is nog niet ingericht.
- De productieworkflow wordt niet tijdens een ontwikkelopdracht aangezet. Met zelfreviewpreventie moet de uiteindelijke releasegoedkeurder verschillen van de identiteit die de release start.
- Runtime-only afhankelijkheden zijn nog niet allemaal als bron in GitHub aanwezig. De centrale installer bewaart ze; verwijderingen en conflicten vragen een expliciete technische reconciliatie door de uitvoerder.
- De huidige migratie- en acceptatieroute bevat het startdossier als eerste scenario. Voeg nieuwe modulemigraties en functionele scenario's aan deze centrale route toe, niet via losse deployments.

## Projectmanager V27

De centrale installer registreert `projectmanager-v1` uit `office-independent/schema/20261206_projectmanager.sql`. Deze additieve migratie maakt opslag, revisiehistorie en documentkoppelingen aan. De centrale bronpoort oefent het schema op een tijdelijke MySQL-container. De HTTP- en browserfixtures gebruiken uitsluitend verzonnen projecten, accounts, CRM-contacten en afbeeldingen.

Vrijgave op Office-test begint bij een gecontroleerde kandidaat. Controleer de geregistreerde checksum en maak een herstelpunt van database en Office Documenten. Zet daarna `OFFICE_TEST_PROJECTMANAGER_ENABLED=enabled` alleen voor de gecontroleerde Office-test-kandidaat. Open vanuit een fictief project de Projectmanager en controleer de projectgrens, lees- en schrijfrechten en Finance-rechten met afzonderlijke accounts. Controleer vervolgens een realistisch bestand per importformaat, een foto vanaf mobiel met hercontrole en een PDF uit het rapport. Kijk in Finance na of de BREBO-dienstverlening en de gegevens van de aannemer in de juiste dossiers staan. Voer een terugzetproef uit met een dossier, bijlagen en revisiehistorie.

De opdrachtgeversrapportage bewaart cyclus, lokale verzendtijd, ontvangers en het verzoek tot verzending centraal. De CLI-taak `deployment/hostinger/office-projectmanager-report.php` gebruikt de bestaande Office-mailservice en het verzendregister. Toets configuratie, mailboxrechten en periodieke uitvoering bij de latere eindcontrole. De taak geeft op Office-test altijd `PROJECTMANAGER_REPORT_DISPATCH=DISABLED` terug. De uitgaande taak maakt een tekstsamenvatting. Intern kan de managementrapportage als PDF worden opgeslagen.

Leg het exacte SHA, de centrale bronpoort en de resultaten van de gezamenlijke acceptatie vast. De eerdere release en configuratie blijven het terugvalpunt. De additieve tabellen en reeds bewaarde Projectmanager-dossiers blijven beschikbaar na terugval.
