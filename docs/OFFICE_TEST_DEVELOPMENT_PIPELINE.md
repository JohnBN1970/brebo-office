# BREBO Office — centrale ontwikkelstraat

De opdrachtgever geeft een functionele opdracht, beoordeelt het resultaat op Office-test en geeft afzonderlijk productieakkoord. De uitvoerende sessie verzorgt branches, PR, controles, integratie, uitrol en foutcorrecties binnen dezelfde opdracht.

## Technische route

1. Werk vanaf de actuele `develop` op `feature/*` of `fix/*`. Bundel samenhangende deel-PR's vóór integratie in één leidende batch-PR naar `develop`.
2. De bestaande workflow `office-test-all-modules-auto.yml` voert de bronpoort uit: samenvoegtests, PHP-lint en startdossier-regressies. Feature- en PR-jobs krijgen geen Hostinger-secrets.
3. Integreer de gehele batch onder het centrale integratieslot en merge één keer nadat alle relevante gecombineerde checks geslaagd zijn en volgens de daadwerkelijk ingestelde branchregels. De ChatGPT-sessie voert dit uit; vraag de opdrachtgever niet om een handmatige merge.
4. Een push op `develop` start dezelfde centrale workflow. Met `VPS_OFFICE_TEST_DEPLOY_ENABLED=true` gebruikt deze Environment `office-test-vps`, de bestaande releaselock en een exacte commitrelease. De shared-hostingjob met Environment `office-test` wordt dan overgeslagen. Handmatig opnieuw uitvoeren gaat via `workflow_dispatch` van dezelfde centrale workflow.
5. De shared-hostinginstaller (`deploy_office_test.sh`) bewaart runtime-aanpassingen met een driewegsamenvoeging en blokkeert bij conflicten. De VPS-installer (`deploy_office_test_vps.sh`) bouwt daarentegen een nieuwe release uit Git-archives; deze roept de reconciler niet aan. Verwijder onzekere runtime-afhankelijkheden dus nooit op basis van alleen een ontbrekende bronverwijzing. Reconcileer ze expliciet vóór volledige bronvervanging.
6. De geregistreerde additieve migratierunner wordt door de shared-hostingroute gebruikt voor `u213420663_office_test`; checksums beschermen reeds toegepaste migraties. De huidige VPS-deployer voert deze runner niet uit. VPS-schema’s en activatie op `brebo_office_test` vereisen de bestaande gerichte preflight en bevoegde uitvoeringsroute. Geen schema als volledig vervangen of actief aanmerken zonder bewijs; geen blind uitvoeren van SQL-bestanden of ongecontroleerde migraties.
7. Bewaar de vorige configuratie en release. Activeer de nieuwe private root atomair, voer echte HTTP-acceptatie uit en zet bij mislukking de vorige configuratie/release terug. Additieve tabellen blijven aanwezig; destructieve downmigraties zijn niet toegestaan.
8. Controleer het daadwerkelijke jobresultaat. De shared-hostingroute publiceert `office-test-inventory.txt` en `office-test-acceptance.txt`. De VPS-route meldt release-SHA, HTTP en CSS-controles in het releaselog; een overgeslagen shared-hostingacceptatie is geen VPS-gebruikersacceptatie. Een groene bronpoort of SHA-match betekent geen functionele acceptatie.

### Historische governance-incidenten onderscheiden

De centrale VPS-release en de bestaande handmatige read-only command bridge gebruiken dezelfde `scripts/deployment/check_office_test_governance_readiness.sh`. `GOVERNANCE_INCIDENT_STATUS=HISTORICAL` betekent dat het laatst bewaarde incident vóór het huidige probevenster is geschreven; geen bewijs van een actuele storing, maar ook geen zelfstandig bewijs van herstel. `OBSERVED_IN_PROBE_WINDOW` vereist nader onderzoek; eenzelfde seconde aan de grens telt conservatief mee. `NOT_AVAILABLE`, `INVALID`, `SNAPSHOT_CHANGED`, `SNAPSHOT_UNAVAILABLE` en `TIMESTAMP_OUTSIDE_WINDOW` zijn geen succesvolle functionaliteitscontrole. De probe bewaart het incidentbestand ongewijzigd en publiceert alleen vaste gevalideerde velden en UTC-tijd; tijdloze nginx-fragmenten krijgen expliciet `GOVERNANCE_LOG_HISTORY_UNDATED=`. HTTP 302 toont alleen de loginbeveiliging; `QUALITY_AUTHENTICATED_ACCEPTANCE=NOT_VERIFIED_BY_PROBE` blijft expliciet. De centrale CI voert de zelftest met fictieve bestanden uit. Geen nieuwe workflow, migratie of bevoegdheid.

### Verplichte centrale CSS-bronpoort

De bestaande core-regressie van `office-test-all-modules-auto.yml` voert `python3 scripts/ci/check_companycontrol_inline_css.py --self-test` uit. Op elke PR naar develop vergelijkt dezelfde workflow de checkout met de exacte PR-base-SHA; op een develop-push wordt vergeleken met de vorige event-SHA. Een ontbrekend Git-object of nieuw/gewijzigd inline patroon laat de bestaande core-job falen; de release mag dan niet doorgaan. De checkout bewaart hiervoor de directe ouders (`fetch-depth: 2`); meerdere commits buiten de reguliere mergeprocedure worden niet stilzwijgend geaccepteerd.

Scope: tracked PHP/HTML/Twig/JS/TS en vergelijkbare webbronnen in `office-independent`, `packages`, `integration-api`, `ios` en `android`, zonder testfixtures, docs, vendor/build-uitvoer of losse CSS-bestanden. Native app-layoutcode en afzonderlijke Drupal/website-thema's zijn geen CSS-bronnen in deze poort. De controle vergelijkt exacte inline fragmenten per bestand, inclusief duplicaten en gewijzigde bestaande fragmenten. Nieuwe of gekopieerde bestanden hebben geen impliciete vrijstelling. Bestaande ongewijzigde schuld blokkeert andere wijzigingen niet.

De inventarisatie (`python3 scripts/ci/check_companycontrol_inline_css.py --inventory`) rapporteert aantallen per bestand en totaal, zonder runtimegegevens of broninhoud te publiceren. Ze draait bij wijziging van de guard en bij handmatige uitvoering van de bestaande workflow. Gebruik de uitkomst voor modulegewijze sanering onder #2037; hergebruik de centrale externe assets. Dit is een statische patrooncontrole, geen garantie op afwezigheid van alle runtime CSS-injectie; behoud de bestaande browser- en ingelogde acceptatie. Bij een terecht noodzakelijke uitzondering eerst inhoudelijke beoordeling; geen algemene bypass. De bestaande #1878-inventarisatiebranch hoeft niet blind gemerged te worden en er komt geen aparte CSS-workflow.

