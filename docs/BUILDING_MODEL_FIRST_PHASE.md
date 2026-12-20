# Gebouwmodel eerste fase — CompanyControl

De bestaande Gebouwen-tab blijft de eigenaar van gebouwidentiteit en bouwdelen. Dit is een concept-3D-projectie, geen BIM- of calculatiebron. Geen nieuwe project-, gebouw- of elementidentiteit.

## Werkproces

1. Open een gebouw waarvoor een actief account projectlees- of beheerrecht heeft.
2. Een projectbeheerder voert de gecontroleerde breedte X, diepte Y en hoogte Z in millimeters in. Lokale oorsprong: linksvoor onder.
3. Optioneel: laad lokaal een rechte voorgeveltekening of frontale foto (JPG/PNG/WebP). Kalibreer linksboven/rechtsonder met de bekende gevelmaat en markeer de hoekpunten van de opening. De afgeleide X/Z en maat zijn een concept; perspectieffoto's zijn niet geschikt. Y=0 en diepte worden expliciet gecontroleerd. De bronafbeelding blijft in de browser.
4. Selecteer een bestaand bouwdeel, geef het exemplaar een unieke positiecode en leg XYZ en maten vast. Per nummer één exemplaar; de hoeveelheid uit het register wordt niet vermenigvuldigd of gewijzigd. Een gewijzigd bouwdeelrevisienummer blokkeert opslag totdat posities opnieuw zijn gekoppeld.
5. Draai het orthografische draadmodel, kies voor-/zij-/bovenaanzicht, zoom zonder de modelmaat te veranderen en selecteer posities in de lijst. Een beheerder kan in een vast aanzicht ook **Grafisch plaatsen** kiezen: vul de breedte, diepte, hoogte en niet-zichtbare as in (Y bij Voor, X bij Zij, Z bij Boven) en klik op het gewenste middelpunt. Alleen de twee zichtbare coördinaten worden bepaald, in mm; de maatvoering, eventuele Measure-observaties en derde as blijven behouden. Een positie buiten de omhulling wordt geweigerd. Vrij draaien, slepen en lezen blijven zonder plaatsactie. Een grafische verplaatsing is een handmatige plaatsing, geen nieuwe tekeningherkenning.
6. Exporteer/importeer een concept-JSON (exact gebouw-ID en geldige bouwdeelrevisies). Na gecontroleerde schema-installatie kan een beheerder centraal een onveranderlijke conceptrevisie opslaan; verouderde revisies worden geweigerd.

## Measure

Het bestaande Measure-observatieformaat wordt uitsluitend als handmatige meetvoorstelimport ondersteund. Plak de JSON of selecteer een lokaal JSON-meetbestand (maximaal 20 kB), controleer het bewijs en kies **Meetvoorstel overnemen**. Toegestane methoden: manual, manual_tape, manual_laser; provenance measured, waarde in mm, optionele confidence en uncertaintyMm (of de bestaande API-naam uncertainty_mm; tegenstrijdige velden zijn ongeldig). Voorbeeld:

```json
[
  {"key":"opening.width.middle","provenance":"measured","method":"manual_tape","value":{"value":1200,"unit":"mm"},"confidence":null,"uncertaintyMm":2},
  {"key":"opening.height.middle","provenance":"measured","method":"manual_tape","value":{"value":1500,"unit":"mm"},"confidence":null,"uncertaintyMm":2}
]
```

Alleen de middenmaten worden voorgesteld, de oorspronkelijke observaties blijven in de conceptrevisie. Het bestand is lokaal en levert geen vertrouwde capture-ID op; koppeling aan het geselecteerde bouwdeel en één unieke exemplaarpositie blijft een bewuste handmatige handeling. De import is niet geauthenticeerd als Measure-transport; een native koppeling vereist eerst een expliciete identiteitmapping (legacy building_nid/opening_id versus native building_id/element_id), capture-ID/revisie en rechtencontrole. De huidige iOS Measure POC bouwt LiDAR-observaties; die vallen niet onder deze fase. Geen LiDAR, pointcloud, automatische scan of productie-acceptatie.

## Schema en acceptatie

De geïsoleerde centrale installer kent een expliciete opt-in OFFICE_TEST_BUILDING_MODEL_SCHEMA_INSTALL. De webroute doet geen DDL; zonder geregistreerde schema-checksum toont hij een bewerkbaar lokaal concept voor beheerders en geen opslagknop. Native VPS-schema-installatie vereist de bestaande bevoegde DBA-preflight en review. Geen productie- of migratieactie via deze PR.

Acceptatie met een fictief testgebouw: beheerder plaatst twee verschillende exemplaren van één bouwdeel; roteert en zoomt; importeert de handmatige Measure-fixture. Controleer maten na herladen, revisieconflict, read-only gebruiker, ander gebouw, intrekking van beheerrecht en ongewijzigde bouwdeelhoeveelheden. Controleer ook een bronrevisiewijziging, 3D-weergave op mobiel, JSON-import, schema-uitval en kalibratie uit een fictief gevelaanzicht. Voor grafische plaatsing: vaste aanzichten Voor/Zij/Boven en zoom, één klik op het middelpunt, juiste twee assen en behoud van derde as/maten/bewijs, ongeldige positie geweigerd, vrije draaiing en geannuleerde plaatsmodus wijzigen het concept niet. Meetbestand blijft lokale invoer tot bewuste toepassing; ongeldige/tegenstrijdige observaties en LiDAR geweigerd. Centrale CI en ingelogde Office-test-acceptatie vereist voordat gereed.

Automatische reconstructie uit meerdere drawings/foto's, ontbrekende gebouwgeometrie, PDF-bronselectie uit het documentendossier, native Measure-synchronisatie en IFC zijn afzonderlijke uitbreidingen. Geen automatisch afgeleide maat wordt een uitvoeringsmaat.
