# CompanyControl Calc — gecontroleerde databaseactivering op Office-test

## Scope en bron

Opdracht: issue #2338. Doel: uitsluitend de geïsoleerde Office-test-VPS met database brebo_office_test. Productie, externe koppelingen, bestaande offertes en calculaties blijven ongewijzigd.

De read-only preflight van 10 december 2026 op release 78a4ecf9c79c5bfea04fac692d90d2e02b370a68 gaf CRM_CALC_SCHEMA_PREFLIGHT=SCHEMA_ONLY_PASS. Drie geregistreerde uitbreidingen staan op PENDING:

- calc-commercial-20261209-v1 — 37797e5820a5686485f1f357a4e2d7c9c831e34a12c3782f53da0b7df2eda1ac: vijf commerciële versievelden en receptoverrides;
- calc-structure-20261209-v1 — 33638911da2c9c676f2e70d4bfac7a8a764fe105fc8f950cd7c5e8575e73e4a6: paragrafen en regelkoppelingen;
- calc-ai-proposals-20261210-v1 — f843b78e2c3b28eccb2cda492aab878aeeac8252acc6b60fdea0101fe0171f6d: AI-voorstellen en beoordelingsgebeurtenissen.

Preflight bewijst geen SQL-schrijfrechten, back-up, migratie-uitvoering, FPM-featureflags of ingelogde gebruikersacceptatie.

## Bestaande route, met gerichte root-only CLI

De normale GitHub/VPS-deployer draait zonder databaseschrijfrechten. De nieuwe Office-test Calc-beheer-CLI gebruikt exact de bestaande geregistreerde OfficeCalcWorkbenchSchemaPlan-allowlist en voert geen algemene SQL uit. Geen nieuwe deploymentpipeline, webinstaller of productieacties.

Beveiliging: alleen root via CLI; vastgepinde actieve release-SHA; root-private testdatabaseconfig; exact de drie bestaande migratie-ID's; SQL-bronchecksums; gecontroleerde metadata en ledger; exclusieve lock; een privé-gzip-databasebackup met integriteitscontrole vóór alle DDL. De broncode van de plan-klasse wordt aan de gereviewde Git-blob 650241151a103d98231dcdb9ec49bc54370bb435 getoetst en uitsluitend vanuit een tijdelijke root-owned kopie geladen.

### 1. Actieve release en scriptblob verifiëren

Voer pas na de geslaagde merge, source gate en VPS-uitrol uit op de bevoegde VPS-terminal. De onderstaande scriptblob is de reviewversie van deze PR; pas bij wijziging de verwachte blob alleen na nieuwe review aan.

    set -euo pipefail
    CALC_SHA="$(basename "$(readlink -f /srv/brebo/office-test/current)")"
    [[ "$CALC_SHA" =~ ^[a-f0-9]{40}$ ]]
    test "$(cat "/srv/brebo/office-test/current/.office-source-sha")" = "$CALC_SHA"
    CALC_SOURCE="/srv/brebo/office-test/releases/$CALC_SHA/deployment/vps/calc-migrate.php"
    EXPECTED_BLOB="2ced8425f4c211512c6ebce5096663111df12f2e"
    test "$(git hash-object "$CALC_SOURCE")" = "$EXPECTED_BLOB"
    sudo install -o root -g root -m 0700 "$CALC_SOURCE" /usr/local/sbin/office-test-calc-migrate.php
    test "$(sudo git hash-object /usr/local/sbin/office-test-calc-migrate.php)" = "$EXPECTED_BLOB"
    sudo php /usr/local/sbin/office-test-calc-migrate.php --plan "$CALC_SHA"

Verwacht CALC_PLAN=PASS NO_WRITES=YES. Bij een afwijkend migratie-ID, checksum, actieve release, bestaand schema, root-bestand of onverklaarde BLOCKED-status: stop; geen handmatige SQL importeren.

### 2. Additieve migraties na controle van planuitvoer

Uitvoering vereist afzonderlijke expliciete bevestiging en maakt eerst een privé-backup onder /var/backups/brebo-office-test. De gzip-inhoud wordt gecontroleerd, maar een volledige terugzetproef is hiermee niet aangetoond.

    sudo php /usr/local/sbin/office-test-calc-migrate.php --apply "$CALC_SHA" CONFIRM-OFFICE-TEST-CALC

Een onvoldoende backup, ontbrekende SQL-bevoegdheid, partial schema of gewijzigde checksum stopt veilig. MariaDB-DDL heeft geen automatische rollback; bij een fout niet blind opnieuw uitvoeren maar huidige tabellen en ledger inspecteren.