### Centrale mergewachtrij

**Besluit opdrachtgever 13 december 2026:** de eerdere PR-voor-PR-wachtrij wordt een centraal integratieslot voor functionele batches. Parallel bouwen, gerichte branchtests en reviews blijven toegestaan. Bundel samenhangende PR's in één leidende integratiebranch/PR per batch, één gecombineerde integratie-CI, één develop-merge en één bestaande Office-test-release. De vaste [issue #2408](https://github.com/JohnBN1970/brebo-office/issues/2408) is de enige gezamenlijke intake en bevat het actuele besluit. Geen nieuwe workflow, branchbeschermingsregel of automatische merge; de coöperatieve Git-ref blijft het enige exclusieve slot.

1. **Bundelen buiten het slot.** Selecteer compatibele, inhoudelijk samenhangende wijzigingen met een expliciet batchmanifest: leidende PR, opgenomen PR-nummers en exacte heads, afhankelijkheden, beschikbare functionele test- en reviewbewijzen, resterende risico's en eventuele uitsluitingen. Controleer overlap, reconcilieer gedeelde bestanden en bewaar oorspronkelijke bron-/testbestanden en commitgeschiedenis waar mogelijk; verklaar elke gewijzigde conflictresolutie. Houd afzonderlijke autorisatie-, configuratie- en schemagates intact. Onderliggende PR's zijn geen eigen mergetickets; markeer opgenomen PR's zo nodig als draft en sluit ze administratief pas na bewijs van de gezamenlijke merge. Laat niet-samenhangende/onrijpe wijzigingen buiten de batch. Een urgente of zelfstandige wijziging mag met vastgelegde reden een batch van één zijn.
2. **Eén aanmelding.** Meld alleen de open niet-draft leidende PR naar develop met `READY #<PR> <volledige head-SHA>` en batchmanifest/bewijslinks aan in #2408. Losse deel-PR's kunnen `CANDIDATE #<PR> <head-SHA>` melden; dat is geen verplichte stap of reservering. Relevante branchtests, beschikbare PR-/push-CI, inhoudelijke vrijgave en opgeloste reviewpunten moeten aantoonbaar zijn. Als PR-CI uitsluitend wegens mergeconflict niet kan starten, vermeld dat expliciet; alle vereiste gecombineerde PR-/push-controles moeten vóór de werkelijke merge alsnog slagen. Geen verplichte controle overslaan. Alleen meldingen van bevoegde repositoryschrijvers tellen. Batchprioriteit volgt het oudste geldige opgenomen ticket volgens GitHub-commentaartijd/ID; oudere onverenigbare gereed zijnde batches niet stilzwijgend passeren. Gewijzigde head of scope vóór claim maakt de oude aanmelding ongeldig; opnieuw aanmelden. `WITHDRAW #<PR> <head-SHA>` trekt een aanmelding in.
3. **Eén exclusief slot.** Lees de actuele commit van `coordination/office-test-merge`. Deze uitsluitend voor coördinatie bedoelde ref wordt nooit gemerged, uitgerold of als basis voor functionele code gebruikt. De eerste commitregel blijft `OFFICE-MERGE-SLOT v1 FREE` of `OFFICE-MERGE-SLOT v1 CLAIM #<leidende-PR> <aangemelde head-SHA>`. Onbekende toestand, ontbrekende ref of onleesbare issue: niet mergen; herstel expliciet. Maak alleen vanuit FREE voor de oudste geldige batch een claim-commit met dezelfde tree, huidige slot-SHA als parent en de genoemde CLAIM-regel. Update via fast-forward met expected_sha gelijk aan de gelezen slot-SHA; conflicterende update faalt, lees opnieuw, nooit force-push. De claim-SHA is het unieke reserveringsbewijs; registreer claim en vastgelegde leden in #2408.
4. **Eén gecombineerde integratie.** Onder CLAIM blijft develop voor andere ontwikkelkanalen gesloten voor merges; bouw/test verder op eigen branches. Integreer actuele develop op de leidende branch, behoud bijdragen van anderen en controleer de volledige gecombineerde head. Integratie-only herstel en hertests onder dezelfde claim zijn toegestaan; nieuwe functionele onderdelen of gewijzigde scope vereisen vrijgave en nieuwe aanmelding. Controleer direct vóór merge de actuele slot-SHA, exacte PR-head, ontwikkelbasis, alle relevante CI, reviewstatus/-voorwaarden, opgeloste bevindingen en branchregels. Merge uitsluitend via de gewone PR-merge met expected_head_sha, niet via rechtstreekse push op develop. Geen uitrolrechten, secrets, reviewvrijstelling of bypass toevoegen.
5. **Vrijgave en bewijs.** Houd het slot tijdens relevante lopende integratie-CI vast. Bij mislukte checks/conflict of intrekking: registreer blokkade, trek de aanmelding in en geef slot vrij; corrigeer buiten het slot. Een beëindigde chat laat de reservering leesbaar achter, geen achtergrondwerk. Een andere bevoegde sessie mag de exact geteste batch met deze reservering vrijgeven of de integratie na expliciete overdracht hervatten. Geen automatische claim-expiratie of lock-steal. Na bevestigde merge (of aangetoonde intrekking/blokkade): registreer leidende PR, opgenomen PR's/heads, merge-SHA of reden in #2408. Maak een nieuwe commit met onveranderde tree, huidige claim-SHA als parent en `OFFICE-MERGE-SLOT v1 FREE` als eerste regel. Update met expected_sha = claim-SHA zonder force-push; geen oudere claim vrijgeven. Sluit onderliggende PR's alleen na bewezen gezamenlijke merge met verwijzing naar het mergebewijs; voorkom dubbele merges.
6. **Eén uitrol.** De bestaande develop-pushpipeline en VPS-releaselock blijven leidend. Geen coördinatiecommit mag de uitrol activeren. Een oudere aantoonbaar superseded release is geen eigen geslaagde uitrol; controleer dat de actuele uitgerolde SHA de batchmerge bevat. Leg gebruikersacceptatie, deelresultaten en beperkingen vast in de centrale ontwikkelstatus en de leidende PR. Productie blijft apart.

**Overgang:** bestaande actieve claims worden ongewijzigd afgehandeld. Eerder geldige READY-meldingen blijven kandidaatbewijs met hun oorspronkelijke prioriteit; groepeer waar compatibel en leg de nieuwe leidende PR en samenstelling expliciet vast. Eerste toepassing: FTD #2468 omvat #2470. De vaste v1-ref en bestaande branchbeveiliging blijven ongewijzigd.

