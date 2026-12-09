# CompanyControl — Marketing aansluiten

**Ontwikkelbasis:** 9 december 2026, develop `077a589d0a523f97e657785da8d799bfa6b1fb71`.
De actuele PR, bronpoort, uitrol en acceptatie staan in [de centrale ontwikkelstatus](../OFFICE_DEVELOPMENT_STATUS.md). Een bronproef of loginredirect is geen ingelogde gebruikersacceptatie.

## Werkruimte en gegevens

Marketing is een leesvenster op de bestaande acquisitieketen. CRM blijft eigenaar van leads en deals; Intake bewaart de oorspronkelijke bronaanvragen en gecontroleerde koppelingen. Documenten en projecten worden geopend via hun bestaande geautoriseerde dossiers.

| Scherm of verbinding | Gedrag |
| --- | --- |
| Marketingoverzicht | Jaar ontvangen, bron en exacte campagnenaam; aantallen leads, bestaande gekoppelde deals, conversie en ontbrekende campagnenamen |
| Bron- en campagnegroepen | Volledige SQL-totalen per selectie; maximaal 200 zichtbare groepen, 500 filteropties en twintig recente dossiers |
| Doorklik naar CRM | Jaar, bron en campagne blijven behouden; `resultaten=alle` opent een leeslijst met ook geconverteerde en gearchiveerde leads |
| Gewone leadwerkvoorraad | Bestaande standaardselectie van actieve, nog niet geconverteerde leads blijft behouden |
| Nieuw leadformulier | Een gekozen bestaande actieve bron en campagnenaam kunnen worden vooringevuld; de bestaande validatie en schrijfrechten blijven gelden |
| Lead → Deal | De bestaande conversiekoppeling is aanklikbaar |
| Deal → herkomst | Teruglink naar de oorspronkelijke lead en het bijbehorende Marketingresultaat |
| Gecontroleerde intakeherkomst | Alleen bestaande, geverifieerde intake-leadlinks; broncode, campagne-ID en eerste contactkanaal blijven afzonderlijk herkenbaar |
| Intake koppelen | Het bestaande formulier accepteert gecontroleerde contextvoorinvulling; POST blijft een expliciete identiteitbevestiging, CSRF en actuele CRM-bewerkrechten vereisen |
| Materiaal en projectreferenties | Links naar bestaande Documenten en Projecten; de doelroute handhaaft project- en documenttoegang |

## Telregels

Het CRM-overzicht gebruikt het ontvangenjaar van de lead. De uitkomst is de **huidige** stand van die jaargroep, geen reconstructie van een historische peildatum. Geconverteerde, afgewezen en gearchiveerde leads blijven meetellen als historische resultaten.

- Ontvangen leads: alle leads in de geselecteerde jaargroep, inclusief apart getoonde junk.
- Geldige leads: alle leads in die selectie behalve junk.
- Leads met een deal: geldige leads met een positieve koppeling naar een daadwerkelijk bestaand dealrecord.
- Deals: afzonderlijke bestaande deal-ID's van die geldige leads.
- Conversie: geldige leads met een bestaande deal gedeeld door alle geldige leads. Zonder geldige leads is er geen percentage.
- Zonder campagnenaam en onbekende bron: aandachtspunten bij geldige leads.
- Ontbrekende tabellen of brongegevens geven “Niet beschikbaar”; een geslaagde lege selectie geeft nul aantallen en geen conversiegrondslag.

Een campagnenaam is het bestaande vrije tekstveld op de lead. De selectie en groepering vergelijken de tekst exact, ook bij een MySQL-collation die normaal hoofdletters en spaties samenvoegt. Een dergelijke tekstwaarde wordt nooit als gecontroleerde campagne-ID behandeld.

De intakeweergave heeft een **eigen ontvangenjaarscohort**. Bron- en campagnefilters van CRM worden daar niet stilzwijgend op toegepast. Meerdere intakes kunnen bij één lead horen: afzonderlijke aanvragen, gekoppelde aanvragen en afzonderlijke gekoppelde leads worden daarom apart geteld. Een link telt alleen met een bestaande lead, vastgelegde controleur en controledatum.

Geen offertewaarde als omzet, geen verzonnen campagnebudgetten, kosten of ROI en geen automatisch samengestelde klantidentiteit.

## Herstel in de intakeketen

