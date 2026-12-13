# Zakelijke mailarchieven en SALES-cataloguscontrole

Refs #2482, #2472, #2476. Eerste praktijkbron: 13 december 2026, 3.125 artikel-, prijs- en GTIN-elementen in 7.343.489 bytes XML uit een oorspronkelijke ZIP. Dit zijn elementtellingen; geen bewijs van geldige, unieke en publiceerbare prijzen.

## Beschikbare broncontrole (in ontwikkeling)
- Resources > Materialen en prijzen > Ontvangen prijslijsten. Alleen gereconcilieerde native Office-test, actieve materialen-read/import en expliciete read-toegang tot een actieve functionele mailbox. Privémail is uitgesloten.
- De maximaal vijftig recente passende XML-, ZIP- en gzip-bijlagen verwijzen naar bestaande immutable private originelen. Geen nieuwe documenten of dubbele binaries. De oorspronkelijke bijlagegrootte en SHA-256 worden opnieuw gecontroleerd bij iedere selectie en pagina.
- Herbruikbare OfficeCompressedSource ondersteunt ZIP (store/deflate) en enkelvoudige gzip; maximaal 20 MB origineel én uitgepakt totaal, 1.000 ZIP-onderdelen. Geen uitpakken naar bestandsnamen, geen padtraversal, links, speciale bestanden, versleuteling, geneste decompressie of automatische uitvoering. Meerdere bestanden vereisen expliciete selectie; alleen het geselecteerde bestand krijgt volledige CRC-/hashcontrole. Gzip controleert stream-einde, CRC en weigert extra leden.
- Voor SALES-XML: XMLReader met netwerk, DTD en entiteiten uitgeschakeld; DTD/entiteiten ook expliciet afgewezen. Maximaal 10.000 artikelregels, 20.000 prijsregels, 50 regels per pagina. Bronvelden blijven letterlijk, nooit genormaliseerd of als bedrag geautoriseerd; de originele bijlage is het volledige bewijs. Bronveldenweergave begrensd per regel.
- Broncontrole is read-only. Geen publicatieactie, geen impliciete leverancierkoppeling, geen artikelen, prijzen, voorraad, facturen of dossiers wijzigen.

## Volgende functionele stap
Verifieer de echte bronidentiteit en prijs-/eenheidssemantiek (inclusief GTIN, minimumorder, staffels, geldig vanaf/tot en bronrevisie). Gebruik de bestaande canonieke tabellen en de bestaande menselijke review. Publiceer nooit via generieke veldmapping als SALES-specifieke informatie verloren gaat. Vergelijk met de vorige goedgekeurde versie; afwezigheid in een deelcatalogus is geen bewijs van vervallen. Bewaar alle prijsversies en vergrendelde calculaties. Geen automatische publicatie. Andere archiefformaten en hergebruik in overige Office-modules vragen eigen adapters en tests.

## Acceptatie
Bestaande materiaalworkflow met fictieve 3.125 regels, ZIP/gzip/meerbestand/limieten, malformed XML/DTD, native MariaDB en werkelijke localhost HTTP, afgeschermde mailboxen en rechten, geen schrijfacties. Na integratie echte Office-test-broncontrole van de ontvangen ZIP, zonder prijs- of voorraadmutaties. Geen aparte pipeline of productie.