**Beperking:** deze procedure is door de Git-ref atomair voor samenwerkende kanalen, maar verhindert geen directe merge door een kanaal dat de afspraak niet toepast. Branchbescherming, bronpoort, reviews en productiegrenzen blijven ongewijzigd. Een echte technisch afgedwongen native wachtrij vereist een daarvoor geschikte repository en beheerconfiguratie; die wordt niet stilzwijgend gewijzigd.

### Marketing in dezelfde ontwikkelstraat

De Marketing-leesprojectie gebruikt de bestaande CRM-tabellen. De VPS-index activeert uitsluitend deze presentatie wanneer de exacte testrelease/host/TLS/routergrens, sessie-/loginconfiguratie en CRM-leadschemagate al voldoen en `OFFICE_TEST_MARKETING_ENABLED` nog niet is ingesteld. Een expliciete `disabled` blijft leidend. De gedeelde policy bepaalt dezelfde zichtbaarheid voor navigatie, startpagina en controller. Dit verandert geen FPM-bestanden, schema's, schrijfrechten, intake-ontvangers of externe transports en rolt met de release terug.

De bestaande bronpoort controleert Marketing-HTTP, autorisatie, cohort-/attributietellingen en de weergave; de bestaande MySQL-service krijgt daarvoor een uitsluitend tijdelijke `office_marketing_ci`-fixture. De bestaande Chromium-werkplekproef bevat Marketing met gegevens, zonder gegevens en met een ontbrekende bron. VPS-readiness controleert de exacte bronbestanden, stylesheet en anonieme routerespons. `VPS_MARKETING_RUNTIME=LOGIN_REQUIRED` bewijst alleen dat de beveiligde ingang beschikbaar is; een ingelogde gegevens- en doorklikproef blijft noodzakelijk.

## Eerste acceptatiescenario

De fictieve CI-projecten hebben code `BREBO-CI-<commitprefix>` en een herkenbare titel. Vier afgebakende testaccounts gebruiken per run nieuwe willekeurige wachtwoorden. Het scenario controleert echte login, anonieme toegang, projectrechten, leesrechten, onbevoegde toegang, CSRF, dossiercreatie, opslaan/teruglezen, verouderde revisies, vragen en besluiten, afwijzen, twee verschillende goedkeurders en server-side uitvoeringsstart. Materiële wijzigingen trekken de vrijgave en actieve uitvoeringsstatus in. Accounts en sessies worden na afloop uitgeschakeld.

Testgegevens blijven uitsluitend in de testdatabase. Testactivatie schakelt de geconfigureerde externe mail-, Zoho-, bank-, webhook- en betaaltransporten uit. Tests verzenden geen echte berichten, facturen of betalingen. Koppelingen met externe systemen hebben een afzonderlijke acceptatie nodig.

## Productie

De voormalige productie-pushtrigger op `develop` is verwijderd. De historische productieworkflow `sboffice-deploy-develop.yml` bevatte nog een handmatige develop-dispatch; in de quarantainebron is de legacy deployjob onvoorwaardelijk geblokkeerd. De feitelijke GitHub-workflowstatus, eerdere refs/reruns, oude credentials en de actieve productieruntime zijn niet onafhankelijk vastgesteld. Bevoegd beheer moet die vóór productiebediening verifiëren en de oude route buiten gebruik houden. De toekomstige centrale gateway accepteert uitsluitend een expliciete aanvraag voor een `release-*` tag en immutable geaccepteerd manifest, met bevestiging `RELEASE-PRODUCTION` en aantoonbaar beschermde Environment `production` (verplichte onafhankelijke reviewer, geen zelfreview en geen beheerdersbypass). Deze gateway is nog niet aangesloten. Zie [het actuele productie-releaseprincipe](architecture/production-deployment-principle.md). Historische onderhoudsoperaties blijven afzonderlijk; verander hun gedrag niet in deze batch.

Historische remote onderhoudsworkflows krijgen geen automatische ontwikkeltriggers. Drie bestaande geplande operaties blijven behouden: debiteurensynchronisatie en twee read-only Office-test-audits. Zij zijn geen ontwikkeldeployment. Zie de repositorysanering voor de actuele inventaris; oude aantallen zijn geen huidige workflowlijst.

## Grensgevallen

- De branchbeveiliging op `develop` is actief en teruggelezen na opslag: PR verplicht, statuscheck `Office-test source gate` verplicht, branch actueel vóór merge en geen beheerdersbypass. Force-pushes en branchverwijdering zijn niet toegestaan. De bronpoort controleert daarnaast de workflowbestanden.
- De bestaande Hostinger-toegang gebruikt repositorysecrets en dezelfde bestaande SSH-identiteit. Er zijn geen nieuwe credentials of rechten aangemaakt. Een aparte beperkt bevoegde serveridentiteit is nog niet ingericht.
- De productieworkflow wordt niet tijdens een ontwikkelopdracht aangezet. Met zelfreviewpreventie moet de uiteindelijke releasegoedkeurder verschillen van de identiteit die de release start.
- Runtime-only afhankelijkheden zijn nog niet allemaal als bron in GitHub gereconcilieerd. Alleen de shared-hostinginstaller heeft de beschreven driewegsamenvoeging; neem geen impliciet behoud door de VPS-installer aan. Verwijderingen en conflicten vragen een expliciete technische reconciliatie door de uitvoerder.
- De huidige migratie- en acceptatieroute bevat het startdossier als eerste scenario. Voeg nieuwe modulemigraties en functionele scenario's aan deze centrale route toe, niet via losse deployments.




### Persoonlijke Deal-klantintake: bevoegde VPS-schema-installatie

