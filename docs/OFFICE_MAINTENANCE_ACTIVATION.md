# Meerjarenonderhoud — Office-test-activering

## Reikwijdte en vrijgave

De werkbank staat onder `/office-test/onderhoud`, met een gebouwselectie via `building_id`. Het bestaande gebouwregister, de bestaande projectsamenstellingen en Office-sessies bepalen de toegang. Een projectbeheerder mag het gekoppelde gebouw bewerken; een projectlezer mag het dossier en de rapporten lezen. Een bestaande gebouwregistertoewijzing geeft alleen schrijfrechten wanneer het actieve account ook CRM-bewerkrechten heeft.

De nieuwe opslag bestaat uitsluitend uit:

- `office_maintenance_dossiers`: actuele gebouwregistratie en revisie;
- `office_maintenance_revisions`: wijzigingshistorie;
- `office_maintenance_reports`: vaste rapportmomentopnamen met integriteitshash.

De migratie is additief. Bestaande gebouwen, projectkoppelingen, inspecties en bedrijfsgegevens worden niet herschreven. HTTP-verzoeken installeren geen tabellen. Ontbrekende opslag levert een gecontroleerde melding op; een bereikbaar menu betekent dus nog geen geactiveerde module.

## Bestaande centrale route

`office-test-all-modules-auto.yml` voert de PHP-modulecontroles en `scripts/ci/test_office_maintenance_http.py` uit. De HTTP-proef start een tijdelijke lokale PHP-server met een wegwerpdatabase en fictieve accounts. Gewone Office-sessievalidatie, gebouwrechten, CSRF en revisiecontrole blijven actief. De proef controleert registratie, scenariofinanciën, rapportuitgifte, HTML, PDF en onveranderlijke rapportrevisies.

Deze proef is **geen ingelogde acceptatie op de VPS**. De centrale VPS-uitrol vermeldt daarom afzonderlijk dat schema en ingelogde acceptatie niet door de bronuitrol zijn geverifieerd. De extra CSS-controle bevestigt alleen dat de onderhoudsstijl beschikbaar is.

De shared-hostingfallback roept de onderhoudsmigratie aan vanuit de bestaande `office_test_migrate.php`. Die runner behoudt zijn eigen omgevings- en databasegrenzen. Deze shared-hostingrunner mag niet zonder meer naar de VPS-database worden omgeleid.

Foto’s gebruiken de al bestaande private Office-documentopslag via `OFFICE_DOCUMENT_STORAGE_ROOT`. Controleer een werkelijk toegankelijk gebouwdocument en de bestaande bestandstoegang. RGB-JPEG werkt rechtstreeks; PNG en beeldconversie vereisen de bestaande GD-mogelijkheid. De lokale fixtures controleren zowel echte JPEG-inbedding als de expliciete afwijzing wanneer benodigde conversie ontbreekt; zij bewijzen niet welke beeldextensies op de VPS beschikbaar zijn.

## Aangetoonde VPS-beperking

De VPS-deployer draait als `brebo-deploy` en activeert een exacte Git-release. De bestaande gerichte migraties gebruiken root-only configuratie in `/etc/brebo/office-test-db.env`. De centrale VPS-deployer beschikt niet over een algemene bevoegde migratierunner.

De bestaande read-only controles van 8 december 2026 leveren concreet bewijs:

