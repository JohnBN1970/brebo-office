# FTD-projectoverdracht — Office-test

Vervolg op #2457 / FTD #82 / Office #2459. Geen tweede projectregister: de
native projectledger blijft eigenaar. De linktabel bevat uitsluitend herkomst,
doelproject en eenmalige beoordeelde koppeling; geen financiële gegevens.

## Voorbereiding (bevoegde beheerder)

1. Maak de read-only FTD-projectexport volgens de gereviewde FTD-handleiding.
   Gebruik een vaste broninstantie. Plaats de export via een geautoriseerd
   privékanaal buiten webroot en releaseboom, als ftd-projects.json. Bestand
   niet wereldleesbaar, wel leesbaar voor de test-PHP-pool. Geen klantdata in Git.
2. Alleen na afzonderlijke test-DB-preflight en expliciet akkoord: registreer
   office-ftd-project-links.sql via de bestaande migratieledger. De gedeelde
   Office-test-installer gebruikt OFFICE_TEST_FTD_PROJECT_MAPPING_SCHEMA_INSTALL.
   De VPS-deployer draait deze installer niet; laat de bevoegde bestaande
   test-DB-uitvoeringsroute de gereviewde functie officeTestMigrateFtdProjectLinks
   uitvoeren. Geen nieuwe workflow, geen productieschema, geen automatische grants.
3. Pas na bewezen schema: configureer OFFICE_TEST_FTD_SOURCE_INSTANCE,
   OFFICE_TEST_FTD_IMPORT_ROOT, OFFICE_TEST_FTD_IMPORT_CSRF_KEY (server-only),
   OFFICE_TEST_FTD_PROJECT_MAPPING_SCHEMA_VERIFIED=enabled en
   OFFICE_TEST_FTD_IMPORT_ENABLED=enabled. Native projectflags blijven vereist. De runtime accepteert uitsluitend de twee bestaande geïsoleerde Office-test-databases en geen productie.
4. Open Instellingen → FTD-projectoverdracht. Alleen actieve sitebeheerder;
   doelprojecten blijven beperkt tot bestaande projectlidmaatschappen.
   Koppel expliciet met beheerrecht en reden; nieuwe projecten vereisen
   projects/create en komen uitsluitend in voorbereiding. De deterministische
   FTD-projectcode wordt alleen opgeslagen wanneer het canonieke schema een codekolom heeft; anders toont de werkplek de bestaande Office-ID. Dit is geen G-/opdrachtnummer en creëert geen geaccepteerde Deal.
   Klantreferentie is zichtbaar maar geen automatische CRM-koppeling.
   Historische en hergebruikte bron-ID's worden niet automatisch aangemaakt.
   Een bestaande koppeling kan niet via deze functie worden omgezet.
5. Herhaal de bronimport: dezelfde broninstantie/ID/generatie en doelproject
   geven geen dubbel project. Verifieer aantallen, rollen, herhaling, verborgen
   projecten, oude en nieuwe bron-ID's, archiefstatus en test-HTTP.
   Daarna pas de medewerkersmapping en FTD-urenuitwisseling aansluiten.

Deze versie heeft geen live FTD-connectie en exporteert of boekt geen uren.
