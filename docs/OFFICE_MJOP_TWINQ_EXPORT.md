# CompanyControl MJOP — Twinq XML-export

## Doel en bron

De export volgt de structuur van het door de opdrachtgever aangeleverde **Hobs – Twinq export (incl. btw)**-voorbeeld van 10 december 2026. Het klantgebonden XML-bronbestand wordt **niet** in GitHub gezet. De uitvoer is een XML DataSet met een inline XSD (`NewDataSet`, `TTWinq`, `xs:schema`, `msdata:MainDataTable="TTWinq"`). Het is nog niet door de ontvangende Twinq-import gevalideerd; structurele bronvergelijking is geen garantie van importcompatibiliteit.

## Bedieningsroute

Open Office-test → Gebouwen → gebouw → Meerjarenonderhoud → **Rapporten** → **Twinq-export · volledig gebouw**. Geef de echte `objectcode` van de Twinq-administratie op en kies het standaardfonds. Onder *Fonds per maatregel aanpassen* kan voor individuele regels een andere toerekening worden gekozen. Kies **Twinq XML downloaden**. De browser ontvangt een `.xml` als bijlage; er wordt geen bestand op de server opgeslagen en er worden geen maatregelen gewijzigd.

Alleen een ingelogde gebruiker met schrijfrecht op het geselecteerde gebouw kan de export starten. De download wordt op de huidige dossierrevisie, CSRF en de bestaande gebouw-autorisatie gecontroleerd. Dezelfde gebruikerssessie en route worden gebruikt als voor de overige MJOP-acties.

## Veldmapping

| XML-veld | CompanyControl-bron / beleid |
|---|---|
| `obj_btw`, `obj_btwtarieftoepassen` | `true` (dit is de export **inclusief btw**) |
| `objectcode` | Expliciet ingevulde Twinq-objectcode; nooit de interne gebouw-ID |
| `cod_oms` | Alleen de hoofdcodenamen die in het aangeleverde voorbeeld zijn bevestigd (21, 27, 31, 41, 45, 46, 47); anders weggelaten |
| `groepscode` | Eerste twee cijfers van de vastgelegde NL-SfB-classificatie of numerieke bouwdeelcode; ontbrekende codering blokkeert export |
| `ele_pk`, `han_pk` | **Weggelaten**: dit zijn externe Hobs-ID's die CompanyControl niet kan afleiden; beide zijn optioneel in de bron-XSD |
| `Element`, `Locatie` | Bouwdeelnaam en zone van het gebouw |
| `Handeling` | Omschrijving van de onderhoudsmaatregel |
| `han_prijs` | Geregistreerde nettoprijs per eenheid; twee decimalen |
| `han_hvhreken` | Geregistreerde hoeveelheid; vier decimalen |
| `prijs` | Hoeveelheid × nettoprijs × (1 + btw), inclusief btw en met vier decimalen |
| `Startjaar`, `cyclus` | Vastgelegde eerste uitvoeringsjaar en cyclus in jaren (0 = eenmalig) |
| `han_eenheid` | Eenheid uit de maatregel |
| `han_btwtarief` | `H` bij 21%, `L` bij 9%; andere percentages worden niet gegist |
| `han_fonds` | Expliciet gekozen `10 - Verhuurder` of `20 - Huurder`, per maatregel overschrijfbaar |

Er wordt **één** XML-regel per vastgelegde maatregel aangemaakt. Alle maatregelen worden meegenomen, ook wanneer het startjaar na de huidige zichtbare planhorizon valt. Herhalingen worden niet als extra regels gedupliceerd: Twinq krijgt de cyclus.

### Financiële reikwijdte

Dit is een **bronregistratie-export** met de vastgelegde eenheidsramingen, niet de CompanyControl-scenariodoorrekening. Kostenindexering, scenario-verschuivingen, kostenfactoren, kostendrageraandelen en MJOP-afronding worden **niet** stilzwijgend in de Twinq-prijs verwerkt. Dat voorkomt oncontroleerbare verschuivingen en dubbele indexering. Een Twinq-bedrag kan dus afwijken van de geïndexeerde jaarmatrix. De gebruiker moet voor import controleren welk prijspeil en btw-beleid de ontvangende Twinq-administratie hanteert.

Een ontbrekende NL-SfB-hoofdcode, maatregelprijs, hoeveelheid, objectcode, fondstoewijzing of een niet in het voorbeeld aangetroffen btw-tarief veroorzaakt een duidelijke foutmelding; er wordt dan **geen deels gevuld exportbestand** gedownload.

### Grenzen en acceptatie

- Geen klantdata, Hobs-primary keys of eigen Twinq-import-/API-geheimen in GitHub.
- Geen Twinq API-koppeling of automatische overdracht: de download is bedoeld voor import door een bevoegde medewerker in Twinq.
- De gebruiker moet de werkelijke Twinq-objectcode en de kostenfondsverdeling aanleveren.
- De bron-XML gebruikt 21 records met twee btw-codes en twee fondsen als technisch voorbeeld; de gecommitte regressietest gebruikt uitsluitend fictieve data.
- Acceptatie op **Office-test**: maak of kies een fictief gebouw, registreer maatregelen met 9%/21% btw en een startjaar na de zichtbare horizon, vul objectcode en fondsen in, download XML, controleer veldwaarden en bedragen, en test import in een Twinq-*testomgeving* met expliciete bevestiging van de importverwerking. Pas na succesvolle import is Twinq-compatibiliteit bevestigd.

**Geen schemawijziging, nieuwe pipeline, productiewijziging of automatische externe verzending.**
