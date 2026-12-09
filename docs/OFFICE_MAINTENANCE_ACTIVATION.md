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

## Benodigde activering

Een reeds bevoegde beheerder voert de gerichte onderhoudsmigratie uit voor de gecontroleerde Office-test-release. De bijbehorende CLI-bron is `office-independent/deployment/vps/maintenance-migrate.php`. Controleer vóór toepassing:

1. De doelrelease is de gereviewde commit in `/srv/brebo/office-test/releases/`; de actieve release en bronmarkering stemmen overeen.
2. De bestaande databaseconfiguratie wijst uitsluitend naar de lokale `brebo_office_test`-database.
3. Een actuele, gecontroleerde back-up van de testdatabase is beschikbaar.
4. De migratieplanning vermeldt uitsluitend de drie bovenstaande tabellen en de bestaande migratieregistratie. Een onverwachte tabeldefinitie of afwijkende checksum blokkeert toepassing.
5. Toepassing gebruikt uitsluitend de bestaande bevoegde toegang. Productie, website, accountrechten en bestaande bedrijfsdata vallen buiten deze activering.

Vul `MJOP_RELEASE_SHA` met de volledige, beoordeelde en actief uitgerolde commit-SHA. Gebruik vervolgens het vaste releasepad voor de planning:

```bash
sudo php "/srv/brebo/office-test/releases/${MJOP_RELEASE_SHA}/deployment/vps/maintenance-migrate.php" --plan "$MJOP_RELEASE_SHA"
```

Na controle van die planning en de bestaande back-up wordt dezelfde bron toegepast:

```bash
sudo php "/srv/brebo/office-test/releases/${MJOP_RELEASE_SHA}/deployment/vps/maintenance-migrate.php" --apply "$MJOP_RELEASE_SHA" CONFIRM-OFFICE-TEST-MAINTENANCE
```

De CLI weigert een andere actieve release dan de opgegeven SHA. Deze commando’s gebruiken de al bestaande beheerderstoegang; zij geven `brebo-deploy` geen nieuwe rechten. Gebruik geen bewegende branchnaam als bewijs van de beoordeelde bron. Een bronuitrol mag bij ontbrekende bevoegdheid wel als bronuitrol worden vastgelegd, maar niet als functionele vrijgave.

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
