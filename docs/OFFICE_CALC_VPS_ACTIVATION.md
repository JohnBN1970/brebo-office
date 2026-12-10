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
    EXPECTED_BLOB="288b60ba31b6c908509f90f99c044373c1f424df"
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
    sudo php /srv/brebo/office-test/current/deployment/vps/crm-calc-schema-preflight.php --check-workbench
    sudo php /srv/brebo/office-test/current/deployment/vps/crm-calc-schema-preflight.php --check-ai-proposals

Verwacht CALC_SCHEMA=VERIFIED, CALC_MIGRATION_*:READY en SCHEMA_READY_FOR_ACTIVATION voor beide preflights. Bewaar alleen niet-geheime statusregels.

## Nog afzonderlijk te activeren

Deze schema-CLI wijzigt geen PHP-FPM-flags, gebruikersrechten of externe AI-provider. De flags OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED, OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED, OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED en OFFICE_CALC_AI_PROPOSALS_SCHEMA_VERIFIED stonden bij preflight op unset. Activeer ze alleen ná schemaverificatie via de bestaande bevoegde FPM-beheerroute, na backup en syntaxcontrole. Een expliciete disabled is geen toestemming om die te overschrijven.

Daarna volgt ingelogde fictieve ketenacceptatie: Deal → Calc-recept, materialen en normuren → offerte/hash → acceptatie → project → vergrendelde werkbegroting, met revisie-, rechten-, AI- en documentcontroles. Geen echte mails, betalingen of facturen. Tot die volledige praktijkproef is geslaagd blijft de module in controle; niet gereed.

De actuele overdracht en uitrolreferenties horen in docs/OFFICE_DEVELOPMENT_STATUS.md en issue #2338.
