# BREBO Office — centrale ontwikkelstraat

De opdrachtgever geeft een functionele opdracht, beoordeelt het resultaat op Office-test en geeft afzonderlijk productieakkoord. De uitvoerende sessie verzorgt branches, PR, controles, integratie, uitrol en foutcorrecties binnen dezelfde opdracht.

## Technische route

1. Werk vanaf de actuele `develop` op `feature/*` of `fix/*`. Open een PR naar `develop`.
2. De bestaande workflow `office-test-all-modules-auto.yml` voert de bronpoort uit: samenvoegtests, PHP-lint en startdossier-regressies. Feature- en PR-jobs krijgen geen Hostinger-secrets.
3. Integreer uitsluitend nadat alle relevante checks geslaagd zijn en volgens de daadwerkelijk ingestelde branchregels. De ChatGPT-sessie voert dit uit; vraag de opdrachtgever niet om een handmatige merge.
4. Een push op `develop` start dezelfde centrale workflow. Met `VPS_OFFICE_TEST_DEPLOY_ENABLED=true` gebruikt deze Environment `office-test-vps`, de bestaande releaselock en een exacte commitrelease. De shared-hostingjob met Environment `office-test` wordt dan overgeslagen. Handmatig opnieuw uitvoeren gaat via `workflow_dispatch` van dezelfde centrale workflow.
5. De shared-hostinginstaller (`deploy_office_test.sh`) bewaart runtime-aanpassingen met een driewegsamenvoeging en blokkeert bij conflicten. De VPS-installer (`deploy_office_test_vps.sh`) bouwt daarentegen een nieuwe release uit Git-archives; deze roept de reconciler niet aan. Verwijder onzekere runtime-afhankelijkheden dus nooit op basis van alleen een ontbrekende bronverwijzing. Reconcileer ze expliciet vóór volledige bronvervanging.
6. De geregistreerde additieve migratierunner wordt door de shared-hostingroute gebruikt voor `u213420663_office_test`; checksums beschermen reeds toegepaste migraties. De huidige VPS-deployer voert deze runner niet uit. VPS-schema’s en activatie op `brebo_office_test` vereisen de bestaande gerichte preflight en bevoegde uitvoeringsroute. Geen schema als volledig vervangen of actief aanmerken zonder bewijs; geen blind uitvoeren van SQL-bestanden of ongecontroleerde migraties.
7. Bewaar de vorige configuratie en release. Activeer de nieuwe private root atomair, voer echte HTTP-acceptatie uit en zet bij mislukking de vorige configuratie/release terug. Additieve tabellen blijven aanwezig; destructieve downmigraties zijn niet toegestaan.
8. Controleer het daadwerkelijke jobresultaat. De shared-hostingroute publiceert `office-test-inventory.txt` en `office-test-acceptance.txt`. De VPS-route meldt release-SHA, HTTP en CSS-controles in het releaselog; een overgeslagen shared-hostingacceptatie is geen VPS-gebruikersacceptatie. Een groene bronpoort of SHA-match betekent geen functionele acceptatie.

### Marketing in dezelfde ontwikkelstraat

De Marketing-leesprojectie gebruikt de bestaande CRM-tabellen. De VPS-index activeert uitsluitend deze presentatie wanneer de exacte testrelease/host/TLS/routergrens, sessie-/loginconfiguratie en CRM-leadschemagate al voldoen en `OFFICE_TEST_MARKETING_ENABLED` nog niet is ingesteld. Een expliciete `disabled` blijft leidend. De gedeelde policy bepaalt dezelfde zichtbaarheid voor navigatie, startpagina en controller. Dit verandert geen FPM-bestanden, schema's, schrijfrechten, intake-ontvangers of externe transports en rolt met de release terug.

De bestaande bronpoort controleert Marketing-HTTP, autorisatie, cohort-/attributietellingen en de weergave; de bestaande MySQL-service krijgt daarvoor een uitsluitend tijdelijke `office_marketing_ci`-fixture. De bestaande Chromium-werkplekproef bevat Marketing met gegevens, zonder gegevens en met een ontbrekende bron. VPS-readiness controleert de exacte bronbestanden, stylesheet en anonieme routerespons. `VPS_MARKETING_RUNTIME=LOGIN_REQUIRED` bewijst alleen dat de beveiligde ingang beschikbaar is; een ingelogde gegevens- en doorklikproef blijft noodzakelijk.

## Eerste acceptatiescenario

De fictieve CI-projecten hebben code `BREBO-CI-<commitprefix>` en een herkenbare titel. Vier afgebakende testaccounts gebruiken per run nieuwe willekeurige wachtwoorden. Het scenario controleert echte login, anonieme toegang, projectrechten, leesrechten, onbevoegde toegang, CSRF, dossiercreatie, opslaan/teruglezen, verouderde revisies, vragen en besluiten, afwijzen, twee verschillende goedkeurders en server-side uitvoeringsstart. Materiële wijzigingen trekken de vrijgave en actieve uitvoeringsstatus in. Accounts en sessies worden na afloop uitgeschakeld.

Testgegevens blijven uitsluitend in de testdatabase. Testactivatie schakelt de geconfigureerde externe mail-, Zoho-, bank-, webhook- en betaaltransporten uit. Tests verzenden geen echte berichten, facturen of betalingen. Koppelingen met externe systemen hebben een afzonderlijke acceptatie nodig.

## Productie

De voormalige productie-pushtrigger op `develop` is verwijderd. De productieworkflow blijft uitgeschakeld. De code accepteert alleen een expliciete dispatch op een `release-*` tag met `RELEASE-PRODUCTION` en de beschermde Environment `production`. Die omgeving heeft een verplichte reviewer, weigert zelfreview en staat geen beheerdersbypass toe. Ook historische handmatige workflows met productiepaden gebruiken deze beschermde omgeving.

Historische remote onderhoudsworkflows krijgen geen automatische ontwikkeltriggers. Drie bestaande geplande operaties blijven behouden: debiteurensynchronisatie en twee read-only Office-test-audits. Zij zijn geen ontwikkeldeployment. Zie de repositorysanering voor de actuele inventaris; oude aantallen zijn geen huidige workflowlijst.

## Grensgevallen

- De branchbeveiliging op `develop` is actief en teruggelezen na opslag: PR verplicht, statuscheck `Office-test source gate` verplicht, branch actueel vóór merge en geen beheerdersbypass. Force-pushes en branchverwijdering zijn niet toegestaan. De bronpoort controleert daarnaast de workflowbestanden.
- De bestaande Hostinger-toegang gebruikt repositorysecrets en dezelfde bestaande SSH-identiteit. Er zijn geen nieuwe credentials of rechten aangemaakt. Een aparte beperkt bevoegde serveridentiteit is nog niet ingericht.
- De productieworkflow wordt niet tijdens een ontwikkelopdracht aangezet. Met zelfreviewpreventie moet de uiteindelijke releasegoedkeurder verschillen van de identiteit die de release start.
- Runtime-only afhankelijkheden zijn nog niet allemaal als bron in GitHub gereconcilieerd. Alleen de shared-hostinginstaller heeft de beschreven driewegsamenvoeging; neem geen impliciet behoud door de VPS-installer aan. Verwijderingen en conflicten vragen een expliciete technische reconciliatie door de uitvoerder.
- De huidige migratie- en acceptatieroute bevat het startdossier als eerste scenario. Voeg nieuwe modulemigraties en functionele scenario's aan deze centrale route toe, niet via losse deployments.