### 3. Read-only verificatie

    sudo php /usr/local/sbin/office-test-calc-migrate.php --verify "$CALC_SHA"

Verwacht CALC_SCHEMA=VERIFIED, drie migraties met status READY en een geldige migratieregistratie. De CLI meldt tevens de vijf alleen-lezen CALC_FLAG-statussen. Bewaar alleen niet-geheime statusregels. Root voert geen losse PHP-scripts uit de door de deploygebruiker beschrijfbare releasemap uit.

## Nog afzonderlijk te activeren

Deze schema-CLI wijzigt geen PHP-FPM-flags, gebruikersrechten of externe AI-provider. De flags OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED, OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED, OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED, OFFICE_CALC_AI_PROPOSALS_SCHEMA_VERIFIED en OFFICE_CALC_MARGIN_METHOD_SCHEMA_VERIFIED stonden bij preflight op unset. Activeer ze alleen ná schemaverificatie via de bestaande bevoegde FPM-beheerroute, na backup en syntaxcontrole. Een expliciete disabled is geen toestemming om die te overschrijven.

Daarna volgt ingelogde fictieve ketenacceptatie: Deal → Calc-recept, materialen en normuren → offerte/hash → acceptatie → project → vergrendelde werkbegroting, met revisie-, rechten-, AI- en documentcontroles. Geen echte mails, betalingen of facturen. Tot die volledige praktijkproef is geslaagd blijft de module in controle; niet gereed.

De actuele overdracht en uitrolreferenties horen in docs/OFFICE_DEVELOPMENT_STATUS.md en issue #2338.


## Afzonderlijke vier FPM-schemaflags activeren na CALC_SCHEMA=VERIFIED

De root-only database-installatie meldt CALC_SCHEMA=VERIFIED en dat FPM-flags niet zijn gewijzigd. Dat is het bedoelde onderscheid: een groen schema alleen activeert de gebruikersschermen niet.

De in issue #2338 toegevoegde CLI gebruikt een **root-owned beoordeelde kopie** van het script, en controleert opnieuw de volledig geïnstalleerde/geverifieerde Calc-migraties via de bestaande root-only migratiehelper met vastgepinde blob. Geen vrije SQL, geen AI-provideractivering. De configuratie wordt alleen op het geïsoleerde Office-test-PHP-FPM-poolbestand gewijzigd. Een expliciete disabled, dubbele of afwijkende flag leidt tot blokkering.

**Uit te voeren na merge en bevestigde uitrol, in de rootconsole van de Office-test-VPS:**

    set -euo pipefail
    CALC_SHA="$(basename "$(readlink -f /srv/brebo/office-test/current)")"
    [[ "$CALC_SHA" =~ ^[a-f0-9]{40}$ ]]
    test "$(cat /srv/brebo/office-test/current/.office-source-sha)" = "$CALC_SHA"
    FLAG_SOURCE="/srv/brebo/office-test/releases/$CALC_SHA/deployment/vps/calc-activate-flags.php"
    FLAG_BLOB="800879b82121057c7c416fba01c70ec0d789d79f"
    test "$(git hash-object "$FLAG_SOURCE")" = "$FLAG_BLOB"
    sudo install -o root -g root -m 0700 "$FLAG_SOURCE" /usr/local/sbin/office-test-calc-activate-flags.php
    test "$(sudo git hash-object /usr/local/sbin/office-test-calc-activate-flags.php)" = "$FLAG_BLOB"
    sudo php /usr/local/sbin/office-test-calc-activate-flags.php --plan "$CALC_SHA"

**Eerst controleren:** schema-verificatie is nog geslaagd, de vier Calc-flags zijn unset of enabled, en de uitvoer eindigt in CALC_FPM_PLAN=PASS NO_WRITES=YES. Een expliciet disabled, BLOCKED of mismatch is een stopcriterium; geen handmatig overschrijven.

Bij een geslaagd plan kan dezelfde bevoegde beheerder activeren:

    sudo php /usr/local/sbin/office-test-calc-activate-flags.php --apply "$CALC_SHA" CONFIRM-OFFICE-TEST-CALC-FLAGS
    sudo php /usr/local/sbin/office-test-calc-activate-flags.php --verify "$CALC_SHA"

De CLI bewaart de oude FPM-poolconfiguratie in een root-private back-up, voegt uitsluitend ontbrekende van vier expliciete schemaflags toe en voert php-fpm8.3 -t uit vóór de service-reload. Een mislukking na wijziging triggert terugzetten en opnieuw reload proberen. In beide uitvoercontexten worden geen geheime FPM- of databasewaarden gepubliceerd.

