# Gebouwmodel eerste fase — CompanyControl

De bestaande Gebouwen-tab blijft de eigenaar van gebouwidentiteit en bouwdelen. Dit is een concept-3D-projectie, geen BIM- of calculatiebron. Geen nieuwe project-, gebouw- of elementidentiteit.

## Werkproces

1. Open een gebouw waarvoor een actief account projectlees- of beheerrecht heeft.
2. Een projectbeheerder voert de gecontroleerde breedte X, diepte Y en hoogte Z in millimeters in. Lokale oorsprong: linksvoor onder.
3. Optioneel: kies de brongevel (voor, rechts, achter of links) en laad lokaal één recht buitenaanzicht als JPG/PNG/WebP. Kalibreer linksboven/rechtsonder met de bekende gevelmaat. Geef de gecontroleerde bouwdeeldikte op. Markeer de hoekpunten handmatig of herken gesloten rechthoekige contouren automatisch. De afgeleide XYZ en maten zijn een concept; perspectieffoto's zijn niet geschikt. Herhaal per gevel in hetzelfde concept. De bronafbeelding blijft in de browser.
4. Selecteer een bestaand bouwdeel, geef het exemplaar een unieke positiecode en leg XYZ en maten vast. Per nummer één exemplaar; de hoeveelheid uit het register wordt niet vermenigvuldigd of gewijzigd. Een gewijzigd bouwdeelrevisienummer blokkeert opslag totdat posities opnieuw zijn gekoppeld.
5. Draai het orthografische draadmodel, kies voor-, rechts-, achter-, links- of bovenaanzicht, zoom zonder de modelmaat te veranderen en selecteer posities in de lijst. Een beheerder kan in een vast aanzicht ook **Grafisch plaatsen** kiezen: vul de breedte, diepte, hoogte en niet-zichtbare as in (Y bij Voor/Achter, X bij Links/Rechts, Z bij Boven) en klik op het gewenste middelpunt. Alleen de twee zichtbare coördinaten worden bepaald, in mm; de maatvoering, eventuele Measure-observaties en derde as blijven behouden. Een positie buiten de omhulling wordt geweigerd. Vrij draaien, slepen en lezen blijven zonder plaatsactie. Een grafische verplaatsing is een handmatige plaatsing, geen nieuwe tekeningherkenning.
6. Exporteer/importeer een concept-JSON (exact gebouw-ID en geldige bouwdeelrevisies). Na gecontroleerde schema-installatie kan een beheerder centraal een onveranderlijke conceptrevisie opslaan; verouderde revisies worden geweigerd.

## Automatische conceptvoorstellen uit een gevelbeeld

1. Stel de gecontroleerde gebouwomhulling in. De herkenning leidt geen schaal, diepte of verborgen geometrie uit de afbeelding af.
2. Selecteer een gevel en een lokale rechte gevelafbeelding (JPG/PNG/WebP, maximaal 10 MB, maximaal 30 megapixels voor herkenning), kalibreer de begrenzing op de bekende gevelmaat en kies **Openingen herkennen**. Bij verandering van gevel, afbeelding of omhulling vervallen de eerdere kalibratie en nog niet toegepaste voorstellen. De reeds toegepaste conceptposities blijven behouden.
3. Het afgebakende beeld wordt begrensd geschaald tot maximaal 900 × 900 pixels. Een lokale deterministische contrast-/lijnanalyse zoekt gesloten, ongeveer rechthoekige kaders en onderdrukt overlappende lijnparen. Complexe of te kleine beelden worden geweigerd; dit is geen AI-classificatie en werkt niet betrouwbaar op perspectief, occlusies, boogvormen of drukke gevels.
4. Bekijk de genummerde contouren, horizontale gevelmaat/hoogte en de betreffende X/Z- of Y/Z-coördinaten. Vink gecontroleerde herkenningsvoorstellen aan die aan hetzelfde geregistreerde bouwdeel behoren. Kies dat bouwdeel, een unieke codeprefix per gevel, de gecontroleerde bouwdeeldikte en de bronverwijzing. Voeg alleen deze selectie aan het concept toe. Afzonderlijke bouwdeeltypen worden als afzonderlijke selecties gekoppeld.
5. De module voegt nieuwe posities toe met unieke codes en bronstatus `image_proposal`; geen overschrijving of automatische bronhoeveelheden. Een re-run met vrijwel dezelfde geometrie voor hetzelfde bouwdeel wordt geweigerd, ook als het codeprefix verandert. Geen meetvalidatie, automatisch nieuw bouwdeel of automatische opslag. De beheerder controleert en wijzigt de geometrie zo nodig en slaat bewust een centrale conceptrevisie op.

