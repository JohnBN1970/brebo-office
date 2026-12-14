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

### Centrale mergewachtrij

**Doel:** gelijktijdige functionele batches behouden en voorkomen dat een reeds groene batch eindeloos opnieuw op develop moet worden geïntegreerd. Besluit opdrachtgever 11 december 2026. De [wachtrij #2408](https://github.com/JohnBN1970/brebo-office/issues/2408) is de enige gezamenlijke intake voor mergegereed werk. De GitHub-repository is persoonlijk eigendom; de native GitHub Merge Queue is hier niet beschikbaar. De onderstaande afspraak is coöperatief, geen nieuwe workflow, branchbeschermingsregel of automatische merge.

1. Bouw, review en test onafhankelijk op feature-/fix-branches. Meld alleen een open niet-draft PR naar develop met alle relevante PR- en push-checks geslaagd op de exacte head, opgeloste reviewpunten en inhoudelijke vrijgave aan. Plaats in #2408 een commentaar `READY #<PR> <volledige head-SHA>`. Alleen aanmeldingen door bevoegde repositoryschrijvers tellen. Houd volgorde van de GitHub-commentaartijd/ID aan. Een niet meer actuele head, gesloten PR of expliciete `WITHDRAW #<PR> <head-SHA>` maakt de oude aanmelding ongeldig. Een gewijzigde batch meldt zich na hertest opnieuw aan.
2. Lees de huidige commit van `coordination/office-test-merge`. Deze uitsluitend voor coördinatie bedoelde ref wordt nooit gemerged, uitgerold of als basis voor functionele code gebruikt. De eerste commitregel is `OFFICE-MERGE-SLOT v1 FREE` of `OFFICE-MERGE-SLOT v1 CLAIM #<PR> <aangemelde head-SHA>`. Onbekende toestand, ontbrekende ref of onleesbare queue: niet mergen; herstel expliciet. Maak alleen vanuit FREE voor de oudste geldige ticket een claim-commit met dezelfde tree, huidige slot-SHA als parent en de genoemde CLAIM-regel. Update de ref via een fast-forward met expected_sha gelijk aan de gelezen slot-SHA. Een conflicterende update faalt; lees opnieuw, nooit force-push. De claim-SHA is het unieke reserveringsbewijs. Registreer deze ook in de queue-issue. De initiële reservering is #2405.
3. Tijdens CLAIM blijft develop voor andere ontwikkelkanalen gesloten voor merges; bouw en test verder op eigen branches. De gereserveerde batch integreert actuele develop één keer, behoudt bijdragen van anderen en controleert de gecombineerde head. Integratie-only commits onder deze claim hoeven niet opnieuw aan te sluiten achteraan; inhoudelijke uitbreidingen gaan naar een nieuwe aanmelding na vrijgave van het slot. Controleer direct vóór merge de actuele slot-SHA, exacte PR-head, ontwikkelbasis, alle relevante CI, reviewstatus en branchregels. Merge uitsluitend via de gewone PR-merge met expected_head_sha, niet via een rechtstreekse push op develop. Geen uitrolrechten, secrets of bypass toevoegen.
4. Houd het slot tijdens relevante lopende integratie-CI vast, zodat andere kanalen de basis niet verplaatsen. Bij daadwerkelijk mislukte checks/conflict of intrekking: registreer blokkade, trek de aanmelding in en geef slot vrij; corrigeer buiten het slot. Een beëindigde chat laat de reservering leesbaar achter, geen achtergrondwerk. Een andere bevoegde sessie mag de exact geteste PR met deze reservering vrijgeven of de integratie na expliciete overdracht hervatten. Geen automatische claim-expiratie of lock-steal; bij twijfel over gelijktijdige wijzigingen eerst bewijs/overdracht vastleggen.
5. Na een bevestigde merge (of aangetoonde intrekking/blokkade) registreer PR, head en merge-SHA of reden in #2408. Maak een nieuwe commit met onveranderde tree, huidige claim-SHA als parent en `OFFICE-MERGE-SLOT v1 FREE` als eerste regel. Update met expected_sha = claim-SHA en zonder force-push; geen oudere claim vrijgeven. Daarna mag de oudste volgende geldige ticket claimen.
6. De bestaande develop-pushpipeline en VPS-releaselock blijven leidend voor uitrol; geen wachtrij-commit mag deze activeren. Een oudere, aantoonbaar superseded release is geen eigen geslaagde uitrol; controleer dat de actuele uitgerolde SHA de merge bevat. Leg gebruikersacceptatie en beperkingen vast in de centrale ontwikkelstatus en de functionele PR. Productie blijft apart.

**Beperking:** deze procedure is door de Git-ref atomair voor samenwerkende kanalen, maar verhindert geen directe merge door een kanaal dat de afspraak niet toepast. Branchbescherming, bronpoort, reviews en productiegrenzen blijven ongewijzigd. Een echte technisch afgedwongen native wachtrij vereist een daarvoor geschikte repository en beheerconfiguratie; die wordt niet stilzwijgend gewijzigd.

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


### Finance leveranciersurenbewijs — bevoegde VPS-schema-installatie

De bestaande centrale Office-test-release levert de broncode van #2450; de VPS-release schrijft zelf geen DDL. De additieve migratie `finance-purchase-hour-evidence-20261214-v1` heeft precies twee tabellen, gebruikt de bestaande migratieledger en is alleen bedoeld voor de native testdatabase. De applicatie gebruikt urenbewijs in MariaDB pas na geregistreerde installatie. Een ontbrekend schema laat reguliere inkoopboeking en arbeidswaardering intact; gedeeltelijk, afwijkend of ongeregistreerd actief bewijs vereist beoordeling.

Pas uitvoeren na groene gecombineerde tests, review, merge en bewezen actieve VPS-release. Bevoegd beheer kopieert uitsluitend de gereviewde Git-blobs uit de actieve release naar root-owned bestanden; voer nooit PHP vanuit de deploy-beschrijfbare releasemap als root uit. Deze route is geen extra deployworkflow en verandert geen FPM-flags of productie.

```bash
set -euo pipefail
FIN_SHA="$(basename "$(readlink -f /srv/brebo/office-test/current)")"
[[ "$FIN_SHA" =~ ^[a-f0-9]{40}$ ]]
test "$(cat /srv/brebo/office-test/current/.office-source-sha)" = "$FIN_SHA"
FIN_REPO=/srv/brebo/office-test/shared/source-cache/repo
FIN_STAGE="$(mktemp -d)"
trap 'rm -rf -- "$FIN_STAGE"' EXIT
install_reviewed_fin_hour_file() {
    local source="$1" destination="$2" blob="$3"
    git -C "$FIN_REPO" show "$FIN_SHA:$source" > "$FIN_STAGE/$destination"
    test "$(git hash-object "$FIN_STAGE/$destination")" = "$blob"
    sudo install -o root -g root -m 0700 "$FIN_STAGE/$destination" "/usr/local/sbin/$destination"
    test "$(sudo git hash-object "/usr/local/sbin/$destination")" = "$blob"
}
install_reviewed_fin_hour_file office-independent/src/Finance/Center/PurchaseHourEvidenceSchema.php office-test-purchase-hour-evidence-schema.php 056661b4a980055764216eb1a01232d6a836b15a
install_reviewed_fin_hour_file office-independent/deployment/vps/purchase-hour-evidence-migrate.php office-test-purchase-hour-evidence-migrate.php c5836eb7f0ba959fe5c64e0eb3d53b044d46c26a
sudo php /usr/local/sbin/office-test-purchase-hour-evidence-migrate.php --plan "$FIN_SHA"
```

Bij `PURCHASE_HOUR_EVIDENCE_MIGRATION=finance-purchase-hour-evidence-20261214-v1:PENDING`, na beoordeling van de preflight en uitsluitend met bevoegde bevestiging:

```bash
sudo php /usr/local/sbin/office-test-purchase-hour-evidence-migrate.php --apply "$FIN_SHA" CONFIRM-OFFICE-TEST-PURCHASE-HOUR-EVIDENCE
sudo php /usr/local/sbin/office-test-purchase-hour-evidence-migrate.php --verify "$FIN_SHA"
```

Verwacht `PURCHASE_HOUR_EVIDENCE_SCHEMA=VERIFIED`. De installatie controleert de parenttabellen, exacte kolomtypen, primaire/unieke sleutels en posting-FK; maakt onder een lock eerst een private gzip-gecontroleerde backup. Een bestaand niet-geregistreerd schema, ontbrekende parent, checksum- of structuurafwijking stopt zonder nieuwe aanmaak. Geen blind herstel of DDL vanuit HTTP. De oude shared-hostingroute installeert deze native VPS-migratie niet.

Praktijkacceptatie: fictieve leverancier A, leverancier B en eigen medewerker op één project en dezelfde week. Gebruik een bestaand exclusief projectdocument en een factuur met bewezen native leveranciers-ID; beheerder bevestigt bronlocatie en herkomst apart. Alleen A selecteerbaar bij A; boeking laat factuurtotaal, btw/G-splitsing en operationele uren intact; kosten B/eigen blijven staan; tegenboeken geeft uitsluitend A weer vrij. Zonder gecontroleerde herkomst, native ID of schema geen uitsluiting. Een nog ontbrekende leveranciers-ID wordt niet door naamvergelijking of SQL ingevuld. Registreer uitkomst bij #2450.

### OnSite persoonlijke werkpakketten — bevoegde VPS-schema-installatie

De broncode van #2371 is achter twee eigen flags geïntegreerd. Het standaard VPS-releasepad schrijft geen database-DDL. De geregistreerde additieve migratie `onsite-workpackages-20261210-v1` gebruikt de bestaande centrale migratieledger, WBS, personeelsadministratie, devicecredentials en documentregister. De nieuwe class en CLI worden getest via de bestaande centrale MariaDB-fixture; geen extra deployworkflow. Pas uitvoeren na geslaagde PR, merge en bewezen actieve VPS-release. De bevoegde beheerder gebruikt een root-owned kopie van uitsluitend de gereviewde bronbestanden; geen PHP vanuit de door deploy beschrijfbare releasemap uitvoeren als root.

Op de Office-test-VPS:

    set -euo pipefail
    ONSITE_SHA="$(basename "$(readlink -f /srv/brebo/office-test/current)")"
    [[ "$ONSITE_SHA" =~ ^[a-f0-9]{40}$ ]]
    test "$(cat /srv/brebo/office-test/current/.office-source-sha)" = "$ONSITE_SHA"
    ROOT="/srv/brebo/office-test/releases/$ONSITE_SHA/deployment/vps"
    test "$(git hash-object "$ROOT/OfficeOnSiteWorkPackageSchema.php")" = a80f95bc8c593065b2afa3cb0932032bd5e0c9f3
    test "$(git hash-object "$ROOT/onsite-workpackages-migrate.php")" = f9267682fff3142be4de3a61e90b6a9e4961c7cc
    sudo install -o root -g root -m 0700 "$ROOT/OfficeOnSiteWorkPackageSchema.php" /usr/local/sbin/office-test-onsite-workpackage-schema.php
    sudo install -o root -g root -m 0700 "$ROOT/onsite-workpackages-migrate.php" /usr/local/sbin/office-test-onsite-workpackages-migrate.php
    test "$(sudo git hash-object /usr/local/sbin/office-test-onsite-workpackage-schema.php)" = a80f95bc8c593065b2afa3cb0932032bd5e0c9f3
    test "$(sudo git hash-object /usr/local/sbin/office-test-onsite-workpackages-migrate.php)" = f9267682fff3142be4de3a61e90b6a9e4961c7cc
    sudo php /usr/local/sbin/office-test-onsite-workpackages-migrate.php --plan "$ONSITE_SHA"

Bij PENDING en volledige preflight, met expliciete bevestiging:

    sudo php /usr/local/sbin/office-test-onsite-workpackages-migrate.php --apply "$ONSITE_SHA" CONFIRM-OFFICE-TEST-ONSITE-WORKPACKAGES
    sudo php /usr/local/sbin/office-test-onsite-workpackages-migrate.php --verify "$ONSITE_SHA"

Verwacht `ONSITE_WORKPACKAGES_SCHEMA=VERIFIED`. Partial/unregistered schema of checksumafwijking stopt; niet blind opnieuw importeren. De CLI bewaart een private, gzip-gecontroleerde backup vóór DDL en verandert geen FPM-flags. Activeer uitsluitend in de testpool via de bestaande bevoegde FPM-beheerroute, na backup en syntaxcontrole: `OFFICE_TEST_ONSITE_WORKPACKAGES_SCHEMA_VERIFIED=enabled` en `OFFICE_TEST_ONSITE_WORKPACKAGES_ENABLED=enabled`. De bestaande OnSite- en native-projectschemagates blijven verplicht. Expliciete disabled of ontbrekende afhankelijkheid niet omzeilen. Geen productie.

Praktijkacceptatie: fictief WBS-onderdeel en twee actieve medewerkers in één testproject, release voor alleen medewerker A met fictief PDF-document, A leest/bevestigt/downloadt, B kan niet lezen/downloaden, herrelease voor B trekt toegang A in, onbevoegd toestel geweigerd. Daarna ingelogd controle van leesbevestiging. Mobiele werkpakketten alleen op huidige VPS-host; native build, device-auth en fysieke toestelproef apart aantonen.


### OnSite-projectmeldingen — geregistreerde vervolgmigratie

De persoonlijke werkpakketmigratie `onsite-workpackages-20261210-v1` moet eerst geverifieerd zijn. De rapportmigratie `onsite-project-reports-20261210-v1` voegt uitsluitend medewerkergebonden berichten en verwijzingen naar bestaande Office-documenten/originelen toe. Geen nieuwe inkoop-, uren- of kwaliteitsadministratie. De centrale bronpoort oefent beide geregistreerde migraties, device-/pakket-/projectisolatie, herhaalde verzending, metadata-vrije foto-opslag en menselijke beoordeling in een afzonderlijke tijdelijke MariaDB-fixture.

Pas na groene PR, merge en bewezen actieve VPS-release, in de bevoegde rootconsole (geen PHP als root vanuit de deploy-schrijfbare release uitvoeren):

    set -euo pipefail
    ONSITE_SHA="$(basename "$(readlink -f /srv/brebo/office-test/current)")"
    [[ "$ONSITE_SHA" =~ ^[a-f0-9]{40}$ ]]
    test "$(cat /srv/brebo/office-test/current/.office-source-sha)" = "$ONSITE_SHA"
    ROOT="/srv/brebo/office-test/releases/$ONSITE_SHA/deployment/vps"
    test "$(git hash-object "$ROOT/OfficeOnSiteProjectReportsSchema.php")" = 33eb862df454ad1d7468497bd5d527b8bd70ce36
    test "$(git hash-object "$ROOT/onsite-project-reports-migrate.php")" = baa8493eabb992528ec94b42ba4cad6f0a8a8cfe
    sudo install -o root -g root -m 0700 "$ROOT/OfficeOnSiteProjectReportsSchema.php" /usr/local/sbin/office-test-onsite-project-reports-schema.php
    sudo install -o root -g root -m 0700 "$ROOT/onsite-project-reports-migrate.php" /usr/local/sbin/office-test-onsite-project-reports-migrate.php
    test "$(sudo git hash-object /usr/local/sbin/office-test-onsite-project-reports-schema.php)" = 33eb862df454ad1d7468497bd5d527b8bd70ce36
    test "$(sudo git hash-object /usr/local/sbin/office-test-onsite-project-reports-migrate.php)" = baa8493eabb992528ec94b42ba4cad6f0a8a8cfe
    sudo php /usr/local/sbin/office-test-onsite-project-reports-migrate.php --plan "$ONSITE_SHA"

Bij PENDING en volledige preflight, met expliciete bevestiging:

    sudo php /usr/local/sbin/office-test-onsite-project-reports-migrate.php --apply "$ONSITE_SHA" CONFIRM-OFFICE-TEST-ONSITE-PROJECT-REPORTS
    sudo php /usr/local/sbin/office-test-onsite-project-reports-migrate.php --verify "$ONSITE_SHA"

Verwacht `ONSITE_PROJECT_REPORTS_SCHEMA=VERIFIED`. Geen automatische FPM-wijziging. Activeer pas daarna de twee nieuwe testflags `OFFICE_TEST_ONSITE_REPORTS_SCHEMA_VERIFIED=enabled` en `OFFICE_TEST_ONSITE_REPORTS_ENABLED=enabled` via bestaande bevoegde FPM-beheerroute, na backup en syntaxcontrole. De native project-, OnSite- en pakket-schemagates en private documentopslag blijven verplicht. Gebruik uitsluitend fictieve gegevens voor de ingelogde acceptatie. Test twee medewerkers, een andere projectmanager, herhaalde ontvangst, fotodownload, pakketintrekking, materiaalaanvraag zonder bestelling en beoordeling. Bewaar origineel transcript; nog geen echte audio of externe vertaling zonder afzonderlijke privacy-/provideracceptatie. Een mislukte DB-transactie kan een ongeregistreerd immutable bestand achterlaten; reconcileer veilig via bestaande opslagbeheer, verwijder niet blind een gedeelde hash.


### OnSite gecombineerde medewerkersapp en taalservice (#2375)

Beide native apps worden vanuit één PR op actuele develop geïntegreerd; geen parallelle productie- of mobiele ontwikkelstraat. De bestaande centrale bronpoort bewaakt PHP, MariaDB en Integration API-fixtures; native iOS/Android-build, simulator- en toestelacceptatie blijven aanvullende vrijgavevoorwaarden. De werkpakket- en rapportmigraties hierboven moeten eerst via bevoegd VPS-beheer aantoonbaar geverifieerd zijn. Een succesvolle bronpoort met overgeslagen VPS-job bewijst geen uitrol.

De nieuwe taalservice verwerkt echte inhoud alleen na afzonderlijke privacy-/provideracceptatie. Office-test vereist `OFFICE_TEST_ONSITE_LANGUAGE_ENABLED=enabled` en `OFFICE_TEST_ONSITE_LANGUAGE_PRIVACY_VERIFIED=enabled`; de Integration API vereist `ONSITE_EMPLOYEE_LANGUAGE_ENABLED=enabled` en `ONSITE_EMPLOYEE_LANGUAGE_PRIVACY_VERIFIED=enabled`. Laat deze flags uit zolang grondslag, personeelsinformatie, verwerkersafspraken, retentie, kostenbewaking en bevoegde activatie niet zijn vastgesteld. Een expliciete bevestiging in de app is geen vervanging van die privacytoets. De bestaande server-HMAC, replay- en budgetbewaking blijven verplicht. Geen productiewijziging. De app verstuurt geen medewerker-ID of device-token naar de AI-provider; de inhoud zelf kan wel persoonsgegevens bevatten. Voorstellen vervangen nooit het oorspronkelijke bericht of goedgekeurde werkinstructie. Synthetische CI-fixtures gebruiken geen echte werknemerdata.

Acceptatie met fictieve werknemers A en B: A en B krijgen alleen eigen project/pakketrevisie, ook zonder klokzone; trek toegang A in en controleer actuele weigering. Bevestig lezen en private PDF/foto. Neem een fictieve spraakmelding op, controleer taal, origineel, technische maten en onzekerheid; vertaal de vrijgegeven instructie naar ingestelde taal en toon origineel. Verstuur tekst/twee foto's/materiaalaanvraag, onderbreek de verbinding, herstart en controleer versleutelde herverzending met dezelfde UUID, exact één ontvangst en geen kruiselingse gegevens bij toestelwissel. Projectleider ziet origineel en kan na expliciete toestemming NL-voorstel opvragen en menselijke beoordeling registreren. Materiaalaanvraag is geen inkooporder. Initiële begrenzing: 30 seconden PCM, maximaal twee foto's, één onbevestigde melding per toestel, bestaande taalveldcapaciteit acht tekens. Geen vrijgaveclaim zonder echte toestel- en Office-test-proef.

Aanvullende native acceptatie voor voorlezen: lees de originele Nederlandse werkinstructie en een gecontroleerd vertaalvoorstel voor in de gekozen taal, stop handmatig, wissel werkpakket en zet de app op de achtergrond. Geen terugval naar een andere taal bij ontbrekende stem. Android gebruikt uitsluitend geïnstalleerde stemmen die geen netwerk vereisen; iOS gebruikt de systeemspraakfunctie. Voorleesfunctie schrijft geen bevestiging en is geen bewijs dat een medewerker de instructie heeft begrepen. Fysieke toestelproef en taalstemmen vereist.