**Let op:** CALC_FPM_FLAGS=ENABLED_IN_CONFIG betekent dat de vier schemaflags in het bedoelde FPM-configbestand staan, niet dat de webwerknemers en alle gebruikersprocessen feitelijk zijn geaccepteerd. De AI-schemaflag is alleen opslaggereedheid; OFFICE_TEST_AI_PROPOSALS_ENABLED, OFFICE_TEST_AI_CALCULATION_ENABLED en providertransports worden niet geactiveerd.

Daarna met fictieve gegevens de ingelogde keten controleren: Deal → berekening, recepten, materialen, commerciële percentages, paragrafen → offerteversie/hash → acceptatie → project → vergrendelde werkbegroting. Controleer daarnaast afwijzingen, revisieconflicten, AI-voorstelopslag en -review, en behoud van bron-/hoeveelheden. Pas na geslaagde live gebruikersacceptatie de functionele status op gereed zetten.


## Aanvulling: keuze Marge of Staartkosten per calculatie/onderdeel (10 december 2026)

De centrale calculatiekern bewaart twee **wederzijds uitsluitende** prijsmodellen in dezelfde canonieke `calculation_versions`:

- `tail_costs`: algemene kosten, risico en winst als afzonderlijke staartcomponenten. Centrale percentages met een gecontroleerde override per bouwdeelrecept of losse regel.
- `single_margin`: één commerciële opslag op de **directe kostprijs**; geen tweede laag AK, risico of winst. Centrale opslag met een gecontroleerde override per bouwdeelrecept of losse regel. Dit is een opslagpercentage op kosten, niet de brutomarge als deel van de verkoopprijs.

De commerciële eindcorrectie blijft een aparte éénmalige aanpassing. Per wijziging blijven rechten, revisietoken, actor en audit verplicht. Een uitgegeven offerte blijft aan de exacte source hash en uitgifteversie gebonden.

**Nieuwe geregistreerde additieve migratie:** `calc-commercial-method-20261210-v1` met exact `SHA256 2a00ac433417bd2edac76f6a5ba4e20c0edf47e26aaa9a6e9c104d2cac634e8f`. Nieuwe velden `commercial_method` (standaard `tail_costs`), `single_margin_pct`, `margin_pct` per recept en de nieuwe `office_calc_line_commercial_overrides`-tabel. Bestaande bedragen, aantallen en uitgiftes worden niet geconverteerd. Tot goedgekeurde VPS-activering is de nieuwe methode achter `OFFICE_CALC_MARGIN_METHOD_SCHEMA_VERIFIED` afgeschermd; de oudere staartmethode blijft werken.

**VPS-volgorde na geslaagde merge en centrale uitrol:** open uitsluitend de rootconsole van de geïsoleerde Office-test-VPS. Gebruik eerst het actieve `CALC_SHA` en controleer de bronblob van `calc-migrate.php` (`de0bd012695f69fcd89865eeea8a83e70d8f67d4`) voordat deze opnieuw als root-owned `/usr/local/sbin/office-test-calc-migrate.php` wordt geïnstalleerd. Controleer `--plan "$CALC_SHA"`: de oude migraties moeten `READY` zijn, de nieuwe mag `PENDING` zijn. Alleen na expliciete controle van de planuitvoer: `--apply "$CALC_SHA" CONFIRM-OFFICE-TEST-CALC`, gevolgd door `--verify "$CALC_SHA"`. De volledige privéback-up en geregistreerde checksumcontroles blijven verplicht.

Vervolgens moet het vijfde schemaflag worden geactiveerd met de vernieuwde, beoordeelde root-owned `calc-activate-flags.php` (bronblob `03d3e5b79093cf3ccdcc44e94cf3202ee77bdfd6`). Deze weigert ontbrekende schema's of expliciet disabled, maakt een private pool-back-up, valideert PHP-FPM-syntaxis en probeert herstel bij reloadfouten. Volg de bestaande `--plan`, `--apply`, `--verify` stappen hierboven; de vier eerder geactiveerde flags blijven ingeschakeld.

**Vrijgave blijft afhankelijk van ingelogde Office-test-acceptatie** voor centrale methode, afzonderlijke percentages, recept en losse regel, revisieconflict, offertevernieuwing, PDF, acceptatie, projectoverdracht en vergrendelde werkbegroting. Productie, externe AI-activering, e-mail en betalingen blijven buiten scope.

## Aanvulling: bedrijfsbrede Calc-afdrukprofielen (11 december 2026)

