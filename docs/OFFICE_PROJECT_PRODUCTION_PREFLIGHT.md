# Projecten + OnSite — eerste productievrijgave (#2612)

## Geactualiseerde stand 17 december 2026

- Operatorbewijs in #2612: afzonderlijk fundament onder `/srv/brebo/office`,
  eigen lege productiedatabase `brebo_office_prod` en beperkte DB-identiteit,
  dedicated FPM en loopback-Nginx. De 243 tabellen / 230 foreign keys zijn
  geverifieerd in een tijdelijke schema-validatiedatabase, niet in de echte
  productiedatabase. Geen testrecords gekopieerd. Publieke productie,
  canonieke bedrijfsdata en uiteindelijke migratiebron blijven onbewezen.
- #2488 is gemerged: de oude Drupal-uitrolroute is in bron geblokkeerd.
  De feitelijke workflow-instellingen, historische reruns en oude credentials
  blijven een beheergate. #2485 blijft leidend voor onafhankelijke vrijgave.
- #2620 is gemerged: handmatige directe-opdrachtbevestiging zonder verplicht
  PDF-bewijs is op develop aanwezig. De native productie-Deal-route en
  ingelogde projectoverdracht zijn nog niet geaccepteerd. #2616 blijft de
  afzonderlijke P0-importbatch voor bestaande .calc-bestanden; geen afhankelijkheid
  van de nieuwe volledige calculatiewerkbank.
- #2617 is de leidende productiebatch; #2614 is opgenomen als
  broninventaris-component met behoud van de oorspronkelijke scriptblob,
  synthetische tests en commitgeschiedenis. De eerdere rode #2614-run stopte
  in containerinitialisatie door Docker Hub-authenticatie (429); de
  bronpoort van die head was groen. Geen test of beveiliging overgeslagen.
- Runtime-head `617b0c23273ae7e55dcd65d5e9f3574bdb88a7ae` controleert
  de exacte canonical release directory plus SHA-marker, weigert geërfde
  sandboxinstellingen en verkeerde DB-identiteiten en beperkt projectroutes
  voorlopig tot GET. De [runtimecontract- en recovery-fixturetests](https://github.com/JohnBN1970/brebo-office/actions/runs/50039937533/job/154259189258)
  zijn op die head geslaagd. Dit is geen ingelogde productie-acceptatie;
  gecombineerde CI en actuele develop-integratie blijven vereist.

**Beoogde eerste operationele vrijgave:** echte projecten kunnen aanmaken vanuit
een bevestigde opdracht en de bestaande .calc-keten; projectplanning,
werkpakketten, dossier en OnSite gecontroleerd per geaccepteerde functie
vrijgeven. Het tijdelijke GET-only routercontract is alleen een beveiligde
voorbereidingsstap en geen volledige livegang. De productieflags blijven uit.

## Eerst de werkelijke databron, niet een tweede projectadministratie

16 december 2026: operator zag op de VPS alleen de native Office-test-vhost en
`/srv/brebo/office-test/current`. Actieve release
`20cd4616336dd0555f1afb542d896ad10454f883`
([VPS SHA-match](https://github.com/JohnBN1970/brebo-office/actions/runs/49887761521/job/153742166733)).
Live `office.brebobv.nl` geeft op root, /office en /office-test bootstrap 404.
De legacy sboffice-bootstrap geeft 401, maar heeft een ander identiteit-/presencecontract.
Dit is historisch meetbewijs; het afzonderlijke preproductiefundament is later voorbereid zoals hierboven beschreven. De publieke live-docroot en canonieke bron van de bedrijfsgegevens zijn nog niet vastgesteld.

De eerste scope is Projecten, externe .calc-import/revisies en de afhankelijke OnSite-keten. De bestaande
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
- Hergebruik het reeds voorbereide afzonderlijke productiefundament en de native
  router/controllers in #2617. Verifieer exacte release, aparte FPM-identiteit,
  DB/schema, opslag en sessies; voer ingelogde ACL-, route- en schrijfproeven uit
  met de geaccepteerde bron. Geen tweede installatie optuigen, geen testguards
  opheffen, geen proxy naar test. Niet-geaccepteerde writes/transporten uit.
- Geaccepteerde immutable release, herstelgeteste backup, gecontroleerde
  migratie/rollback, onafhankelijke productiegoedkeuring, lokale pre-cutover
  tests en echte pilot. Pas daarna DNS-omschakeling indien nodig, OnSite signing
  en distributie volgens #2609.

Dit hulpmiddel is geen runtime, migratie of releaseautoriteit.

### Aanvullende vrijgavevoorwaarde: wachtrij wachtwoordherstel

Deze bronversie laat de publieke aanvraag uitsluitend een begrensd, kortlevend verzoek met genormaliseerde adresdigest plaatsen. Er vindt geen accountlookup, tokenuitgifte of transport plaats in de HTTP-aanvraag. De afzonderlijke workerbron claimt een verzoek eenmalig, controleert actuele geverifieerde ontvanger en gebruikt uitsluitend een apart bevoegde afleveradapter. Afhandeling is at-most-once; na uitval mag een gebruiker na throttling opnieuw aanvragen. Verlopen verzoeken worden weggegooid. Er is geen operationele runner, timer, schema-installatie of geconfigureerde afleveradapter in deze bronbatch. De nieuwe aanvraagroute en aanmeldlink blijven fail-closed tot `OFFICE_PRODUCTION_RECOVERY_QUEUE_VERIFIED` door de afzonderlijke beschermde runtimeacceptatie aantoonbaar is vastgesteld, naast alle bestaande productiegrenzen. Deze bron-/fictieve fixtureproef vervangt geen echte runtime-, queue-, privacy-, backup/restore- of verzendacceptatie.
