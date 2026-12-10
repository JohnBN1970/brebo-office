# CompanyControl Calc — bevoegde activering op Office-test

**Scope:** uitsluitend de VPS-testdatabase `brebo_office_test` en de geïsoleerde PHP-FPM-pool `brebo-office-test`. Geen productie, echte facturen of mailverzending.

Dit is een **operatorhandeling**, geen automatische deploy, sudo-uitbreiding of tweede pipeline. De normale GitHub-deploygebruiker heeft geen recht om deze migraties of de poolconfiguratie uit te voeren. Gebruik uitsluitend de bestaande, expliciet bevoegde VPS-beheerroute.

## Vóór uitvoering

1. Controleer de actuele `develop`-release en de actieve exacte SHA op Office-test; stop bij een niet-overeenkomende of half uitgerolde release.
2. De beheerder controleert afzonderlijk de actuele schema-/FPM-preflight: `deployment/vps/crm-calc-schema-preflight.php --plan-workbench` en `--plan-ai-proposals`. Deze bestaande preflight is **read-only**, eist root en mag niets migreren.
3. Maak een **nieuwe volledige back-up** van alleen `brebo_office_test`, bewaar deze root-only als `/root/brebo-backups/brebo_office_test_<unieke-tijd>.sql.gz`, controleer de SHA-256 en de gzip-integriteit, én bevestig dat terugzetten in een geïsoleerde testdatabase werkt. Een oude dump of alleen een groene gzip-controle is onvoldoende. Houd het herstelplan beschikbaar; MariaDB-DDL heeft impliciete commits.
4. Controleer het migratieplan met een DBA en verifieer de bestaande lokale MariaDB-root-socketauthenticatie. Geef het applicatiedatabaseaccount geen DDL-rechten. Een gedeeltelijk bestaand of afwijkend AI-voorstelregister wordt **niet** automatisch gerepareerd; eerst inhoudelijk reconciliëren. Voor een ontbrekend/afwijkend migratieregister wordt niet doorgestart.
5. Activeer niets als andere deployment of databaseonderhoudsactie loopt. Schakel echte uitgaande mail-/factuur-/betaaltransports voor de latere fictieve praktijkproef uit.

## Vertrouwde operatorcode installeren

De releasecode is eigendom van de deploygebruiker. **Voer die code nooit direct als root uit.** De bevoegde beheerder controleert de exacte bytes van deze twee bestanden tegen de reviewde GitHub-commit die actief is op de VPS:

- `office-independent/deployment/vps/activate-calc-workbench.php`
- `office-independent/deployment/vps/OfficeCalcWorkbenchSchemaPlan.php`

Na onafhankelijke controle: kopieer beide bestanden naar `/root/companycontrol-calc-activation/` met root als eigenaar, directorymode `0700` en beide bestanden mode `0600`. Verifieer na het kopiëren de SHA-256 opnieuw tegen de gecontroleerde commit. Maak van deze beheeractie geen GitHub-workflow en publiceer nooit configuratie, DB-back-ups of credentials.

## Gescheiden, expliciete stappen

Onderstaande opdrachten worden **uitsluitend door de bevoegde VPS-beheerder** uitgevoerd:

```bash
sudo /usr/bin/php /root/companycontrol-calc-activation/activate-calc-workbench.php --plan
```

Deze opdracht is read-only. Bij `BLOCKED`, ontbrekende DBA-socket, onbekende tabel, schema-afwijking, gewijzigde broncheckum of vreemde pool: **stoppen**; niet handmatig omzeilen.

Na geslaagde preflight, gecontroleerde back-up en expliciete DBA-vrijgave:

```bash
sudo /usr/bin/php /root/companycontrol-calc-activation/activate-calc-workbench.php \
  --apply-schema --approved-office-test "$BACKUP_PATH" "$BACKUP_SHA256"
```

De applicatie accepteert alleen een recente root-only dump van de genoemde testdatabase, controleert SHA-256 en gzip, gebruikt de reeds bestaande lokale MariaDB-root-socketauthenticatie (zonder extra rechten voor het applicatieaccount) en voert alléén de drie reeds geregistreerde, byte-gepinde additieve Calc-migraties uit: commercial, structure en AI proposals. Hetzelfde migratieregister en dezelfde hashes als in de bestaande installer blijven leidend. De featureflags blijven **ongewijzigd**.

Controleer opnieuw:

```bash
sudo /usr/bin/php /root/companycontrol-calc-activation/activate-calc-workbench.php --plan
```

Alle drie de schema's moeten `READY` melden. Pas daarna:

```bash
sudo /usr/bin/php /root/companycontrol-calc-activation/activate-calc-workbench.php \
  --enable-flags --approved-office-test
```

Deze stap zet uitsluitend de vier Calc-schemaflags in de bestaande geïsoleerde pool. De originele poolconfiguratie krijgt een privéback-up; FPM-validatie of herladen bij fout herstelt de oude configuratie. De database krijgt **geen destructieve downmigratie**. Als een SQL-stap onderweg faalt, mag niet blind opnieuw worden gestart: inspecteer de gedeeltelijk toegepaste DDL en gebruik het gecontroleerde herstelplan.

## Verplichte liveacceptatie

Controleer vervolgens de actieve release en vier featureflags, en doorloop met fictieve gebruikers op de echte Office-test-site:

Deal → conceptcalculatie → gebouw/woning/recept/prijs/normuren → revisie → offerte met O-nummer en PDF → gesimuleerde verzending → exacte acceptatie → project → onveranderlijke werkbegroting.

Bevestig afzonderlijk rechten/CSRF, gewijzigde prijsbronnen, AI-voorstel pas na menselijke beoordeling, documentmeetstaten met bron en geen dubbele aantallen, en falen bij verouderde revisie. Geen daadwerkelijke betaling, productie-uitrol of externe verzending.

**Vrijgavecriterium:** pas na aangetoonde ingelogde schrijvende Office-test-acceptatie én bijgewerkte centrale ontwikkelstatus is de calculatiemodule gereed. Een groene CI, schema-`READY`, geactiveerde flags of een werkende login alleen is onvoldoende.

Tracking: [issue #2338](https://github.com/JohnBN1970/brebo-office/issues/2338).