De additieve migratie `calc-print-profiles-20261211-v1` (SHA256 `1a40c0f3ebd520d3c413ca1d5d2267f3d634bc4f613361c3b6879a9e15d3da7f`) voegt alleen `office_calc_print_profile_revisions` toe. De bestaande centrale Calc VPS-plan-, back-up-, apply- en verify-route bevat deze migratie. Geen aanpassing aan calculatieregels of uitgiftes. Het zesde schemaflag `OFFICE_CALC_PRINT_PROFILES_SCHEMA_VERIFIED` blijft uit totdat tabel en registratie gecontroleerd zijn; de standaardprofielen blijven zonder dit flag beschikbaar. De oudere blobpinnen in de gedateerde toelichting hierboven zijn vervangen door de actuele pins in de installatiecommando's.

Na groene PR, merge en bewezen actieve VPS-release: volg de bestaande root-only installatiecommando's met de actuele gecontroleerde release-SHA, migrator-blob `943b6212414f67ba91e8e06c377f72788b4e3b22` en activator-blob `80e2c3b3f767cccff388c8e5d4cea4f4c7ea10`. Controleer eerst `--plan`: alle bestaande migraties READY; print_profiles PENDING of READY. Alleen bij correct plan `--apply` met de bestaande expliciete bevestiging, gevolgd door `--verify`. Daarna pas de bijgewerkte flags-CLI. Geen handmatige DDL uit de webapp en geen uitvoering van ongeverifieerde bestanden als root. Shared-hosting en productie blijven buiten deze vrijgave.

Praktijkacceptatie in Office-test met fictieve gegevens: bevoegde sitebeheerder maakt in Calc > Beheer een bedrijfssjabloon met kolomkeuzes, regeldetails en interne notities. Een andere bevoegde calculator gebruikt het sjabloon; deze mag geen sjabloon wijzigen zonder sitebeheerrecht. Een nieuwe revisie laat de oude versie intact. Controleer CSRF, verouderde revisie, concepttoegang, standaardprofielen bij uitgeschakeld schemaflag en ongewijzigde directe kosten en calculatie-audit. Oude sjabloonversie toont de oude indeling op de actuele berekening, niet een historische uitgifte. Klantoffertes, persistente regelbestemmingen en verkoopprijstoerekening vallen buiten deze batch.


## Aanvulling: centrale bedrijfseenheden (14 december 2026)

De bestaande Calc-schema-allowlist bevat ook `calc-unit-catalog-20261212-v1` met exact SQL-SHA256 `e289a8bf5c566cc66536922cdd3b875e26d4000696adea081665cc06da735507`. Eén additieve tabel `office_calc_unit_revisions` voor onveranderlijke bedrijfseigen codes/revisies, met operator-FK, primaire sleutel en binaire codecollatie. De shared-hostinginstaller en de bevoegde VPS-plan/verify-route controleren dezelfde SQL, ledger en metadata. Geen automatische schema- of flagactivering door deployment.

De actuele installatiecommando's hierboven gebruiken migrator-blob `c5726232b9e7798ee913f2f48f2f2ff968ee45f7`, schema-plan-blob `2ff01862bff85cc722c63c22a68a5a8a1c3666bf` en activator-blob `79e0e89be7dba44fc6829496ca79e8894fe03e4a`. De gedateerde eerdere pins en aantallen zijn historisch; het huidige schema-plan omvat zes migraties en het afzonderlijke flags-script zeven expliciete schemaflags. Pas na gereviewde merge en bevestigde Office-test-release de root-owned copies actualiseren. Verwacht bij `--plan` bestaande geregistreerde migraties READY en unit_catalog PENDING, REGISTER_EXISTING of READY; iedere afwijking BLOCKED vereist beoordeling. Alleen na afzonderlijke bevestiging en private backup `--apply`, vervolgens `--verify`. Controleer dat `CALC_MIGRATION_unit_catalog=calc-unit-catalog-20261212-v1:READY` en `CALC_SCHEMA=VERIFIED` zijn gemeld. Daarna pas afzonderlijke bevoegde flagactivering via de bestaande flags-CLI; expliciet disabled blijft geblokkeerd.

Praktijkproef: bevoegde sitebeheerder maakt in Calc > Beheer een fictieve bedrijfseenheid en een tweede revisie, controleert rechten en historie, gebruikt de actieve code op een conceptregel, inactiveert de code en verifieert dat historische regels onveranderd blijven. Vaste fysieke eenheden blijven bruikbaar zonder opt-in en er worden geen historische bedragen of hoeveelheden geconverteerd. Geen productie of nieuwe deploymentworkflow.

## Aanvulling: ontbrekende native arbeidsvelden voor bestaande .calc-bestanden (17 december 2026)

