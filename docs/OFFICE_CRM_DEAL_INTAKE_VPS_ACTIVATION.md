# CompanyControl — Deal-intake activeren op de Office-test-VPS

## Vastgestelde situatie

- De Deal-intake is in [PR #2344](https://github.com/JohnBN1970/brebo-office/pull/2344) gemerged als `79ae301124af983f8ec77802038caf9713d89149`.
- De [centrale VPS-uitrol](https://github.com/JohnBN1970/brebo-office/actions/runs/48489798279) van deze commit is geslaagd. HTTP-/CSS- en broncontroles zijn geen bewijs van een schrijvende, ingelogde Deal-intake.
- De VPS-gebruiker `brebo-deploy` heeft geen root-toegang en mag de database niet wijzigen. De shared-hostingmigratie `office_test_deal_intake_migration.php` werkt voor een andere database en wordt niet op de VPS uitgevoerd.

## Bestaande, gerichte beheerroute

Gebruik uitsluitend de bestaande, bevoegde root-/VPS-beheerderstoegang. **Geen nieuwe deployworkflow, credentials, sudo-grants of HTTP-migratie toevoegen.** De volgende CLI staat met dit wijzigingspakket in `office-independent/deployment/vps/deal-intake-migrate.php`. Hij is ontworpen voor uitsluitend `brebo_office_test` en weigert een andere actieve release.

Voordat de rootbeheerder de CLI uitvoert, moet de betrokken commit van de PR gereviewd zijn. De releasemap is in beheer van `brebo-deploy`; vertrouw die inhoud nooit enkel omdat het een releasepad is. Controleer de codehash van het uitvoerbare script tegen de goedgekeurde GitHub-blob. De CLI vergelijkt zelfstandig de SQL-bestandsinhoud met de gereviewde, vaste SHA-256 `b1a78de0f1e0805d1c64ba64312cba18e5cb8e1c2aaa4d6a46a9189d8a308f62` en de release-identiteit met de opgegeven SHA.

Stel `DEAL_RELEASE_SHA` in op de **volledige, actuele en na merge op Office-test bevestigde** release-SHA. Gebruik geen historische SHA zodra een nieuwere release actief is.

### 1. Read-only planning

```bash
sudo php "/srv/brebo/office-test/releases/${DEAL_RELEASE_SHA}/deployment/vps/deal-intake-migrate.php" --plan "$DEAL_RELEASE_SHA"
```

Verwacht: database `brebo_office_test`, de bestaande tabel `office_crm_opportunities` als InnoDB met juiste primaire sleutel, correcte migratieledger, en precies twee doel-tabellen. Een afwijkend, deels of ongeregistreerd schema blokkeert de installatie.

### 2. Additieve installatie met voorafgaande privéback-up

```bash
sudo php "/srv/brebo/office-test/releases/${DEAL_RELEASE_SHA}/deployment/vps/deal-intake-migrate.php" --apply "$DEAL_RELEASE_SHA" CONFIRM-OFFICE-TEST-DEAL-INTAKE
```

De CLI maakt vóór nieuwe DDL een privé-compressieback-up in `/var/backups/brebo-office-test` (root-only) en toont alleen de hash, niet de inhoud of credentials. Als de back-up faalt, worden geen tabellen aangemaakt. DDL in MySQL auto-commit; bij een gedeeltelijke installatie eerst inspecteren, niet blind opnieuw toepassen. Er worden geen bestaande Deal-, Lead- of projectrecords gewijzigd.

### 3. Read-only verificatie

```bash
sudo php "/srv/brebo/office-test/releases/${DEAL_RELEASE_SHA}/deployment/vps/deal-intake-migrate.php" --verify "$DEAL_RELEASE_SHA"
```

Verifieer kolommen, twee foreign keys naar `office_crm_opportunities`, unieke eventrevisie, migratiechecksum en DB-identiteit.

### 4. Expliciete runtime-activering

```bash
sudo php "/srv/brebo/office-test/releases/${DEAL_RELEASE_SHA}/deployment/vps/deal-intake-migrate.php" --enable "$DEAL_RELEASE_SHA" CONFIRM-OFFICE-TEST-DEAL-INTAKE-ENABLE
```

Dit zet alleen `OFFICE_CRM_DEAL_INTAKE_SCHEMA_VERIFIED=enabled` in de bestaande test-FPM-pool, controleert de configuratie en herlaadt PHP-FPM. Bij een configuratie- of reloadfout wordt de oude poolinhoud teruggezet. Dit raakt noch productie, noch andere featureflags.

## Ingelogde test met fictieve gegevens

Controleer in CompanyControl Office-test bij een toegankelijke, open Deal: bestaande Lead-gegevens lezen; materialen/hoeveelheden/planning aanvullen; bewaren en na opnieuw openen teruglezen; revisie en auditreden vastleggen; opnieuw aanpassen en historische versies bewaren. Herhaal voor een rechtstreeks aangemaakte Deal zonder Lead. Controleer een verouderde revisie, onbekend veld, onbevoegd account en gesloten Deal (geen schrijfrecht). Oude Lead-waarden mogen niet worden overschreven.

Markeer de deelfunctie pas `gereed` wanneer deze ingelogde proef geslaagd is. Leg de actieve SHA, databaseverificatie, back-upcontrole, flagactivering en acceptatiebewijs vast in `docs/OFFICE_DEVELOPMENT_STATUS.md`. Geen productieactivatie op basis van deze ontwikkelroute.