De afbeelding en detectiepreview worden niet naar de server gestuurd. De normale centrale revisiegrens, bouwdeel-/bronrevisiecontrole, bestaande bevoegdheden en bestaand JSON-model blijven leidend. De bronstatus, bronverwijzing en optionele brongevel (`source_face`) gaan mee in de snapshot; de afbeelding zelf en pixelanalyse niet. Oude snapshots zonder brongevel blijven geldig.

### Vier gevels in één draadmodel

De oorsprong blijft linksvoor onder. Gevelnamen zijn relatief aan de gekozen voorgevel; ieder beeld kijkt van buiten recht op de gevel. Horizontale beeldrichting:

| Aanzicht | Assen | Vanaf links in beeld | Dikte loopt naar binnen |
|---|---|---|---|
| Voor | X/Z | X oplopend | Y = 0 |
| Rechts | Y/Z | Y oplopend | X = breedte − dikte |
| Achter | X/Z | X aflopend | Y = diepte − dikte |
| Links | Y/Z | Y aflopend | X = 0 |

De fysieke maat langs een zijgevel is de globale Y-maat (veld Diepte Y); de dikte is daar Breedte X. Herhaal de kalibratie per beeld/gevel. De handmatige markering gebruikt dezelfde oriëntatie. Een vrijwel identiek voorstel op dezelfde gevel wordt ook bij gewijzigde bouwdeeldikte tegengehouden; verschillende gevels blijven aparte posities. Brongevel is herkomst, geen garantie dat na latere handmatige bewerking nog dezelfde wand wordt geraakt. Voor herkenning van openingen is een gecontroleerde gebouwomhulling noodzakelijk: geen reconstructie van verborgen geometrie of automatische beeldregistratie.

## Measure

Het bestaande Measure-observatieformaat wordt uitsluitend als handmatige meetvoorstelimport ondersteund. Plak de JSON of selecteer een lokaal JSON-meetbestand (maximaal 20 kB), controleer het bewijs en kies **Meetvoorstel overnemen**. Toegestane methoden: manual, manual_tape, manual_laser; provenance measured, waarde in mm, optionele confidence en uncertaintyMm (of de bestaande API-naam uncertainty_mm; tegenstrijdige velden zijn ongeldig). Voorbeeld:

```json
[
  {"key":"opening.width.middle","provenance":"measured","method":"manual_tape","value":{"value":1200,"unit":"mm"},"confidence":null,"uncertaintyMm":2},
  {"key":"opening.height.middle","provenance":"measured","method":"manual_tape","value":{"value":1500,"unit":"mm"},"confidence":null,"uncertaintyMm":2}
]
```

Alleen de middenmaten worden voorgesteld, de oorspronkelijke observaties blijven in de conceptrevisie. Bij een positie met linker- of rechterbrongevel wordt de openingsbreedte op de globale Y-maat voorgesteld, niet op de X-dikte; overige posities behouden X. Het bestand is lokaal en levert geen vertrouwde capture-ID op; koppeling aan het geselecteerde bouwdeel en één unieke exemplaarpositie blijft een bewuste handmatige handeling. De import is niet geauthenticeerd als Measure-transport; een native koppeling vereist eerst een expliciete identiteitmapping (legacy building_nid/opening_id versus native building_id/element_id), capture-ID/revisie en rechtencontrole. De huidige iOS Measure POC bouwt LiDAR-observaties; die vallen niet onder deze fase. Geen LiDAR, pointcloud, automatische scan of productie-acceptatie.