Vervolg op #2616: geen nieuwe calculatie-engine. De geïsoleerde Office-test-preflight vond de vier arbeidsvelden en de geregistreerde herkomsttabel niet. De overige native hoeveelheids-/kostentypen, revisiestatus, bronvelden en primaire sleutels zijn geschikt. De gedeelde migratieplanner gebruikt precies twee additieve, gecontroleerde migraties:

- `calc-external-labor-prerequisite-20261217-v1`: SHA256 `8b85d999605b302f8922a591609976b5215e293e801938b6edaaf50d9731b1f7`; vier nullable arbeidsvelden, geen wijziging van bestaande waarden.
- `calc-external-history-20261217-v1`: bestaande SHA256 `9d6ed2eb5c46517315ff9712f3274f973d4efffe7392afaa587a2f368cd0a0f4`; onveranderde herkomsttabel. Afwijkende checksum, deels aanwezige arbeidsvelden of een ongeregistreerde herkomsttabel blokkeren.

Historische bronpinnen van de uitbreiding van 17 december (voor actuele installatie zie de laatste aanvulling): migrator `13a3910386474aa9ee4a0b51ddfc4570a8a8839b`, planner `79576a05fdd757b6a6383795e7259fcca0c3d95e` en bestaande algemene activator `7e2683d9b195fad9cb3924fad7d3566d791c4cf1`. Gebruik uitsluitend deze afgescheiden testmodus:

```bash
sudo php /usr/local/sbin/office-test-calc-migrate.php --plan-external "$CALC_SHA"
# Alleen na beoordeling van beide statussen en expliciete bevestiging:
sudo php /usr/local/sbin/office-test-calc-migrate.php --apply-external "$CALC_SHA" CONFIRM-OFFICE-TEST-CALC-EXTERNAL
sudo php /usr/local/sbin/office-test-calc-migrate.php --verify-external "$CALC_SHA"
```

Dezelfde privéback-up, actieve-releasecontrole, isolatie en ledger blijven verplicht. Pas na `CALC_EXTERNAL_SCHEMA=VERIFIED` en afzonderlijke beoordeling mogen de testpoolflags voor arbeid en herkomst respectievelijk de externe bevestigingsroute aangezet worden. De bestaande algemene flagactivator verandert deze externe flags niet. Preview, bronhistorie en financiële bevestiging zijn afzonderlijke gates. Geen automatische productieactivering, geen import van referentiebestanden in Git, geen vervanging van de geaccepteerde versie. Een ingelogde proef met echte bewijsbron in Office-test blijft vereist voor de projectketen.


## Aanvulling: vrije staartregels — afzonderlijke schema-proef (19 december 2026)

PR #2661 voegt uitsluitend de additieve migratie `calc-ordered-tail-20261218-v1` toe (SQL-SHA256 `33cebff5711e880e20448d16e52a07716ac80f0718e01967eef94c100cb2d55f`). Actuele gereviewde kandidaatpinnen: migrator `2ced8425f4c211512c6ebce5096663111df12f2e`, planner `4c9702e9371d00a15146d3db8b50e474881afd2d`, algemene activator `800879b82121057c7c416fba01c70ec0d789d79f`. De installatiecommando's in dit document gebruiken dezelfde actuele blobs. De eerdere gedateerde pins zijn historisch.

Pas na groene gecombineerde CI, review, merge en bewezen actieve Office-test-release: volg de bestaande root-only installatieprocedure, controleer eerst de exacte release-SHA en beide bijgewerkte root-owned scripts. Gebruik voor de nieuwe kolom alleen de afgescheiden modus:

```bash
sudo php /usr/local/sbin/office-test-calc-migrate.php --plan-ordered-tail "$CALC_SHA"
# Alleen na gecontroleerde planuitvoer en afzonderlijke expliciete bevestiging:
sudo php /usr/local/sbin/office-test-calc-migrate.php --apply-ordered-tail "$CALC_SHA" CONFIRM-OFFICE-TEST-CALC-ORDERED-TAIL
sudo php /usr/local/sbin/office-test-calc-migrate.php --verify-ordered-tail "$CALC_SHA"
```

De bestaande root-only migratiebewaking, private databaseback-up, ledger en checksumcontrole blijven intact. De algemene activator activeert uitsluitend de bestaande zeven flags; `OFFICE_CALC_ORDERED_TAIL_SCHEMA_VERIFIED` blijft buiten die automatische lijst en vereist afzonderlijke bevoegde schema-/configuratiebeoordeling. Geen schema-installatie of flagactivering in deze PR, geen wijziging van de actieve verkoopprijs of offertebinding, geen productie.
