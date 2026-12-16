# BREBO Office - integratiecontract calculatieketen (batch 1)

Status: implementatiecontract; **geen bewijs van werkende runtime**. Branch: `feature/calculation-end-to-end-integration-20261209`.

## Bestaande systemen hergebruiken
- Office is eigenaar van project, gebouw, zone, bouwdeel, documenten, document-ID, herkomst en review.
- Materiaalcatalogus blijft de bestaande canonieke SALES-artikelbron. Hergebruik `/office-test/materialen`, `MaterialDocumentSource`, `MaterialCatalogPublisher` en bestaande rechten.
- Calculatie blijft de bestaande werkbank en revisieketen. Geen parallelle tabellen of alternatieve importmotor.
- Documenten uit gebouw-/projectdossier worden gerefereerd via Office-document-ID, niet gekopieerd.
- Bestaande calculatie-/receptversies en geaccepteerde offertes blijven ongewijzigd.

## Implementatie in vier aaneengesloten batches
1. **Gebouw naar take-off:** selecteer bestaand gebouw en bestaande document-ID's; maak controleerbare feiten voor kozijnpositie, aantal, breedte, hoogte, oppervlakte en omtrek; bronverwijzing met document-ID, pagina/fragment, revisie en reviewstatus. Geen automatische acceptatie van AI-herkenning. Bij meerdere gebouwen is gebouw-ID verplicht.
2. **Leverancier naar kostenbron:** vanuit bestaand leveranciersformulier import-/prijslijstscherm openen met leveranciercontext. Algemene lijst publiceert alleen na review naar bestaande catalogus; projectofferte bewaart project-/deal-/calculatiecontext en prijssnapshot en wijzigt catalogusprijzen nooit automatisch. Ondersteunde formaten volgens bestaande extractor; onbekende waarden blokkeren stilzwijgende publicatie.
3. **Take-off en prijsbron naar recept:** hoofdgroep -> paragraaf -> bouwdeel -> gemengde losse regels/recepten; receptregels parametrisch afleiden van aantallen, m2, strekkende meters en verlies. Materiaalverbruik, verpakkingsafronding, inkoophoeveelheid, prijsbasis en retour/voorraad onderscheiden. Per rol inkoop-uurtarief, uren uit norm, optionele opslag op inkoopprijs. Staartkosten apart en zonder dubbele marge.
4. **Acceptatie en werkbank:** uitklapregel toont bewerkbare subregels, formules, bron, norm, prijs en herberekening; opslaan met rechten, optimistic lock en revisie; test met 16 kozijnen, stelkozijnen, compriband, PUR, schroeven per doos, montageuren en leveranciersprijs. Verifieer calculatie -> offerte -> vergrendelde werkbegroting.

## Minimale acceptatieproeven
- Wijzig aantal van 16 naar 17: alle afhankelijke hoeveelheden en uren herberekenen, handmatige overrides behouden waar expliciet vastgelegd.
- Materiaal met verpakkingsgrootte: benodigde hoeveelheid versus hele te bestellen verpakkingen afzonderlijk zichtbaar; geen onbedoelde dubbeltelling.
- Tarief monteur: inkoopprijs x uren, opslag apart; historische geaccepteerde calculatie blijft exact gelijk na tariefwijziging.
- Jongeneel: bestaande import en prijsversies uitlezen; **geen aanname dat de data op de testdatabase aanwezig is**.
- Projectofferte: gekozen prijs alleen voor betreffende calculatie; vergelijk met algemene prijslijst; herkomst en geldigheid zichtbaar.
- Tekening van gebouw A mag niet onbedoeld hoeveelheden in gebouw B wijzigen.
- PDF/scan zonder extractor of met twijfelachtige herkenning: fout/review, nooit automatisch als waarheid verwerken.
- Gebruiker zonder import-/wijzigrecht kan geen catalogus of calculatie muteren.
- CI, runtime en databasepreflight afzonderlijk rapporteren. Geen merge, geen productie, geen databaseactivatie zonder expliciete vrijgave.

## Volgorde van verificatie
Eerst repository-inventarisatie van bestaande services en routes; dan gerichte implementatie met unit- en contracttests; vervolgens geïsoleerde integratietest; pas daarna Office-test uitrol met expliciete autorisatie. Markeer elke stap als code gereed, tests groen, of runtime bevestigd. 