## Schema en acceptatie

De geïsoleerde centrale installer kent een expliciete opt-in OFFICE_TEST_BUILDING_MODEL_SCHEMA_INSTALL. De webroute doet geen DDL; zonder geregistreerde schema-checksum toont hij een bewerkbaar lokaal concept voor beheerders en geen opslagknop. Native VPS-schema-installatie vereist de bestaande bevoegde DBA-preflight en review. Geen productie- of migratieactie via deze PR.

Acceptatie met een fictief testgebouw: beheerder plaatst twee verschillende exemplaren van één bouwdeel; roteert en zoomt; importeert de handmatige Measure-fixture. Controleer maten na herladen, revisieconflict, read-only gebruiker, ander gebouw, intrekking van beheerrecht en ongewijzigde bouwdeelhoeveelheden. Controleer ook een bronrevisiewijziging, 3D-weergave op mobiel, JSON-import, schema-uitval en kalibratie uit een fictief gevelaanzicht. Voor grafische plaatsing: vaste aanzichten Voor/Rechts/Achter/Links/Boven en zoom, één klik op het middelpunt, juiste twee assen en behoud van derde as/maten/bewijs, ongeldige positie geweigerd, vrije draaiing en geannuleerde plaatsmodus wijzigen het concept niet. Meetbestand blijft lokale invoer tot bewuste toepassing; ongeldige/tegenstrijdige observaties en LiDAR geweigerd. Centrale CI en ingelogde Office-test-acceptatie vereist voordat gereed.

Aanvullende viergevelacceptatie: gebruik een asymmetrische omhulling, kalibreer tekeningen van alle gevels afzonderlijk, controleer gespiegelde X/Y op achter/links, behoud van concept en oude snapshots, dubbele geometrie en verkeerde dikte, reset bij gevelwisseling, expliciete opslag/herladen van brongevel en ongewijzigde bouwdeelhoeveelheden. Controleer handmatige markering en Measure-middenbreedte op een zijgevel. De herkenning verwerkt één gevelbeeld per keer. Directe PDF-inname uit het documentendossier, volledige 3D-reconstructie uit meerdere tekeningen/foto's, onregelmatige/verborgen gebouwgeometrie, perspectiefcorrectie, semantische herkenning, native Measure-synchronisatie en IFC zijn afzonderlijke uitbreidingen. Geen automatisch afgeleide maat wordt een uitvoeringsmaat.


## Gebouwomhulling uit twee rechte aanzichten

Selecteer eerst één frontaal voor-/achteraanzicht en één onafhankelijk frontaal zijaanzicht. Voer per afbeelding een betrouwbare maat (mm) en richting (horizontaal of verticaal) in. Markeer de twee uiteinden van de maatlijn en daarna de volledige rechthoekige gevel linksboven/rechtsonder. De beelden blijven lokaal. De gemarkeerde native beeldpixels bepalen de schaal en afgeleide horizontale gevelmaat en hoogte; dit veronderstelt een recht aanzicht met uniforme schaal en is geen perspectiefcorrectie. Een maatlijn moet minimaal 20 px en 10% van de corresponderende gevelmaat beslaan. Afwijking van horizontaal/verticaal maximaal 2% van de lijnlengte (minimaal 2 px). Een hoogteverschil tussen beelden van meer dan 2% van de kleinste hoogte (minimaal 50 mm) blokkeert toepassing; anders is de voorgestelde Z-maat het afgeronde gemiddelde. De voor-/achtergevel levert X, zijgevel Y. De twee bronnen en maten zijn zichtbaar vóór toepassing. Geen positie of opslag wijzigt vóór expliciete toepassing en afzonderlijk bewaren van een conceptrevisie. Een afwijkend maatvoorstel is geblokkeerd zolang bestaande posities aanwezig zijn; controleer en wijzig deze handmatig. Een identiek voorstel kan bronnen toevoegen zonder posities te wijzigen.