`OfficeCanonicalIntakeBuildingHandoff` ontving al gevalideerde Marketing-attributie, maar gaf die niet als vierde argument door aan `OfficeCanonicalIntakeRepository::register`. Dat veroorzaakte verlies in de werkelijke gebouw-/ontvangstketen. De bestaande opslag, idempotentie en conflictcontrole worden nu volledig gebruikt.

De bestaande MySQL-proeven voor de handoff en de HMAC-beveiligde receiver controleren campagne-ID, broncode en kanaal na opslag, identieke herlevering en weigering van een conflicterende herlevering. De HTTP-ontvanger accepteert uitsluitend twee concrete geïsoleerde configuraties:

| Router/host | Database en gebruiker |
| --- | --- |
| Bestaande testmount op `brebobv.nl`, geen VPS-router | `u213420663_office_test` |
| Native testhost `office-test.brebobv.nl` met VPS-router ingeschakeld | `brebo_office_test` |

De ontvanger controleert ook de werkelijk geselecteerde database. De bestaande receiverflag, bronsecrets, TLS, HMAC, nonce en payloadgrenzen blijven verplicht. Deze wijziging configureert of activeert geen websitezender.

## Activering, rechten en vormgeving

`OfficeMarketingAvailability` bepaalt gezamenlijk de zichtbaarheid voor menu, startpagina en controller. De leeswerkruimte vereist de testmount, bestaande CRM-activatie, sessie-/loginconfiguratie en de CRM-leadschemagate.

De bestaande native VPS-index activeert deze leesprojectie bij een nog niet ingestelde Marketingflag, nadat de exacte release-, host-, TLS- en routergrenzen zijn gepasseerd. Een expliciete operatorwaarde zoals `disabled` wordt nooit overschreven. Er worden geen FPM-bestanden, schema's, schrijfflags, ontvangers of externe transports aangepast. Terugzetten van de release zet ook deze activeringscode terug.

Ieder verzoek gebruikt de bestaande Office-sessie en actuele actieve accountcontrole. Het leesbereik is gelijk aan de bestaande CRM-leadwerkruimte. Alleen de bestaande koppelcontroller schrijft, met actuele bewerkrechten en controle op het schrijfmoment.

Statische vormgeving staat in `resources/office-marketing.css`. Het scherm gebruikt de gedeelde CompanyControl-navigatie, kleuren en dag-/nachtmodus; formulieren hebben zichtbare labels en de kaarten en lijsten passen op smalle schermen.

## Verificatie

De bestaande centrale bronpoort bevat:

1. De gedeelde beschikbaarheids-/activeringsgrenzen en exacte ontvangeromgevingen.
2. De read-modelproef op SQLite en MySQL 8 met herleidbare aantallen, exact tekstfilter, dubbele intakekoppelingen, junk, archief, ontbrekende bronnen en veilige lege resultaten.
3. Echte PHP-HTTP-verzoeken op de Marketing-controller en CRM-handlers met fictieve records, sessies, rechten, CSRF, filters en dossierlinks.
4. De bestaande Chromium-werkplekproef, uitgebreid met Marketing met gegevens, zonder gegevens en met ontbrekende bron op 1440/390 px in dag-/nachtmodus.
5. De bestaande MySQL-handoff- en beveiligde-receiverworkflows, uitgebreid met attributiebehoud en conflictcontrole.

De centrale VPS-uitrol controleert het stylesheet, actieve release-SHA, bronbestanden en de anonieme Marketing-respons. `LOGIN_REQUIRED` bewijst de beveiligde ingang; de echte ingelogde gegevens- en doorklikproef blijft een afzonderlijk acceptatiepunt.

## Afbakening ten opzichte van oudere ontwikkeling

PR [#2033](https://github.com/JohnBN1970/brebo-office/pull/2033) bevat een oudere conceptbasis voor campagnebeheer en expliciete campagnelinks. Die vereist nog schema-installatie en volledige per-gebruikerautorisatie. De tabellen worden niet blind geïnstalleerd of gemengd met het vrije CRM-campagneveld.

PR [#425](https://github.com/JohnBN1970/brebo-office/pull/425) bevat een oudere Drupal-publicatiebasis. Die wordt niet in native Office teruggebracht. Campagneplanning, budgetbeheer, materiaalpublicatie, website/social-publicatie en campagne-CRUD zijn daardoor geen onderdeel van deze lees- en ketenaansluiting en worden niet als gereed gemeld.

Geen tweede CRM, documentenopslag of factuuradministratie. Productie en de publieke website blijven buiten deze uitrol.