De klantintakebron (#2481) en deze installer moeten beide regulier gemerged en actief zijn; controleer de exacte release-SHA en het gereviewde scriptblob. Installeer uitsluitend op Office-test. De bestaande Deal-intake, categorieën, CRM-relaties en nonce-tabel moeten al aanwezig zijn. `--plan` en `--verify` zijn read-only. `--apply` vergt expliciete bevestiging, controleert het bestaande schema en de migratieledger, maakt vóór nieuwe DDL een private databasebackup en installeert één additieve tabel. Bij drift of een ongeregistreerde tabel stopt de installer; geen automatische reparatie. De installer verandert geen FPM-flags, mailinstellingen of externe toegang.

```bash
set -euo pipefail
SHA="$(basename "$(readlink -f /srv/brebo/office-test/current)")"
[[ "$SHA" =~ ^[a-f0-9]{40}$ ]]
test "$(cat /srv/brebo/office-test/current/.office-source-sha)" = "$SHA"
REPO=/srv/brebo/office-test/shared/source-cache/repo
STAGING="$(mktemp -d)"
trap 'rm -rf -- "$STAGING"' EXIT
git -C "$REPO" show "$SHA:office-independent/deployment/vps/deal-customer-intake-migrate.php" > "$STAGING/installer.php"
test "$(git hash-object "$STAGING/installer.php")" = "aa001c72097abe1629b745c607d8460d25dfc724"
sudo install -o root -g root -m 0700 "$STAGING/installer.php" /usr/local/sbin/office-test-deal-customer-intake-migrate.php
sudo php /usr/local/sbin/office-test-deal-customer-intake-migrate.php --plan "$SHA"
# Pas na beoordeling van de planuitvoer:
# sudo php /usr/local/sbin/office-test-deal-customer-intake-migrate.php --apply "$SHA" CONFIRM-OFFICE-TEST-DEAL-CUSTOMER-INTAKE
# sudo php /usr/local/sbin/office-test-deal-customer-intake-migrate.php --verify "$SHA"
```

Na geslaagde schema-verificatie blijft de functionaliteit uit. Verifieer afzonderlijk de actuele FPM-/VPS-configuratie, het dedicated geheim, exact dev-platform-adres, testontvanger, testmailtransport en de test-only deploymentgrens. De actuele Platform-workflow `website-deploy.yml` publiceert bij iedere develop-push rechtstreeks naar brebobv.nl, in tegenstelling tot het eerder vastgelegde dev-platform-model. Platform #251 mag daarom niet via develop worden gemerged zolang deze releasegrens niet aantoonbaar is opgelost of productie expliciet is vrijgegeven. Geen echte mails of productietoegang bij de schema-installatie. Private uploads en praktijkacceptatie blijven aparte stappen.

### Office-test PDF-archief voor verkoopfacturen

De centrale VPS-uitrol installeert broncode. Een bevoegde VPS-beheerder kan de afzonderlijke archiefmigratie plannen, toepassen en verifiëren. Gebruik de actieve, geteste release en de gereviewde Git-blobs uit de bestaande broncache. Kopieer de bestanden als beheerder met de aangegeven eigenaar en rechten.

```bash
set -euo pipefail
SALES_PDF_SHA="$(basename "$(readlink -f /srv/brebo/office-test/current)")"
[[ "$SALES_PDF_SHA" =~ ^[a-f0-9]{40}$ ]]
test "$(cat /srv/brebo/office-test/current/.office-source-sha)" = "$SALES_PDF_SHA"
SALES_PDF_REPO=/srv/brebo/office-test/shared/source-cache/repo
SALES_PDF_STAGING="$(mktemp -d)"
trap 'rm -rf -- "$SALES_PDF_STAGING"' EXIT
install_reviewed_sales_pdf_file() {
    local source="$1" destination="$2" mode="$3" blob="$4"
    git -C "$SALES_PDF_REPO" show "$SALES_PDF_SHA:$source" > "$SALES_PDF_STAGING/$destination"
    test "$(git hash-object "$SALES_PDF_STAGING/$destination")" = "$blob"
    sudo install -o root -g root -m "$mode" "$SALES_PDF_STAGING/$destination" "/usr/local/sbin/$destination"
    test "$(sudo git hash-object "/usr/local/sbin/$destination")" = "$blob"
}
install_reviewed_sales_pdf_file office-independent/deployment/vps/sales-issued-pdf-migrate.sh office-test-sales-issued-pdf-migrate.sh 0700 1ca53b00fc18729e0ceb43f78163307324381c3d
install_reviewed_sales_pdf_file office-independent/deployment/vps/sql/sales-issued-pdf.sql office-test-sales-issued-pdf.sql 0600 260213edbdf9e0465554268e5f7038bb0b668584
install_reviewed_sales_pdf_file scripts/deployment/office_test_finance_preflight.sql office-test-sales-finance-preflight.sql 0600 c2470e46adcbf8f89b5534d0ddf98aaca0f88885
sudo /usr/local/sbin/office-test-sales-issued-pdf-migrate.sh --plan "$SALES_PDF_SHA"
```

Bij `SALES_PDF_SCHEMA=PENDING` voert bevoegd beheer de bestaande bevestigde schema-installatieroute uit. De installer maakt eerst een private, gzip-gecontroleerde backup. Een afwijkend of gedeeltelijk geregistreerd schema vereist beoordeling.

```bash
sudo /usr/local/sbin/office-test-sales-issued-pdf-migrate.sh --apply "$SALES_PDF_SHA" CONFIRM-OFFICE-TEST-SALES-PDF
sudo /usr/local/sbin/office-test-sales-issued-pdf-migrate.sh --verify "$SALES_PDF_SHA"
```

Verwacht `SALES_PDF_SCHEMA=VERIFIED`. De aanmaak gebruikt dezelfde migratie-ID en checksum als de bestaande Office-test-migratierunner. De optie `OFFICE_SALES_ISSUED_ARCHIVE_REQUIRED=enabled` is daarna afzonderlijk via het bestaande testpoolbeheer beschikbaar. De praktijkproef gebruikt een fictieve uitgegeven termijnfactuur en controleert de Office-PDF en controlehash voor en na een testontvangst.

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


### OnSite uitgaande projectberichten — geregistreerde vervolgmigratie (#2546)

De bestaande rapportmigratie moet eerst VERIFIED zijn. De additieve migratie `onsite-office-messages-20261214-v1` voegt uitsluitend expliciet verzonden berichten, persoonlijke ontvangst-/leesbevestigingen en verwijzingen naar bestaande private documenten toe. Interne historische beoordelingsnotities blijven intern. De centrale MariaDB-rapportfixture oefent ook deze migratie en rechten/retourketen. Geen nieuwe workflow, geen DDL op HTTP-verzoek.

Pas na groene CI, reguliere merge, actieve Office-test-release en expliciete bevoegde rootvrijgave:

    set -euo pipefail
    ONSITE_SHA="$(basename "$(readlink -f /srv/brebo/office-test/current)")"
    [[ "$ONSITE_SHA" =~ ^[a-f0-9]{40}$ ]]
    test "$(cat /srv/brebo/office-test/current/.office-source-sha)" = "$ONSITE_SHA"
    ROOT="/srv/brebo/office-test/releases/$ONSITE_SHA/deployment/vps"
    test "$(git hash-object "$ROOT/OfficeOnSiteOfficeMessagesSchema.php")" = 9724a84ef5debe329bfc185c241283fe88c8f1b3
    test "$(git hash-object "$ROOT/onsite-office-messages-migrate.php")" = 48920987999381854d8403dea535f3cf766b351f
    sudo install -o root -g root -m 0700 "$ROOT/OfficeOnSiteOfficeMessagesSchema.php" /usr/local/sbin/office-test-onsite-office-messages-schema.php
    sudo install -o root -g root -m 0700 "$ROOT/onsite-office-messages-migrate.php" /usr/local/sbin/office-test-onsite-office-messages-migrate.php
    test "$(sudo git hash-object /usr/local/sbin/office-test-onsite-office-messages-schema.php)" = 9724a84ef5debe329bfc185c241283fe88c8f1b3
    test "$(sudo git hash-object /usr/local/sbin/office-test-onsite-office-messages-migrate.php)" = 48920987999381854d8403dea535f3cf766b351f
    sudo php /usr/local/sbin/office-test-onsite-office-messages-migrate.php --plan "$ONSITE_SHA"

Bij PENDING en volledige preflight, met expliciete bevestiging:

    sudo php /usr/local/sbin/office-test-onsite-office-messages-migrate.php --apply "$ONSITE_SHA" CONFIRM-OFFICE-TEST-ONSITE-OFFICE-MESSAGES
    sudo php /usr/local/sbin/office-test-onsite-office-messages-migrate.php --verify "$ONSITE_SHA"

Verwacht `ONSITE_OFFICE_MESSAGES_SCHEMA=VERIFIED`. Via de bestaande bevoegde FPM-beheerroute pas na verificatie `OFFICE_TEST_ONSITE_OFFICE_MESSAGES_SCHEMA_VERIFIED=enabled` en `OFFICE_TEST_ONSITE_OFFICE_MESSAGES_ENABLED=enabled` vrijgeven, met behoud van alle bestaande rapport-/pakket-/native-gates. Houd `OFFICE_TEST_ONSITE_OFFICE_MESSAGE_AUDIO_ENABLED` uit totdat het bewaarbeleid en de toegang tot originele audio zijn goedgekeurd; alleen al geregistreerde WAV-bestanden worden geselecteerd, geen automatische opname of externe AI-verwerking.

Acceptatie: vanuit Dossier → OnSite-meldingen → Verzend naar OnSite, kies fictieve medewerker A of een expliciet gekozen ploeg, schrijf tekst/OK, selecteer bestaande private PDF/JPEG/PNG (maximaal vijf; 25 MiB per bestand). Optioneel antwoord op een bestaande melding alleen aan de oorspronkelijke melder. Controleer Verzonden vóór ophalen, Ontvangen na gevalideerde app-ontvangst, Gelezen na expliciete knop; herhaalde verzending/receipt moet idempotent zijn. Controleer beide apps, A/B-isolatie, projectwisseling, intrekking, gewijzigde documentcontext en foutstatus bij ontbrekende vrijgave. Oude interne notities worden niet gepubliceerd. Pushnotificatie, opname van nieuwe audio rechtstreeks vanuit Office en gebruik met echte gegevens zijn nog niet vrijgegeven. Geen productie.

### OnSite automatische taalprojecties — vervolgmigratie (#2542)

Opdrachtgever 15 december 2026: geen verplichte vertaalknop per bericht. Originele tekst/WAV en persoonlijke ontvangst/leesbevestigingen blijven de bron; de optionele taalprojectie wordt na succesvolle commit ingepland, los van aflevering. Eén Office-bericht krijgt per unieke voorkeurstaal van de ontvangers een tekstprojectie; de actuele taal/assignment wordt bij verwerking en uitlezen hercontroleerd. Inkomende report-tekst en originele WAV krijgen afzonderlijke Nederlandse projecties (de huidige Office-werktaal; een persoonlijke operator-taalbron is nog niet ingericht). Structured materiaalvelden en documenten worden niet automatisch vertaald. Geen automatische historische backfill. De post-commit enqueue is best effort: bij een mislukte enqueue blijft de originele melding beschikbaar, maar is een aparte reconciliatie nodig; geen claim van gegarandeerde jobregistratie tijdens een crash. Drie verwerkingspogingen met vijf minuten uitstel; per worker maximaal drie jobs; DB-lock voorkomt parallelle verwerking. Technische veiligheids-/maatvoeringscontrole en originele tekst blijven verplicht.

De additive migratie `onsite-automatic-language-20261215-v1` vereist de geregistreerde rapport- en Office-message-migraties. Volg na groene CI, reguliere merge, actieve release en bevoegde rootvrijgave exact de bestaande root-only OnSite-migratieroute hierboven voor de nieuwe bestanden:
- `OfficeOnSiteAutomaticLanguageSchema.php` Git-blob `f3e117f1d736c026a4292bc993346dec136022e4`, root-eigen `/usr/local/sbin/office-test-onsite-automatic-language-schema.php` (0700).
- `onsite-automatic-language-migrate.php` Git-blob `635f048ac81c6367c7c71dad98b70a95ef5da107`, root-eigen `/usr/local/sbin/office-test-onsite-automatic-language-migrate.php` (0700).
- Verifieer beide blobs in de actieve release en na root-installatie. Gebruik eerst `--plan "$ONSITE_SHA"`; alleen bij PENDING en bevoegde bevestiging `--apply "$ONSITE_SHA" CONFIRM-OFFICE-TEST-ONSITE-AUTOMATIC-LANGUAGE`, daarna `--verify "$ONSITE_SHA"`. Verwacht `ONSITE_AUTOMATIC_LANGUAGE_SCHEMA=VERIFIED`. Installer maakt de bestaande private geverifieerde backup vóór DDL; geen FPM-wijziging.

De bestaande handmatige privacy-/providerflags blijven verplicht. Automatisch verwerken is een nieuw, afzonderlijk organisatiebeleid, geen fictieve toestemming per bericht. Leg rechtmatige grondslag, personeelsinformatie, verwerkers-/retentieafspraken, risico's, kosten- en stopprocedure en expliciete bevoegde privacyvrijgave vast voordat echte inhoud automatisch wordt verwerkt. Worker en Office vereisen aanvullend:
- Office FPM én worker: `OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_SCHEMA_VERIFIED`, `OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_ENABLED`, `OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_POLICY_VERIFIED` (alleen enabled na de betreffende controle); behoud de bestaande taal-, privacy-, rapport-, berichten- en personeelsdetails-gates.
- Integration API: `ONSITE_EMPLOYEE_LANGUAGE_AUTOMATIC_ENABLED` en `ONSITE_EMPLOYEE_LANGUAGE_AUTOMATIC_POLICY_VERIFIED`, naast de bestaande taal-/privacyflags. De HMAC-route accepteert de afzonderlijke server-policy `office-automatic-v1`, nooit een client-supplied policy; de bestaande replay- en budgetbewaking blijft actief. Geen wijziging aan productie.
- De non-root CLI `bin/office-onsite-language-worker.php OFFICE-TEST --check` controleert uitsluitend lokale readiness, test-DB en geregistreerd schema. `--check` is geen providerbewijs. Gebruik de reviewbare units `deployment/vps/brebo-office-test-onsite-language.service` en `.timer` uitsluitend na bevoegde installatie als root-owned systemd-bestanden. Richt de aparte niet-root service-identiteit `brebo-office-test-language` en een root-owned 0600 `/etc/brebo/office-test-onsite-language.env` in volgens de bestaande secret-beheerroute, met exact de test-DSN, bestaande test-DB-gebruiker, report/office-message/personnel/taal/policy/schemaflags, base path, public host en bestaande server-HMAC. De worker krijgt **geen** bestandstoegang tot de private document-root: de bestaande Office-test HTTP-identiteit leest alleen het gevalideerde immutable origineel van een actieve WAV-job via de dedicated TLS-loopbackroute `/office-test/api/onsite/v1/language-voice`. De route vereist de live worker-DB-lock, een pending in-flight WAV-job, actuele project-/manager-/documentrechten en een afzonderlijke random 32-byte hex `OFFICE_TEST_ONSITE_LANGUAGE_VOICE_READER_SECRET` (root-only provisioning in test-FPM én worker-env; nooit de externe provider-HMAC hergebruiken). Alleen 127.0.0.1, exacte host, korte HMAC-tijdgrens, geen redirect/proxy of client-IP-header, geen arbitrary path, geen provider-aanroep door de route; TLS-verificatie verplicht. De HTTP-origin moet op loopback:443 bereikbaar zijn met geldige certificaatketen; geen onveilige TLS-fallback. Na uitrol en bevoegde privacyvrijgave de eerder tijdelijk verstrekte worker-traverse-ACL's op private, document-root en originals gericht verwijderen onder bestaande ACL-backups (behoud alle overige ACL's), controleer dat worker de originelen niet direct kan lezen. `--check` vereist een succesvolle lokale bridge-check naast schema en lokale client-readiness; geen providerbewijs. Geen secrets in Git, logs of chat; geen brede chmod, rootuitvoering of productieverbinding. Voer de fictieve volledige audio-/tekstketen uit onder de exacte service-identiteit; pas daarna timer inschakelen. De units zijn niet automatisch geïnstalleerd of gestart door develop.
- Acceptatie: fictieve ontvangers met pl/en, één NL-bericht met maat 1200 mm; origineel onmiddellijk en aparte leesbevestigingen, daarna eigen taal zichtbaar bij ophalen; fictieve Engelse spraak (origineel afspeelbaar, transcript en NL-voorstel); herhaling dezelfde UUID, gewijzigde assignment/taal, providerfout en intrekking beleidsflag. Behoud originele tekst bij fout. Native apps tonen gelabelde AI-vertaling en origineel; bestaande versies kunnen originele berichten blijven lezen. Handmatige herkenning blijft optionele fallback, niet verplichte verzendstap. Controleer ook privacyvrijgave en live provider vóór afsluiten #2542.

