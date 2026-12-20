# Projecten + OnSite — eerste productievrijgave (#2612)

## Eerst de werkelijke databron, niet een tweede projectadministratie

16 december 2026: operator zag op de VPS alleen de native Office-test-vhost en
`/srv/brebo/office-test/current`. Actieve release
`20cd4616336dd0555f1afb542d896ad10454f883`
([VPS SHA-match](https://github.com/JohnBN1970/brebo-office/actions/runs/49887761521/job/153742166733)).
Live `office.brebobv.nl` geeft op root, /office en /office-test bootstrap 404.
De legacy sboffice-bootstrap geeft 401, maar heeft een ander identiteit-/presencecontract.
De nieuwe live-docroot en canonieke live-database zijn nog niet vastgesteld.

De eerste scope is Projecten en de afhankelijke OnSite-keten. De bestaande
test-router is hard afgebakend; onder meer WBS, planning, Kickstart, dossierwrites
en werkpakket-/meldingenroutes zijn test-only. Verander niet simpelweg
OfficeMount::isTest(), de Host-header of de database-/schemavlaggen om een
productiescherm te krijgen. #2485 blijft de productie-releasegrens, #2488 de
quarantaine van de legacy deployroute. Geen tweede deploypipeline.

## Lokale broninventaris

Op de VPS kan bevoegd beheer alvast rechtstreeks met de bestaande lokale
socketauthenticatie de relevante schema's inventariseren (geen wachtwoord op
de commandoregel, geen bestanden of mutaties):

```bash
mariadb --no-defaults --protocol=socket --host=localhost --batch --skip-column-names <<'SQL'
SELECT TABLE_SCHEMA, TABLE_NAME
FROM information_schema.TABLES
WHERE TABLE_TYPE='BASE TABLE'
  AND TABLE_NAME IN (
    'office_projects','office_buildings','office_project_buildings',
    'office_operator_accounts','office_project_memberships',
    'office_inzet_people','office_inzet_project_team',
    'office_documents','office_document_originals',
    'office_onsite_device_tokens',
    'office_calc_work_budget_baselines',
    'node_field_data','user__field_brebo_employee_number'
  )
ORDER BY TABLE_SCHEMA,TABLE_NAME;
SQL
```

Herhaal de SELECT in de geautoriseerde databasebeheeromgeving van de bestaande
productiehosting; de VPS kan die andere host niet inventariseren. Een
metadataresultaat of databasenaam is geen bewijs van herkomst of canonicaliteit.
Geen losse recordwaarden, namen van medewerkers, tokens, wachtwoorden,
DSN's of configuratiebestanden naar GitHub/chat.

Na review, CI en beschikbaarheid van het gereviewde hulpmiddel in de exacte
actieve release kan bevoegd beheer een niet-root, gecontroleerde kopie met
een bestaande geautoriseerde lokale socketidentiteit gebruiken. Het script
bevat geen provisioning:

```bash
python3 companycontrol-project-production-inventory.py --self-test
python3 companycontrol-project-production-inventory.py
python3 companycontrol-project-production-inventory.py --schema GOEDGEKEURDE_SCHEMA_NAAM
```

De eerste echte run doet uitsluitend metadata-SELECTs. De tweede echte run
met expliciet gekozen kandidaat leest ook kolommetadata en begrensde
COUNT(*)-totalen uit bekende kerntabellen. Geen individuele records, geen
cross-hostconnecties; leestransacties, time-out, geen reconnect, geen
option files. Gebruik op shared hosting de SELECT in het bestaande beheer.
Bij onvoldoende socketrechten, onbekende namen of schemawijziging stopt het
hulpmiddel. Alleen synthetische fixtures in CI. Een eventueel resultaat
`READ_ONLY_OBSERVATION` is nooit een GO voor productie. Een sandboxnaam
blokkeert promotie; de naam of afwezigheid van een sandboxprefix bewijst
niet of een project echt of fictief is.

## Volgende technische fase

- Bevestig live herkomst en eigenaarschap van projecten, gebouwen, medewerkers,
  ACL, documenten, werkbegrotingen; voor bestaande data in Sandbox is een
  afzonderlijk goedgekeurde selectie met bronreconciliatie nodig, geen dump
  van de hele testdatabase. Behoud de actieve legacy productie tot cutover.
- Verifieer echte productie-docroot, versie, schema, private opslag, capaciteit
  en runtimeconfiguratie; leg één canonieke migratiebron vast.
- Bouw vervolgens de bestaande native router/controllers om naar een expliciete,
  afzonderlijk geconfigureerde productiegrens. Voorkeur aparte /srv/brebo/office,
  FPM-identiteit, DB en opslag, naast de ongewijzigde sandbox; pas bevestigen
  na inventaris. Niet-geaccepteerde writes/transporten uit. Geen proxy naar test.
- Geaccepteerde immutable release, herstelgeteste backup, gecontroleerde
  migratie/rollback, onafhankelijke productiegoedkeuring, lokale pre-cutover
  tests en echte pilot. Pas daarna DNS-omschakeling indien nodig, OnSite signing
  en distributie volgens #2609.

Dit hulpmiddel is geen runtime, migratie of releaseautoriteit.