- [Helperaudit 48103794447](https://github.com/JohnBN1970/brebo-office/actions/runs/48103794447), job `147609898006`: de drie gecontroleerde Engineering-migratiehelpers ontbreken.
- [Provisioningcontrole 48110123590](https://github.com/JohnBN1970/brebo-office/actions/runs/48110123590), job `147632532013`: `ENGINEERING_PROVISIONING=BLOCKED_ROOT_BOOTSTRAP_REQUIRED`; de deployidentiteit kan niet zelf root-bevoegdheid verkrijgen.

Dit zijn bestaande bewijzen, geen nieuwe live controle van de MJOP-tabellen. De beschikbaarheid van een latere, gericht toegestane migratieroute moet afzonderlijk worden aangetoond. Er worden voor deze module geen credentials, sudo-grants, alternatieve workflows of database-installatie via een webrequest aangemaakt.

## Benodigde VPS-activering

De migratie is voorbereid voor de **bestaande bevoegde rootbeheerder**. GitHub publiceert de broncode, maar de automatische deploy draait als `brebo-deploy` zonder root- en databaseschrijfrechten. De normale code-uitrol is dus niet gelijk aan het installeren van de drie tabellen.

Gebruik na de geslaagde merge de actuele, op Office-test bevestigde release-SHA. Controleer de door GitHub gereviewde blob en installeer een **root-eigen kopie van het script**. Voer **nooit** PHP uit de door `brebo-deploy` beschrijfbare releasemap rechtstreeks als root uit.

```bash
export MJOP_RELEASE_SHA="VUL_HIER_DE_VOLLEDIGE_ACTIEVE_40_TEKENS_SHA_IN"
SOURCE="/srv/brebo/office-test/releases/${MJOP_RELEASE_SHA}/deployment/vps/maintenance-migrate.php"
EXPECTED_BLOB="472d26e7db4a0328cf313cfc63a3016aa89540e6"
test "$(git hash-object "$SOURCE")" = "$EXPECTED_BLOB" || exit 1
sudo install -o root -g root -m 0700 "$SOURCE" /usr/local/sbin/office-test-maintenance-migrate.php
test "$(sudo git hash-object /usr/local/sbin/office-test-maintenance-migrate.php)" = "$EXPECTED_BLOB" || exit 1
```

Ook `OfficeMaintenanceSchema.php` wordt vanuit de actieve release uitsluitend na controle van de gereviewde Git-blob `c7606a04222b4fc297fedae28672033fc7f04505` als een privé-kopie ingeladen. De root-CLI blokkeert onjuiste databases, scripts, hashes, ontbrekende back-upmogelijkheid en deels bestaande of afwijkende onderhoudstabellen.

Voer daarna achtereenvolgens uit:

```bash
sudo php /usr/local/sbin/office-test-maintenance-migrate.php --plan "$MJOP_RELEASE_SHA"
sudo php /usr/local/sbin/office-test-maintenance-migrate.php --apply "$MJOP_RELEASE_SHA" CONFIRM-OFFICE-TEST-MAINTENANCE
sudo php /usr/local/sbin/office-test-maintenance-migrate.php --verify "$MJOP_RELEASE_SHA"
```

De planning wijzigt niets. Bij de installatie wordt **eerst** een privé-back-up van `brebo_office_test` in `/var/backups/brebo-office-test` aangemaakt en de gzip-integriteit gecontroleerd; herstel is daarmee nog niet beproefd. Alleen daarna mag de bestaande migratiecode exact drie additieve tabellen en zo nodig de migratieledger aanleggen. Controleer na uitvoering expliciet `MJOP_SCHEMA=VERIFIED`, de aanwezige externe sleutels en de checksumregistratie. Na een gedeeltelijke MySQL-DDL-installatie niet blind herhalen: de CLI blokkeert dit voor handmatige inspectie.

De MJOP-controller gebruikt geen extra MJOP-featureflag. Hij vereist wél de bestaande Office-test-sessie, het autorisatiemodel voor gebouwen en de reeds geverifieerde native-projectconfiguratie. **Schakel die projectflags niet automatisch in** om een ontbrekende schema-/rechtegrens te passeren. Zowel broncode als database-installatie blijven uitsluitend op Office-test; productie en website worden niet gewijzigd.

### Volledige rapportketen — aanvullende VPS-schema-activering

De functionele keten #2433–#2446 is gemerged. Uitgifte en verzending blijven gesloten totdat de bevoegde schema-installatie en testvrijgave zijn uitgevoerd. De bestaande root-CLI is uitgebreid; geen tweede migratierunner of extra automatische deploymentworkflow. Gebruik pas de hierboven beschreven installatie van de gereviewde helper zodra ook deze activeringsbatch is gemerged en de actieve VPS-release is bevestigd. De hash hierboven hoort bij de nieuwe helper, niet bij een oudere release.

1. Voer eerst `--plan` en `--verify` voor het bestaande onderhoudsschema uit. Als de drie oorspronkelijke tabellen aantoonbaar nog ontbreken, gebruik uitsluitend de reeds beschreven `--apply`-route met back-up. De rapportketen weigert een onbevestigd of afwijkend onderhoudsschema.
2. De bestaande private documentopslag en het centrale documentregister, rapportgoedkeurings-, nummerings-, uitgifte- en outbound-mailschema moeten vooraf aanwezig zijn. Een ontbrekende tabel, afwijkende sleutel, checksum of contextconstraint is een blokkade, geen opdracht om ongetoetste SQL te importeren. De helper maakt geen accounts, grants, centrale basistabellen of mailboxen aan.
3. Controleer het plan en voer alleen bij een passend plan de aanvullende migraties uit als bevoegde beheerder:

```bash
sudo php /usr/local/sbin/office-test-maintenance-migrate.php --plan-report-chain "$MJOP_RELEASE_SHA"
```

Verwacht `MJOP_PLAN_ONLY=YES NO_WRITES=YES` en drie afzonderlijke `MJOP_REPORT_MIGRATION=... STATE=PENDING` of `VERIFIED` regels. Het plan is een read-only preflight; iedere geregistreerde migratie controleert vervolgens zijn eigen exacte structuur, checksum en lock vóór DDL.

```bash
sudo php /usr/local/sbin/office-test-maintenance-migrate.php --apply-report-chain "$MJOP_RELEASE_SHA" CONFIRM-OFFICE-TEST-REPORT-CHAIN && \
sudo php /usr/local/sbin/office-test-maintenance-migrate.php --verify-report-chain "$MJOP_RELEASE_SHA"
```

De drie bestaande, hash-gepinde migratieklassen worden in een exclusieve root-private directory gekopieerd voordat PHP-dependencies worden geladen. `--apply-report-chain` vereist een geverifieerd onderhoudsschema en actieve testrelease, gebruikt een exclusieve activatielock en hergebruikt de private gzip-gecontroleerde back-up vóór de eerste DDL. Uitvoering: `report-building-context-20261212-v1` → `report-building-issuance-20261212-v1` → `mail-building-report-evidence-20261212-v1`. Dit zijn uitsluitend de bestaande geregistreerde additieve migraties. Bij tussentijdse mislukking: stop, bewaar de back-up, inspecteer de exacte schema- en ledgerstatus; geen blinde herhaling, geen destructieve rollback of wijziging van flags. `MJOP_REPORT_CHAIN_SCHEMA=VERIFIED` is het vereiste eindbewijs. Een geslaagde gzip-controle is geen beproefde restore.

### Testvrijgave en acceptatie van de rapportketen

De CLI wijzigt geen FPM-configuratie. Controleer bestaande private opslag, documentrechten, actieve testpool, onafhankelijke gebruikers en werkende centrale rapport-/maildiensten. Zet uitsluitend de benodigde flags in de geïsoleerde Office-test-pool aan via de bestaande bevoegde FPM-beheerroute, na backup en syntaxcontrole. Een expliciete disabled blijft leidend; geen algemene bypass. Controleer de centrale prerequisites afzonderlijk:

- Archief: `OFFICE_TEST_MJOP_PDF_ARCHIVE_ENABLED=enabled`.
- Goedkeuring: `OFFICE_TEST_REPORT_APPROVAL_ENABLED`, `OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED`, `OFFICE_TEST_BUILDING_REPORT_APPROVAL_ENABLED`, `OFFICE_TEST_BUILDING_REPORT_APPROVAL_SCHEMA_VERIFIED` op `enabled` na verificatie.
- Uitgifte: `OFFICE_TEST_REPORT_ISSUANCE_ENABLED`, `OFFICE_TEST_REPORT_ISSUANCE_SCHEMA_VERIFIED`, `OFFICE_TEST_BUILDING_REPORT_ISSUANCE_ENABLED`, `OFFICE_TEST_BUILDING_REPORT_ISSUANCE_SCHEMA_VERIFIED` op `enabled` na verificatie.
- Verzending: `OFFICE_TEST_BUILDING_REPORT_MAIL_ENABLED`, `OFFICE_TEST_BUILDING_REPORT_MAIL_SCHEMA_VERIFIED` op `enabled` uitsluitend na verificatie en bestaande, expliciet vrijgegeven `OFFICE_MAIL_OUTBOUND_ENABLED`. Activeer geen externe transporten of nieuwe mailboxen automatisch. Werkelijke mailverzending vereist afzonderlijke expliciete toestemming en gecontroleerde testontvanger.

Gebruik fictief gebouw/dossier en twee onafhankelijke testoperators. Leg rapport vast, controleer exacte PDF-hash en exclusieve gebouwcontext, dien in met bevoegde opsteller, controleer geweigerde zelfgoedkeuring, laat tweede operator goedkeuren, geef definitief uit met bestaande R-nummerreeks; controleer identieke document-ID en PDF-bytes bij herhaalde uitgifte. Verouderde bron, onjuiste hash en onbevoegde gebruiker moeten blokkeren. Voor verzending: controleer formulier, mailboxrechten en expliciete ontvangerbevestiging zonder echte mail; de bestaande disposable CI-fixture bewijst de gesimuleerde transportacceptatie, unknown-status en dubbele-verzendblokkade. Een echte mailacceptatie en ontvangst zijn afzonderlijke bewijzen. Controleer ook een bestaande projectrapportage zodat de uitbreidingen die keten niet verstoren. Leg release-SHA, alle drie migratie-ID's, testflagstatus en ingelogde acceptatie vast in de centrale ontwikkelstatus.

### Huidige bevoegdheidsgrens

Via de GitHub-koppeling kan het gereviewde script worden gemaakt, getest, gemerged en naar de VPS-releasemap uitgerold. De geconfigureerde `brebo-deploy`-identiteit kan echter geen root-only migratie of databaseback-up uitvoeren. Zonder reeds bevoegde serveractie zijn de MJOP-tabellen op `brebo_office_test` **niet aangetoond of geactiveerd**. De ingelogde acceptatie hieronder blijft de voorwaarde om het onderdeel `gereed` te noemen.

## Ingelogde acceptatie na migratie

Voer op Office-test met fictieve gegevens de volgende samenhangende proef uit:

1. Open een bestaand toegestane gebouw en maak een onderhoudsdossier; controleer dat andere gebouwen afgeschermd blijven.
2. Registreer een bouwdeel, inspecteur, inspectiedatum, bronverwijzing en handmatig bevestigde conditie. Registreer een gebrek met ernst, intensiteit, omvang en risico.
3. Koppel een herstelmaatregel en verdeelsleutel; controleer basisraming, btw, planjaar en financiële aannames. Voeg een planfactor en maatregelfactor toe; bevestig bijvoorbeeld €10.000 ×1,15 ×1,10 = €12.650 vóór indexering en btw. Controleer toepassingsniveau, uitgeschakelde factoren, scenariofactor en bronopbouw in HTML/PDF/CSV. De gekozen presentatieafronding (€1/100/1.000) wijzigt de onderliggende bedragen niet; de benodigde minimumstorting wordt naar boven afgerond. Een uitgegeven rapport behoudt ook de oorspronkelijke factoren.
4. Vergelijk scenario’s en verifieer dat een uiterste hersteltermijn niet door budgetspreiding wordt overschreden.
   Controleer de doorlopende MJOP-jaarmatrix: één regel per maatregel, herhalingen in de juiste jaarkolommen, lege jaren aanwezig, sluitende jaartotalen en bij lange perioden leesbare aansluitende PDF-jaarblokken. Controleer dezelfde aansluiting in een kostendragerrapport en in de portefeuille, inclusief onbekende jaren.
   Kies daarnaast een eigen vanaf-/totperiode en de snelkeuzes 5/10/15/20/30/60. Bevestig dat de opgeslagen horizon en scenario-uitvoeringsjaren niet veranderen, dat de geselecteerde jaren terugkomen in HTML/PDF en dat een uitgegeven rapport zijn gekozen periode bewaart. Onbekende portefeuillejaren moeten ook in grafieken herkenbaar blijven.
5. Controleer het jaarfonds en een vroeg kostenpiekjaar. Gemiddelde jaarkosten mogen niet worden voorgesteld als vanzelf voldoende storting.
6. Koppel een echte fictieve-testfoto uit het gebouwendossier aan een gebrek met bijschrift. Leg een rapport vast, open HTML en PDF als lezer, wijzig daarna het dossier en het oorspronkelijke fotodocument en controleer dat het uitgegeven rapport inclusief beeld gelijk blijft. Een onleesbare gekoppelde foto moet nieuwe uitgifte blokkeren zonder gedeeltelijke rapportopslag.
7. Controleer afwijzing van onbevoegd schrijven, een verouderde revisie en een ongeldig CSRF-token.

Leg de actieve release-SHA, het migratieresultaat en deze acceptatie vast in `OFFICE_DEVELOPMENT_STATUS.md`. Pas daarna kan de module als functioneel geactiveerd worden aangemerkt.

## Normafbakening

De registratie bewaart normeditie, bevindingen en de door de inspecteur bevestigde conditie. De software levert geen ingebouwde gelicentieerde NEN-gebrekencatalogus of officiële automatische scorematrix mee. Een conditieverdeling is geen zelf berekend gemiddeld NEN-conditiecijfer. Planning, scenario’s, kostenverdeling en kapitalisatie volgen de expliciete CompanyControl-uitgangspunten. Een rapportvastlegging is geen NEN-certificaat.

Voor het meeleveren van normcontent of een officiële rekenmodule zijn de toepasselijke gebruiksrechten, de bronversie en inhoudelijke validatie afzonderlijk nodig. Zie de [NEN-uitleg bij deel 2:2025](https://www.nen.nl/nieuws/actueel/nen-2767-2-herzien-bijgewerkte-gebrekenlijsten-voor-betrouwbare-conditiemeting-/) en de [NEN-voorwaarden voor softwaregebruik](https://www.nen.nl/nen-naam-logo-auteursrecht).