### OnSite gecombineerde medewerkersapp en taalservice (#2375)

Beide native apps worden vanuit één PR op actuele develop geïntegreerd; geen parallelle productie- of mobiele ontwikkelstraat. De bestaande centrale bronpoort bewaakt PHP, MariaDB en Integration API-fixtures; native iOS/Android-build, simulator- en toestelacceptatie blijven aanvullende vrijgavevoorwaarden. De werkpakket- en rapportmigraties hierboven moeten eerst via bevoegd VPS-beheer aantoonbaar geverifieerd zijn. Een succesvolle bronpoort met overgeslagen VPS-job bewijst geen uitrol.

De nieuwe taalservice verwerkt echte inhoud alleen na afzonderlijke privacy-/provideracceptatie. Office-test vereist `OFFICE_TEST_ONSITE_LANGUAGE_ENABLED=enabled` en `OFFICE_TEST_ONSITE_LANGUAGE_PRIVACY_VERIFIED=enabled`; de Integration API vereist `ONSITE_EMPLOYEE_LANGUAGE_ENABLED=enabled` en `ONSITE_EMPLOYEE_LANGUAGE_PRIVACY_VERIFIED=enabled`. Laat deze flags uit zolang grondslag, personeelsinformatie, verwerkersafspraken, retentie, kostenbewaking en bevoegde activatie niet zijn vastgesteld. Een expliciete bevestiging in de app is geen vervanging van die privacytoets. De bestaande server-HMAC, replay- en budgetbewaking blijven verplicht. Geen productiewijziging. De app verstuurt geen medewerker-ID of device-token naar de AI-provider; de inhoud zelf kan wel persoonsgegevens bevatten. Voorstellen vervangen nooit het oorspronkelijke bericht of goedgekeurde werkinstructie. Synthetische CI-fixtures gebruiken geen echte werknemerdata.