Optionele `envelope_source` in dezelfde JSON-snapshot: methode, twee brongevels, bestandslabels, rasterdimensies, bekende maat/richting en vier gemarkeerde pixelpunten per beeld. De server herberekent de omhulling, weigert afwijkend bronbewijs en behoudt legacy snapshots zonder dit veld. Handmatig gewijzigde omhulling verwijdert verouderde beeldbron uit het nieuwe concept; eerdere snapshots blijven behouden. Geen pixelupload, extra tabellen, persoonsgegevens, canonieke bouwdeelwijzigingen of nieuwe rechten. De bron is uitsluitend gebruikersgerelateerde herkomst van een concept, geen meetcertificaat.

Acceptatie: twee onafhankelijke fictieve beelden van verschillende schaal, horizontale en verticale maatlijn. Voorstel uitsluitend na beide geldige bronmarkeringen; afwijkende hoogte, te korte/schuine lijn, ongeldige grenzen, wisselen van bron tijdens markering, een andere omhulling met bestaande posities en gemanipuleerde snapshotbron geweigerd. Expliciete toepassing, bestaande posities/hoeveelheid intact, opslaan en herladen, oude revisie behouden. Read-only kan herkomst lezen maar niet markeren. Controleer ook een leeg gebouwconcept. Geen volledig automatische meerbeeldreconstructie, perspectiefcorrectie, native Measure of LiDAR.


## Ondoorzichtige vaste aanzichten

Op elk van de vier gevelaanzichten en bovenaanzicht wordt het rechthoekige buitenvlak gevuld en worden uitsluitend bouwdeelposities getekend waarvan het volume het gekozen buitenvlak raakt. Geometrie in het gebouw en op andere gevels schijnt niet door; een positie aan een hoek kan op beide werkelijk geraakte buitenvlakken zichtbaar zijn. Brongevel is herkomst, niet een overschrijving van de actuele geometrie. Voor/achter en rechts/links gebruiken juiste gespiegeld tegenoverliggende kijkrichtingen. Alle posities blijven in de lijst, 3D en de ongewijzigde conceptopslag; vrije draaiing blijft een transparant draadmodel. Grafisch plaatsen blijft mogelijk op alle vijf vaste aanzichten, met behoud van de derde as; een binnenliggende positie blijft na plaatsing verborgen in de gevelweergave en wordt in 3D bekeken. Dit is buitenvlakselectie op de rechthoekige omhulling, niet een reconstructie van echte wanddikten, schuine daken, nissen of zichtlijnen door ramen.


## Glasvakken bij een bouwdeelpositie

Bij een geselecteerd bouwdeel kunnen meerdere rechthoekige glasvakken op één gekozen werkelijk geraakt verticaal buitenvlak worden vastgelegd. Per glasvak een unieke gebouwgebonden code, horizontale en verticale afstand vanaf linksonder gezien van buiten, breedte en hoogte in mm. De geometrie wordt afgebeeld op 3D en uitsluitend het juiste vaste gevelaanzicht; het bestaande bouwdeel blijft de canonieke hoeveelheid en registratie. Dubbele codes, overlappende vakken, een vak buiten het bouwdeel of verplaatsen/verkleinen waardoor gekoppelde vakken niet meer passen worden geweigerd. Eerst glasvakken verwijderen voordat het bouwdeel wordt verwijderd of hernoemd. Oude JSON-snapshots zonder glasvakken blijven geldig.

De optionele `glass_panes` in dezelfde modelrevisie is alleen ruimtelijke conceptgeometrie, geen glasproductenregister, technische vrijgave of bestelmaat. Na expliciete opslag en herladen kan de beheerder de JSON-context voor een glasvak tonen; wijziging van het concept blokkeert opnieuw tonen totdat de nieuwe revisie is opgeslagen en herladen. Verwijzing naar native gebouw-ID, modelrevisie, bouwdeel en bronrevisie; de bestaande glasmodule vergelijkt via een bevoegde bronoperator en expliciete mapping, niet op basis van toevallig overeenkomende numerieke IDs. Zie [glasmodule-overdrachtscontract](office/GLASS_BUILDING_MODEL_CONTEXT.md). Geen rechtstreekse synchronisatie, productadvies, DDL, native Measure of LiDAR.