Acceptatie met fictieve werknemers A en B: A en B krijgen alleen eigen project/pakketrevisie, ook zonder klokzone; trek toegang A in en controleer actuele weigering. Bevestig lezen en private PDF/foto. Neem een fictieve spraakmelding op, controleer taal, origineel, technische maten en onzekerheid; vertaal de vrijgegeven instructie naar ingestelde taal en toon origineel. Verstuur tekst/twee foto's/materiaalaanvraag, onderbreek de verbinding, herstart en controleer versleutelde herverzending met dezelfde UUID, exact één ontvangst en geen kruiselingse gegevens bij toestelwissel. Projectleider ziet origineel en kan na expliciete toestemming NL-voorstel opvragen en menselijke beoordeling registreren. Materiaalaanvraag is geen inkooporder. Initiële begrenzing: 30 seconden PCM, maximaal twee foto's, één onbevestigde melding per toestel, bestaande taalveldcapaciteit acht tekens. Geen vrijgaveclaim zonder echte toestel- en Office-test-proef.

Aanvullende native acceptatie voor voorlezen: lees de originele Nederlandse werkinstructie en een gecontroleerd vertaalvoorstel voor in de gekozen taal, stop handmatig, wissel werkpakket en zet de app op de achtergrond. Geen terugval naar een andere taal bij ontbrekende stem. Android gebruikt uitsluitend geïnstalleerde stemmen die geen netwerk vereisen; iOS gebruikt de systeemspraakfunctie. Voorleesfunctie schrijft geen bevestiging en is geen bewijs dat een medewerker de instructie heeft begrepen. Fysieke toestelproef en taalstemmen vereist.


## Innovatie AI-bronnenonderzoek: afzonderlijke activering (#2492)

[#2515](https://github.com/JohnBN1970/brebo-office/pull/2515) is uitgerold
naar Office-test: [49141720630](https://github.com/JohnBN1970/brebo-office/actions/runs/49141720630),
actieve SHA `924b1c8e9d4f89fb47d3b23f4685a56401259079`, innovatie HTTP
46/46. De echte gedeelde Worker is niet automatisch gepubliceerd.
Geen tweede deploymentworkflow, geen testdata in productie.

1. Bevoegd beheer installeert uitsluitend de gereviewde blob van
   `office-independent/deployment/vps/innovation-ai-preflight.php` als
   root-owned 0700 bestand
   `/usr/local/sbin/office-test-innovation-ai-preflight.php`.
   Controleer de exacte blob vóór installatie; voer geen deploy-writable
   bestand als root uit. Gebruik de werkelijk actieve, beoordeelde
   Office-test-release-SHA.
2. Voer lokaal uit: `sudo php /usr/local/sbin/office-test-innovation-ai-preflight.php --check <actieve-40-teken-SHA>`.
   Deze controle leest alleen de release-identiteit en het root-private
   testpoolbestand. Hij toont geen geheimen, verandert geen flags en doet
   geen netwerkverzoek. Een geïnterpoleerd geheim of afwijkende pool
   vereist handmatige runtimecontrole; configuratie is geen FPM-bewijs.
3. Afzonderlijke bevoegde goedkeuring voor publicatie van de gedeelde Worker
   via de bestaande beschermde Integration API-release. Behoud andere
   bindings en geheimen. Controleer het account, model, privacy/retentie,
   webtoestemming en kostenbewaking; de technische budgetreservering is
   geen factuurplafond. Workerflags staan in
   [Integration API README](../integration-api/README.md).
4. Na die vrijgave en Worker-publicatie kan bevoegd beheer optioneel
   `--probe <actieve-40-teken-SHA> CONFIRM-OFFICE-TEST-INNOVATION-ROUTE-PROBE`
   gebruiken. Dit is een ondertekende, **opzettelijk ongeldige** aanvraag
   aan de bestaande Worker met alleen kind `innovation_web_research`.
   Er is geen vraag, toestemming of AI-aanroep. Alleen de specifieke
   400-fout met overeenkomend request-ID bewijst route en Workerflags;
   een generieke oude 400, 401 of 404 is geen geslaagde controle.
   Geen productie-uitrol of flagwijziging door de preflight.
5. Pas na afzonderlijke privacygoedkeuring en bewezen Worker-route
   activeert bevoegd beheer de vereiste flags in uitsluitend
   `/etc/php/8.3/fpm/pool.d/brebo-office-test.conf`:
   `OFFICE_TEST_INNOVATION_IDEAS_ENABLED`,
   `OFFICE_TEST_AI_PROPOSALS_ENABLED`,
   `OFFICE_TEST_AI_INNOVATION_ENABLED`,
   `OFFICE_TEST_AI_INNOVATION_PRIVACY_VERIFIED`,
   `OFFICE_TEST_AI_INNOVATION_WEB_ENABLED`,
   `OFFICE_TEST_AI_INNOVATION_WEB_PRIVACY_VERIFIED`.
   Behoud expliciet disabled totdat beheer dit bewust vrijgeeft.
   Gebruik bestaande private backup, syntaxcontrole en reload; geen
   productietestpool of automatische wijziging. Herhaal de lokale check.
6. Ingelogde bevoegde acceptatie in een fictief idee (geen bestaande
   vertrouwelijke innovatie): kies een algemene, openbare vraag, bijv.
   "Welke openbare bronnen beschrijven het reinigen van regenwaterafvoeren
   in Nederland?" en bevestig beide toestemmingen. Voer één gerichte
   bronzoekactie uit. Bewijs echte bronlinks, peildatum, geen
   automatische opslag, bewuste opslag en heropenen/historie. Test ook
   zonder toestemming. Geen zoekresultaat of providerfout is geen PASS.
   Bij een fout: webfunctie in de testpool uitschakelen via bevoegd
   beheer, behoud eerdere lokale beoordeling; onderzoek zonder
   vertrouwelijke gegevens. Geen automatisch GO/NO-GO of productie.


### CompanyControl Sandbox: vaste bevoegde brokerinstaller (#2521)

De centrale develop-uitrol van #2521 is aantoonbaar actief op `84384739dd8872f827169cc613bfcf342e6f3662` ([VPS-bewijs](https://github.com/JohnBN1970/brebo-office/actions/runs/49152465470/job/151203114180)). De root-beheerde ontwikkelservice is afzonderlijk. Gebruik de vaste, afgebakende `office-independent/deployment/vps/companycontrol-development-install.sh` in plaats van telkens een lang terminalscript. Installeer uitsluitend een onafhankelijke gereviewde, immutable Git-blob als root-owned `/usr/local/sbin/office-test-companycontrol-development-install` (0700); controleer de hash van de private kopie met de reviewbron, en voer geen script rechtstreeks vanuit de door deploy beschrijfbare releasemap uit.

De helper biedt `--plan <actieve-SHA>` (alleen lezen), `--apply <actieve-SHA> CONFIRM-OFFICE-TEST-DEVELOPMENT` en `--verify <actieve-SHA>`. Alleen de twee vastgepinde gereviewde #2521-brokerbestanden, twee expliciete Sandbox-flags en een beperkte drop-in voor de bestaande SDK-credential/timeout zijn toegestaan. De actieve release en overige SDK-blobs moeten overeenkomen; een nieuwere release mag alleen dezelfde gereviewde bestanden leveren. De bestaande timer, brokeridentiteit en credentials blijven behouden. Een lopende dispatch wordt nooit onderbroken. Private configuratie- en SQLite-backup, foutafhandeling, herstel van serviceconfiguratie en idempotente verificatie zijn inbegrepen; geen automatische DB-rollback, algemene root-shell, productie of nieuwe workflow. Ingelogde ketenacceptatie met een nieuwe fictieve opdracht blijft vereist.

Dit is een eerste vaste installatieroute, geen generieke geprivilegieerde auto-updater. Voor latere andere componenten is een afzonderlijk gereviewde vaste operatie of onafhankelijke root-vertrouwde, ondertekende allowlist nodig. Geef webserver, GitHub-deployidentiteit en Codex geen algemene sudo- of rootbevoegdheid.


### Fase 28 — AI-voorstel vóór bouw

Behoud de eerder bewezen fase-27-service en dezelfde vaste installer. Na merge en bevestigde
Sandbox-uitrol kan bevoegd beheer de gereviewde helper met de nieuwe vastgepinde broker- en
build-blobs via dezelfde plan/apply/verify-route installeren. De private ledger wordt
additief uitgebreid met development_plans; geen uitvoering bij een actieve of onzekere
planclaim of build. Alleen een openbaar goedgekeurde, ontvangen eigen opdracht kan met
afzonderlijke toestemming een AI-voorstel krijgen; de UI geeft de capability pas weer
na brokerupdate. Geen automatische productie of GitHub-codepublicatie; de bestaande
centrale ontwikkelstraat blijft leidend. Zie de SDK-handleiding voor de scope en beperkingen.


### Office-test 12Build: afzonderlijke oneshot-acceptatie (#2602)

De metadata- en auto-leadservices blijven afzonderlijke non-root oneshots. Hun
tijdelijke systemd-uitvoeringstijd kan na succesvolle deactivatie verdwenen zijn.
Gebruik geen gewijzigde unit, `RemainAfterExit`, losse drop-in of gefingeerd
statusbewijs om de bestaande installergrens te passeren.

Na groene gecombineerde CI, reguliere merge en bewezen actieve Office-test-release
installeert bevoegd beheer uitsluitend de twee gereviewde installerblobs als
root-owned 0700 kopieën op de bestaande paden:
`/usr/local/sbin/office-test-twelvebuild-details-install` en
`/usr/local/sbin/office-test-twelvebuild-auto-leads-install`.
Vergelijk beide exacte blobs met de gereviewde PR/commit vóór en na installatie;
de installers kopiëren en controleren de helper zelf in hun root-private staging.
Geen nieuwe schema's, databasegrants of unitbestanden voor dit herstel.
Verifieer de actuele schema's en houd provider, beide oneshots en timer inactief.
Bij een bewezen eerdere fout: onderzoek eerst de oorzaak, reset uitsluitend de
betreffende mislukte unit na herstel; geen automatische reset.

Bevoegd beheer voert vervolgens met de **actieve 40-teken release-SHA** uit:

    /usr/local/sbin/office-test-twelvebuild-details-install --accept-service "$SHA" CONFIRM-OFFICE-TEST-TWELVEBUILD-DETAILS-ACCEPTANCE
    /usr/local/sbin/office-test-twelvebuild-auto-leads-install --accept-service "$SHA" CONFIRM-OFFICE-TEST-TWELVEBUILD-AUTO-ACCEPTANCE

Alleen deze expliciete modus start synchroon de vooraf gecontroleerde service.
De helper gebruikt een verse journalcursor, boot-ID, vertrouwde unit/UID/invocation
en beide exacte PASS-markeringen, plus succesvolle systemctl-start. De root-private
`/run/brebo-office-test-twelvebuild-acceptance`-bewijzen zijn afzonderlijk,
gekoppeld aan actieve release/symlinkgeneratie, unitblob, UID, boot en
configuratiehashes. Een nieuwe acceptatie trekt eerst het vorige bewijs in.
Ontbrekende, veranderde of latere uitvoering, ontbrekende journald-gegevens,
reboot of release/configuratiewijziging vereist verse acceptatie. Geen geheimen
worden getoond; de unit en workerrechten blijven ongewijzigd.

Verwacht `TWELVEBUILD_DETAILS_ACCEPTANCE=PASS` en
`TWELVEBUILD_AUTO_ACCEPTANCE=PASS`. Pas daarna kan bevoegd beheer de bestaande
`--install-file-units`- en `--install-hook`-modi met hun eigen bevestigingen
gebruiken. Die starten geen services/timer. Doe alle detailinstallatiehandelingen
vóór wijzigingen aan de details-env; na een configuratiewijziging is nieuwe
acceptatie vereist als nog een installatiehandeling nodig is. Bestandsunits
installeren is geen bewijs van binaire leverancier-download: socket en
FPM-downloadflag blijven uit totdat de echte downloadroute en autorisatie
afzonderlijk zijn bewezen. Controleer ingelogd PDF en berichtbijlage,
herhaalde interne leadregistratie zonder duplicaten, daarna hooks en timer.
Geen productie, uitgaande 12Build-mutaties of nieuwe deploymentworkflow.


#### 12Build bestandsdienst: gescheiden PHP-FPM-identiteit

De actuele pool `[brebo-office-test]` draait als `brebo-office-test:brebo`;
`brebo-deploy` is de deployment-/CLI-identiteit en niet de HTTP-peer.
De eerdere socketblob `bb8f52b2321a2c9c7d4eb432f7ad69af2d93dc99`
gaf uitsluitend deploy toegang (0600). De rechtstreekse binaire
leveranciersproef slaagde, maar de ingelogde download bereikte geen worker.
De gereviewde socket gebruikt daarom `SocketUser=brebo-office-test`,
`SocketGroup=brebo`, `SocketMode=0600`. De non-root worker
`brebo-12build`, databasegrants, root-private envs en authenticatie blijven
ongewijzigd. De installer weigert een afwijkende of onbetrouwbare testpool;
geen gedeelde groepstoegang, brede chmod, wijziging van FPM-user of losse drop-in.

Bevoegd beheer houdt de FPM-downloadflag uit tijdens de omschakeling,
stopt de oude socket en wacht totdat alle bestandsrequests zijn afgerond.
Na gecombineerde groene CI, reguliere merge, bevestigde actieve release en
root-installatie van de exacte gereviewde detailsinstaller opnieuw
`--accept-service` uitvoeren. `--install-file-units` accepteert als
vervangingsbron alleen de hierboven vastgelegde oude socketblob en bewaart
een root-private backup onder `/var/backups/brebo-office-test`. Andere
afwijkende units/drop-ins, actieve socket of lopende requests blokkeren
vervanging. De installer start of activeert niets. Geen schemawijziging.

Start vervolgens de gereviewde socket afzonderlijk en verifieer het
daadwerkelijke pad `/run/brebo-office-test-twelvebuild-files.sock` als
`brebo-office-test:brebo:600`. Probeer de twee reeds bewezen PDF's via
de bestaande PHP-gateway als `brebo-office-test`, niet als `brebo-deploy`.
Verifieer ook dat deploy en een andere niet-root identiteit zonder aparte
privileges geen sockettoegang hebben. Pas bij succesvolle gatewayproeven
de downloadflag in de test-FPM-pool activeren en de pool valideren/herladen;
ingelogde PDF-/berichtbijlageproeven en afzonderlijke onbevoegde HTTP-proef
blijven vereist. Bij falen downloadflag uit en socket gestopt houden;
geen verruiming van permissies en geen timeractivering. De oude create-once
FPM-provisioning met gedeelde deployidentiteit is geen passende
bestandsdienstconfiguratie; migreer zo'n pool niet automatisch.
