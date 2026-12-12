# CompanyControl — meerjarenonderhoud

## Plaats in Office

De werkbank staat op `/office-test/onderhoud`, onder **Werkbanken → MJOP** in het hoofdmenu. Vanuit **Gebouwen → Overzicht → Werkbanken bij dit gebouw** opent de MJOP-link in een eigen browsertab rechtstreeks de registratie voor het geselecteerde gebouw (`building_id`). MJOP is geen lokaal dossiertabblad. Alleen daadwerkelijk gebouwgebonden, beschikbare werkbanken worden hier getoond; project- en Deal-gebonden werkbanken blijven in hun eigen context. Het gebouw blijft de eigenaar van de gegevens; een gekoppeld project is alleen een bestaande toegangsroute. Er wordt geen tweede gebouw- of projectregister gemaakt.

De werkbank omvat Overzicht, Inspectie, Gebreken, Maatregelen, Planning, Scenario’s, Factoren, Verdeelsleutels, Kapitalisatie en Rapporten. De portefeuillepagina toont uitsluitend gebouwen waarvoor de actuele gebruiker toegang heeft. Een nieuw, leeg dossier telt niet als bevestigde nulbehoefte.

## Conditieregistratie en normgrens

De geraadpleegde definitieve normedities zijn [NEN 2767-1+C1:2019](https://www.nen.nl/nen-2767-1-c1-2019-nl-256366) en [NEN 2767-2:2025](https://www.nen.nl/nen-2767-2-2025-nl-344679). De openbare [NEN-uitleg](https://www.nen.nl/bouw/beheer-en-onderhoud/conditiemeting/achtergrond-conditiemeting) beschrijft ernst, intensiteit en omvang van gebreken als basis voor de technische conditie. Onderhoudsbeleid, planning en financiering zijn een afzonderlijke vertaling.

Per bouwdeel worden bronbouwdeel, zone, classificatie, discipline, hoeveelheid, eenheid, vervangingswaarde en inspectie vastgelegd. Een gebrek bevat de eigen bevinding, catalogusreferentie, ernst, intensiteit, omvangpercentage, facultatieve omvangklasse, gemeten teller/noemer, risico, technische uiterste datum en een geautoriseerde gebouwfotoreferentie.

Een conditiescore is een **handmatig vastgelegde inspecteursbeoordeling**. Bevestiging vereist een volledige inspectie, inspecteur, datum en normbron. Niet geïnspecteerd betekent onbekend; het wordt nooit automatisch score 1. Gedeeltelijke inspecties vragen een toelichting. De rapportage toont conditieverdeling en dekking. Een eventuele gewogen managementindicator is uitdrukkelijk geen geaggregeerde NEN-score.

De officiële normtabellen, gebrekenlijsten en score-/aggregatiematrices worden niet nagebouwd of in deze openbare repository opgenomen. Voor het meeleveren van dergelijke normcontent in software is een passende bron en toestemming nodig, zoals [NEN zelf toelicht](https://www.nen.nl/nen-naam-logo-auteursrecht). Deze implementatie claimt geen NEN-certificaat of automatisch normgevalideerde conditiebepaling.

## Maatregelen en scenario’s

Een maatregel verwijst naar een bouwdeel en optioneel naar een concreet gebrek. De basisraming volgt uit hoeveelheid maal eenheidsraming; toepasselijke factoren worden daarna vermenigvuldigd. Herstel, vervanging, preventief onderhoud en verbetering zijn afzonderlijke maatregelsoorten. Prijsbron, btw, eerste uitvoeringsjaar, herhalingscyclus, technische uiterste jaar, verplicht karakter en verdeelsleutel blijven herleidbaar.

| Scenario | Gedrag |
| --- | --- |
| Technische basis | De vastgelegde uitvoeringsjaren, binnen technische grenzen |
| Risico eerst | Kritieke gebreken direct; hoog risico naar voren binnen het plan |
| Kosten spreiden | Budgetgestuurde verschuiving binnen expliciet toegestane technische jaren |
| Onderhoud en verbetering | Expliciete verbeteringsmaatregelen naar voren; geen verzonnen energiebesparingen |
| Eigen scenario | Bewuste maatregelkeuzes, jaarafwijkingen en kostenfactoren |

Kritieke en verplichte maatregelen kunnen niet stilzwijgend worden uitgeschakeld. Een onhaalbaar jaarbudget blijft als overschrijding zichtbaar. Zonder expliciet technisch eindjaar wordt geen extra uitstel verondersteld. Een maatregel buiten de planhorizon wordt afzonderlijk gemeld. Een gebrek zonder maatregel, ontbrekende prijs en ontbrekende kostenbron worden eveneens gemeld.

## Benoemde kostenfactoren

Het tabblad **Factoren** beheert een opslag of korting op het hele plan, één maatregel of één scenario. Iedere factor heeft een naam, toepassingsniveau, onderbouwing en actieve schakelaar. +15% is ×1,15; −10% is ×0,90. Bijvoorbeeld €10.000 ×1,15 ×1,10 geeft €12.650 vóór indexering en btw. De bestaande maatregelfactor binnen een scenario blijft beschikbaar en wordt herkenbaar in de gecombineerde vermenigvuldiging meegenomen.

De dossierlijst `cost_factors` bevat maximaal 100 gevalideerde records. Alleen passende actieve factoren worden toegepast. De factorproducten worden niet tussentijds afgerond; de basisraming wordt eenmaal afgerond vóór indexering en btw. De rekenkern gebruikt deze raming vóór budgetspreiding en vóór rapportselecties. Doorwerking naar herhalingen, kostendragers en kapitalisatie komt daardoor uit dezelfde planning. Gekoppelde maatregelen of scenario’s kunnen pas worden verwijderd nadat hun factoren zijn verwijderd of verplaatst.

Een rapport toont de factorlijst, toepassing en status, onderbouwing, bronraming en raming na factoren. Een kostendrager ziet de toegerekende basis en uitkomst. Snapshot en revisie bewaren de factoren. De CSV bevat daarnaast factorproduct, factorbenamingen, ramingsbron, prijspeil en afrondingskeuze.

## Financiële uitgangspunten

Schermen, PDF en CSV tonen onderhoudsramingen zonder eurocenten. De dossierkeuze `estimate_rounding_euros` bepaalt de presentatie: €100 (standaard), €1.000 of hele euro’s. Kengetallen per m² en eenheid worden in hele euro’s weergegeven. Door afronding kunnen zichtbare regels afwijken van de getoonde som; een weergegeven nul kan door afronding ontstaan. De benodigde vaste jaarstorting wordt naar boven afgerond om het berekende minimum niet te onderschrijden. De presentatiekeuze wijzigt geen begroting, planning, verdeelsleutel of fondsberekening.

Intern zijn alle opslagbedragen gehele centen. Euro-invoer en percentages worden als decimale tekst verwerkt; Nederlandse komma’s zijn toegestaan, duizendtalscheiding niet. De standaardrente en kostenindex zijn nul totdat de gebruiker eigen aannames vastlegt.

- **Prijspeil:** hoeveelheid × eenheidsraming × scenariofactor × toepasselijke benoemde factoren, met de gekozen btw-basis.
- **Geïndexeerde uitgave:** prijspeilbedrag × `(1 + kostenindex)^(uitvoeringsjaar - prijspeiljaar)`, eenmaal toegepast.
- **Gemiddelde jaarlast:** uitgaven in de geselecteerde periode gedeeld door het aantal jaren. Per m² en eenheid alleen met een bekende, expliciete noemer.
- **Fonds:** jaarultimo = beginsaldo + rente over beginsaldo + storting − uitgaven. Negatieve saldi blijven zichtbaar.
- **Benodigde constante storting:** de kleinste vaste jaarstorting in centen die ieder jaarultimo ten minste de minimumreserve oplevert. Dit is geen belofte over liquiditeit binnen een jaar en houdt geen stortingsindex in.
- **Contante waarde:** toekomstige uitgaven op ieder jaarultimo, teruggerekend naar het begin van het startjaar met een afzonderlijke discontovoet.
- **Verdeelsleutel:** positieve gewichten per kostendrager, genormaliseerd per maatregel. Restcenten worden sluitend verdeeld. Ontbrekende sleutels blijven expliciet onverdeeld.

De portefeuille normaliseert de **reeds geplande uitvoeringsregels** naar inclusief btw. Een bestaande planning wordt daarvoor niet opnieuw met een andere budgetbasis berekend. Eigen planperioden en aannames blijven per gebouw zichtbaar; jaren buiten dekking worden niet als onderzochte nulwaarden voorgesteld.

Een fysiek deelrapport krijgt geen volledige gebouwreserve of gebouwbudget toegerekend. Fondsberekening blijft op gebouwniveau. Scenariocijfers en rapportages komen uit dezelfde serverberekening.

## Rapporten en herleidbaarheid

De rapportage heeft een zelfstandig voorblad, managementsamenvatting, echte kosten- en conditiegrafieken, inspectiedekking, gebrekenstaat, scenariovergelijking, jaarplanning, kostenverdeling, fondsontwikkeling en uitgangspunten. PDF gebruikt de bestaande OfficePdfWriter met additieve vectortekenfuncties. HTML gebruikt centrale CSS. Lange tabellen herhalen hun kop en kunnen over meerdere pagina’s doorlopen.

De **MJOP met doorlopende jaarlijnen** staat op de planningtab en in gebouw-, kostendrager- en portefeuillerapporten. Elke maatregel staat op één regel, met alle jaren van links naar rechts. Ook jaren zonder uitgaven blijven als kolom aanwezig. Terugkerend onderhoud verschijnt op dezelfde regel in ieder gepland uitvoeringsjaar. Bouwdeel, bevestigde conditie, hoeveelheid, eenheid, cyclus en verdeelsleutel blijven herleidbaar. Subtotalen per bouwdeel en gebouw en de jaarlijkse totaalrij sluiten in centen aan op de bestaande scenario-uitvoeringsregels.

Op het scherm blijft de volledige jaaras horizontaal te doorlopen, met een vaste omschrijvingskolom. De PDF bevat liggende A3-matrixbladen; lange planperioden worden verdeeld in aansluitende jaarblokken met herhaalde omschrijvingskolommen. Bestaande rapporthoofdstukken blijven op A4. Onbekende portefeuillejaren en ontbrekende dossiers worden als niet onderzocht weergegeven; een onvolledig portefeuilletotaal blijft herkenbaar als som van bekende bedragen. De matrix berekent uitvoeringsjaren, btw of kostenaandelen niet opnieuw.

De **zichtbare tijdlijn is instelbaar** met vanafjaar, tot-en-metjaar en snelkeuzes van 5, 10, 15, 20, 30 en 60 jaar. Het opgeslagen gebouwplan blijft intact: de rekenkern plant eerst de volledige horizon en filtert daarna de uitvoeringsregels. Een periodekeuze maakt geen nieuwe technische planning. De keuze blijft behouden bij tab-, scenario- en rapportwisselingen en wordt in een uitgegeven rapport vastgelegd. De snelkeuzes tonen wanneer de opgeslagen planhorizon eerst moet worden uitgebreid; buiten het gebouwplan worden geen schijnbedragen toegevoegd. In de portefeuille mogen geselecteerde jaren buiten individuele planperioden liggen; die blijven onbekend in tabellen én grafieken.

Rapportgemiddelden delen door het aantal geselecteerde jaren, inclusief bekende jaren zonder uitgaven. Een expliciete tijdselectie krijgt geen opnieuw begonnen fonds of aan die periode toegerekende gebouwreserve; voor financiering geldt de volledige gebouwprognose. De oorspronkelijke planperiode en de gekozen rapportperiode zijn afzonderlijk zichtbaar. De contante waarde behoudt het oorspronkelijke peilmoment. De knop **Volledige planperiode** verwijdert het tijdfilter.

Rapportselecties omvatten gebouw, zone, bouwdeel, discipline, jaar, verdeelsleutel en individuele kostendrager. De jaarverdeling sluit per sleutel en deelnemer op centen terug naar de bestaande planning. Een kostendragerselectie verandert de gebouwplanning niet en krijgt geen gebouwreserve of onjuiste oppervlakte-/eenhedennoemer mee. De portefeuille blijft een geautoriseerde selectie van bestaande gebouwen en heeft ook een eigen PDF-export. CSV geeft de geselecteerde uitvoeringsregels terug en schermt spreadsheetformules in tekstvelden af.

Een vastgelegd rapport bewaart objectgegevens, volledige dossierrevisie, scenario, selectie, berekende gegevens, datum, gebruiker en de gebruikte fotobeelden in een onveranderlijke momentopname met SHA-256. Latere wijzigingen aan het dossier of het oorspronkelijke fotobestand wijzigen het rapport niet. Het label ‘vastgelegd’ is geen normcertificering.

### Foto’s bij gebreken

Het gebrekformulier koppelt een bestaande gebouwfoto en een eigen bijschrift. De fotobron is de bestaande private Office-documentopslag: alle documentcontexten moeten uitsluitend bij het gekozen gebouw horen. De opname controleert de huidige gebouwrechten, documentstatus, bestandssoort, opslagpad, bestandsgrootte en bronhash. De server leest nooit een door de browser opgegeven bestandspad. Deze module voegt geen afzonderlijke uploadopslag toe.

HTML en PDF bevatten het echte JPEG-beeld met bijschrift en gebrekcontext. De vastlegging bevriest de beeldbytes en bronhash; latere rapportlezing gebruikt die bewaarde bytes. Een concept vermeldt expliciet wanneer een gekoppelde foto niet beschikbaar is. Definitief vastleggen wordt in dat geval geweigerd, zodat geen stilzwijgend onvolledig rapport ontstaat. Oudere rapportmomentopnamen zonder bewaarde foto blijven leesbaar en melden dat alleen de fotoreferentie beschikbaar is.

De bestaande instelling `OFFICE_DOCUMENT_STORAGE_ROOT` blijft leidend. Bronbestanden zijn begrensd op 16 MB en 12 megapixels. Een RGB-JPEG kan rechtstreeks worden ingebed; de gedeelde beeldbewerking zet PNG, andere kleurmodellen of grotere JPEG-bestanden met GD om naar JPEG. Zonder beschikbare conversie verschijnt een gerichte melding. De bewaarde foto is maximaal 2 MiB; samen maximaal 5 MiB en 40 fotokoppelingen per rapport. Een kleinere rapportselectie is nodig als deze grenzen worden overschreden. JPEG-segmenten en scans worden gecontroleerd; afgebroken beelden worden ook zonder GD geweigerd.

## AI-vooropname en geadviseerde planjaren — aansluiting nog open

De gewenste keten is foto’s en gebouwgegevens → AI-voorstel → inhoudelijke beoordeling → vastgelegde onderhoudsmaatregelen → normale MJOP-doorrekening. Fotoherkenning moet zichtbare bouwdelen en mogelijke gebreken voorbereiden; niet waargenomen onderdelen blijven onbekend. Iedere voorgestelde bevinding hoort bij een concrete fotobron en gebouw-/zonecontext. Omvangmetingen, verborgen aantasting en officiële conditiebeoordelingen worden niet verzonnen.

Planadvies gebruikt het bouwjaar, materiaal, bekende vervangingsdatum of laatste onderhoudsjaar, type gebrek, door de inspecteur bevestigde conditie, gebruik/belasting, onderhoudshistorie en een herleidbare onderhoudscyclus of levensduurbron. Het bouwjaar is alleen een terugval wanneer de werkelijke leeftijd van het bouwdeel onbekend is; het mag de leeftijd van later vervangen onderdelen niet overschrijven. Ernstige of urgente gebreken kunnen uitvoering vóór de normale cyclus vereisen.

Per maatregel moet het voorstel het geadviseerde uitvoeringsjaar, technisch uiterste jaar, reden, gebruikte bronnen/aannames en ontbrekende informatie bevatten. Een conditiescore is geen vaste jaartalformule. De inspecteur kan ieder voorstel accepteren, aanpassen of afwijzen; het bestaande scenario- en financieel rekenmodel verwerkt pas de beoordeelde maatregel. Budgetspreiding mag de vastgestelde technische grens niet ongemerkt overschrijden.

De Office-test-bron bevat nu een opt-in fotoanalyse via de bestaande ondertekende `OfficeAiProposalClient` en `/v1/agent/propose`. Alleen een beheerder van het gekozen gebouw kan, met geldige sessie, CSRF, dossierrevisie en expliciete bevestiging, één bestaande gebouwfoto aanbieden. Het servergevalideerde beeld wordt opnieuw gecodeerd tot maximaal 18.000 bytes JPEG zonder bestandsmetadata; geen browser-URL of origineel bestand. De bestaande AI-service levert een gestructureerd concept van zichtbare bouwdelen, mogelijke gebreken, vervolgonderzoek en beperkingen, met bronfoto-ID, revisie en oorspronkelijke hash. De Office-server controleert de bron en rechten opnieuw voordat het resultaat wordt weergegeven. Geen automatische dossieropslag, conditie-, prijs- of planjaarvaststelling. De inspecteur neemt uitsluitend gecontroleerde bevindingen over in bestaande formulieren met revisiehistorie.

De nieuwe functie blijft standaard uit: `OFFICE_TEST_AI_MAINTENANCE_PHOTO_ENABLED` op Office-test en `OFFICE_AGENT_MAINTENANCE_PHOTO_ENABLED` op de centrale Worker zijn aanvullend vereist naast de bestaande AI-voorstelflags. Activering vereist een bevoegde configuratiewijziging, een goedgekeurde provider-/privacycontrole en een ingelogde proef met fictief beeld. De bestaande provider, HMAC, replay- en gebruikslimieten worden hergebruikt. Een verkleinde foto kan herkenbare personen of vertrouwelijke gegevens bevatten; de gebruiker dient uitsluitend geschikte beelden aan te bieden. Geen live providerproef of automatische planjaarvoorstellen zijn bevestigd. De privé-rekenmodule blijft zonder actieve AI-fotoanalyse.

Bronnen: [NEN-achtergrond conditiemeting](https://www.nen.nl/bouw/beheer-en-onderhoud/conditiemeting/achtergrond-conditiemeting) en [beeldanalyse en modelbeperkingen](https://developers.openai.com/api/docs/guides/images-vision). De toepassing van deze bronnen op de voorgestelde CompanyControl-werkstroom is een ontwerpkeuze; de volledige AI-keten is nog niet live beproefd.

## Privéwerkversie met lokale inspectie en rekenmodule

De afzonderlijke privéwerkversie bevat een werkende JavaScript-rekenkern met dezelfde gevalideerde financiële en planningsregels als de PHP-module. De standaardgegevens zijn fictief. De gebruiker kan onder **Inspectie → Nieuwe inspectie** een leeg concept starten met gebouwgegevens, bekend bouwjaar, inspectiedatum en inspecteur. Bouwdelen, bevindingen, handmatig bevestigde conditie en foto’s worden expliciet geregistreerd. Vanuit het bouwdeel of gebrek wordt een gekoppelde onderhoudsmaatregel klaargezet; de gebruiker bepaalt de raming, eerste uitvoering, cyclus en technische grens.

**Berekenen** verwerkt bewerkbare ramingen, hoeveelheden, factoren, scenario’s, verdeelgewichten en financieringsaannames. Alle tabbladen en het actuele afdrukrapport volgen de laatst geldige berekening. Ongeldige invoer en ongeldige import vervangen het geldige concept niet. De benodigde vaste jaarstorting wordt bij presentatie naar boven afgerond. Een gewijzigde raming kan in een budgetscenario de uitvoeringsspreiding binnen de technische grenzen veranderen.

Conceptdownload en import bewaren gebouw- en inspectiemetadata, het volledige dossier, gekoppelde gebrekfoto’s met bijschrift, afrondingskeuze en rapportselectie. De gebruiker downloadt het concept zelf; er is geen automatische dossieropslag. Een nieuw leeg concept vervangt het bestaande pas na de expliciete startactie. Lokale gebrekfoto’s zijn begrensd tot 20 JPEG/PNG-beelden, 5 MiB per beeld, 15 MiB samen, 40 megapixels en 12.000 pixels per zijde. Externe beeld-URL’s en SVG zijn niet toegestaan. Deze lokale beelden zijn nog geen geautoriseerde Office-documenten.

De browserproef omvatte een nieuwe inspectie, bouwdeel en gebrek, foto en bijschrift, gekoppelde maatregel, twee factoren, herhaalde uitvoeringen, presentatieafronding, periodekeuze, foutbehoud, actueel rapport en een download/import-herstel na gewijzigde prijsinvoer. De drie vaste PDF’s zijn uitsluitend opmaakvoorbeelden. Het afdrukrapport **Rapport huidige berekening** gebruikt de eigen actuele invoer. De privéwerkversie is geen centrale Office- of VPS-activering en bevat geen actieve AI-fotoanalyse.

## Opslag, rechten en grenzen

De nieuwe tabellen zijn uitsluitend additief: `office_maintenance_dossiers`, `office_maintenance_revisions` en `office_maintenance_reports`. Installatie loopt via de bestaande migratierunner of de afzonderlijk bevoegde bestaande VPS-beheerroute. HTTP-verzoeken voeren nooit DDL uit. De bestaande migratieregistratie bewaakt checksums. Zie [activering en acceptatie](OFFICE_MAINTENANCE_ACTIVATION.md).

Lezen vereist een actieve Office-gebruiker met projectlidmaatschap of een bestaande gebouwregistertoekenning. Schrijven vereist projectbeheer, of gebouwregistertoekenning met bestaande CRM-schrijfbevoegdheid. Iedere opslag controleert opnieuw de serverrechten, sessiegebonden CSRF, verwachte revisie, binnen het gebouw geldige bronverwijzingen en de berekenbaarheid van alle scenario’s. Mutatie en historie worden in één transactie opgeslagen. Oude revisies worden hersteld als een nieuwe revisie.

De formulieren bevatten een eindmarker en scenario’s een verwacht regelaantal, zodat onvolledig ontvangen grote formulieren niet stilzwijgend gegevens verliezen. De route is beperkt tot Office-test; website en productie zijn niet aangepast.

## Bewijs en vrijgave

- `OfficeMaintenancePlanTest.php`: normregistratiegrenzen, scenario’s, centen, indexering, btw, technische grenzen, fonds en deelrapporten.
- `OfficeMaintenanceRepositoryTest.php`: schema, toegangscontrole, atomaire historie, revisieconflicten, rapportintegriteit, herstel en portefeuilleberekening.
- `OfficeMaintenanceReportTest.php`: echte grafieken/PDF, lange tabellen, escape, selectie, formulierherstel en schermen.
- `OfficeMaintenanceYearMatrixTest.php`: doorlopende jaarassen van 15, 30 en 60 jaar, herhalingen, jaarlijkse aansluitingen, kostendragers, scenariojaren en onbekende portefeuillegegevens.
- `OfficeMaintenancePhotosTest.php`: private gebouwdocumentrechten, bron- en beeldintegriteit, JPEG-structuur, begrenzing en onveranderlijke foto’s.
- `scripts/ci/test_office_maintenance_http.py`: echte endpoint-/sessieketen met fictieve gegevens in tijdelijke opslag.

Deze controles zijn opgenomen in de bestaande centrale bronpoort. Lokale fixtures, bronpoort, VPS-bronuitrol, schema-activering en ingelogde Office-test-acceptatie zijn afzonderlijke bewijsniveaus. Een geslaagde bronuitrol betekent niet dat het nieuwe schema al op de VPS is geïnstalleerd.

### Kennisbibliotheek in Inspectie

De inspectiematrix biedt een inklapbare, uitsluitend lezende kenniswerkplek. Kies expliciet een gekoppeld project en het domein Inspectie of Bouwtechniek; alleen actuele onafhankelijk goedgekeurde bronrevisies worden getoond. Zowel gebouw- als project-/kennisrechten zijn vereist. Broninzage controleert ID, revisie en SHA-256 opnieuw; ingetrokken kennis wordt niet vervangen door een oudere versie. De werkplek gebruikt de bestaande kennisflags en opslag, zonder externe AI-aanvraag of dossierwijziging. Inhoudelijke vulling en automatisch maatregel-/planjaaradvies blijven afzonderlijke vervolgstappen.

### Automatisch ingevulde rapportteksten

Bij concept en rapportvastlegging genereert de bestaande MJOP-rapportketen Nederlandstalige inleiding, technische beoordeling, bevindingen en prioriteiten, onderhoudsstrategie, financiële samenvatting en vervolgadvies uit de geselecteerde dossierrevisie en het berekende plan. Onbekende inspectiegegevens, ontbrekende ramingen en beperkte fondsselecties blijven zichtbaar. De tekst wordt als versie 1 in dezelfde onveranderlijke rapportmomentopname opgeslagen en door HTML en PDF identiek gebruikt. Eerdere uitgegeven rapporten zonder tekst blijven ongewijzigd. Geen externe AI, normscore of ongefundeerde conclusie. CSV blijft een planningsexport.

### Brononderbouwd onderhoudsadvies (concept)

Vanuit een nieuwe maatregel in de inspectiematrix kan een expliciet geselecteerde goedgekeurde kennisbron een onderhoudsadvies opleveren. Alleen JSON met schema `mjop_advice_v1` is rekenbaar: `classification`, `defect_code` (null voor preventief), `material`, `description`, `kind`, `cycle_years`, `cycle_basis` (maintenance/installation), `building_year_fallback` (boolean), `unit`, optioneel `unit_cost_cents` (exclusief btw) en `price_year` samen. De code en materiaaltoepassing moeten passen; de inspecteur bevestigt toepasselijkheid. De bron moet onafhankelijk goedgekeurd zijn in het bestaande kennismodel. Vrije tekst is alleen naslag. Het bekende referentiejaar plus cyclus geeft een advies, begrensd door een bestaande technische uiterste termijn; kritiek risico verlangt onmiddellijke beoordeling. Verstreken termijnen blijven zichtbaar. Een bouwjaar is alleen een expliciet toegestane terugval. Geen bronjaar of passende prijs betekent onbekend, geen fictieve nul. Alleen bronprijzen op hetzelfde dossierprijspeil worden getoond. Geen automatische opslag, AI-verzending, nieuwe tabel of officiële normscore; de bestaande maatregel- en rekenketen blijft leidend. Bronvulling en definitieve verwerking zijn afzonderlijke vervolgstappen.

### Rapporttekstredacteur

De bestaande rapportselectie opent een redacteur met zes hoofdstukken. De automatisch berekende bronalinea’s blijven intact; per hoofdstuk kan de inspecteur een afzonderlijke toelichting schrijven. De tekst is gekoppeld aan gebouw, scenario, scope, revisie en bronhash; concept HTML/PDF schrijft niets en vastlegging bewaart de gecontroleerde tekst en verantwoordelijke bij de bestaande onveranderlijke snapshot. De lezer heeft geen schrijfrechten. Geen extra opslag of productieactie.

Optionele AI-tekstvoorstellen per hoofdstuk gebruiken de bestaande ondertekende voorstelroute (Office `OFFICE_TEST_AI_MAINTENANCE_TEXT_ENABLED` en Worker `OFFICE_AGENT_MAINTENANCE_TEXT_ENABLED`, standaard uit). De inspecteur geeft per aanvraag toestemming; alleen gekozen tekst gaat naar de provider. Het afzonderlijke voorstel verandert niets totdat de inspecteur het handmatig overneemt en de toelichting controleert. Geen automatische acceptatie.

### Onderhoudskennis invoeren

Bevoegde gebouw- én projectbeheerders met expliciet kennisaanmaakrecht kunnen vanuit Inspectie een gestructureerde onderhoudsregel als concept opslaan in het bestaande projectkennismodel. Classificatie, materiaal, gebrekcode indien van toepassing, maatregel, cyclus, referentiedatum, terugval en bron zijn expliciet. Eenheidsprijs en prijspeil zijn samen optioneel; exacte centen worden bewaard. Geen fictieve prijs, normscore of automatische goedkeuring. Concepten zijn uitgesloten van advies totdat onafhankelijk goedgekeurd via de bestaande kennisworkflow. Geen wijziging aan het onderhoudsdossier. Inhoudelijke bronvulling en live acceptatie blijven open.


### Onafhankelijke beoordeling van onderhoudskennis

Open in Office-test **Kennis & kwaliteit → AI & Kennismodel**. Kies een toegankelijk project en het kennisgebied Inspectie en advies of Materialen en bouwtechniek. Open de revisiehistorie van de conceptregel; de actuele inhoud, bron, auteur, onderhoudscyclus, eenheidsraming (indien bekend), prijspeil en SHA-256 zijn zichtbaar. Alleen een andere actieve gebruiker met bestaand projectleesrecht en `ai_knowledge` lees- en reviewrecht kan de actuele exacte revisie goedkeuren. De auteur kan niet zelf goedkeuren; ontbrekende/ingetrokken rechten, vreemde oorsprong, veranderde hash en achterhaalde revisie worden geweigerd. Goedgekeurde bron opnieuw selecteren vanuit de MJOP-kennisbibliotheek; de bestaande advies-/maatregelketen blijft leidend. De beoordelingsroute is uitsluitend Office-test en gebruikt de bestaande kennis- en native-projectflags. Geen nieuwe tabel, geen externe AI-aanroep, geen automatische goedkeuring. Bevoegde schema-/flagcontrole en echte ingelogde proef met twee verschillende testgebruikers blijven afzonderlijke vrijgavevoorwaarden; zie ook PR #2413. De nieuwe werkplek bevat vooralsnog geen eigen revisie-/intrekformulier; de bestaande opslag ondersteunt deze handelingen.


### Kennis intrekken en direct vanuit MJOP beheren

In de geselecteerde kennisbibliotheek opent **Kennis beoordelen en beheren** het bestaande centrale kennismodel in een nieuw tabblad, met hetzelfde project en domein. Na conceptopslag worden concepten gefilterd. Een bevoegde projectbeheerder met lees- en intrekrecht kan de actuele bronrevisie expliciet intrekken met een reden. De sessie, actie, project, domein, revisie, status en inhoudshash worden gecontroleerd; oude formulieren of ingetrokken rechten worden geweigerd. De bron verdwijnt uit nieuwe adviezen; originele inhoud, revisiehistorie en eerdere rapportmomentopnamen blijven behouden. Geen nieuwe tabel, automatische provideractie of wijziging van het onderhoudsdossier. De mogelijkheid om een gestructureerde bestaande bron te reviseren vanuit het beheerscherm volgt afzonderlijk.


### Private bronbibliotheken (historische NEN en MY REV)

De nieuwe lezer verwacht de drie aparte, door de beheerder voor intern gebruik toegestane XLSX-bronnen in de **bestaande private documentroot**, in de map `mjop-reference`: `building-parts.xlsx` (NEN 2767-2:2008 bouwdeelcodes), `defects.xlsx` (NEN 2767-2:2008 gebreken) en `activities.xlsx` (MY REV). Geen bronbestand in GitHub of de publieke webroot. Verifieer via de read-only CLI `php deployment/vps/maintenance-reference-check.php <private-root>` als bevoegde niet-root gebruiker, met de uitgeleverde code. Vergelijk tellingen en SHA-256 met de lokaal gecontroleerde originelen. Alleen de bestaande bevoegde FPM-beheerroute mag daarna `OFFICE_TEST_MJOP_REFERENCE_ENABLED=enabled` op Office-test zetten; bronuitrol activeert de vlag niet. De drie bestanden zijn samen één private bronnenset; vervang ze niet tijdens gebruik. Bij ongeldige of ontbrekende bron blijft handmatige MJOP-registratie werken.

In Inspectie, Gebreken en Maatregelen zoekt de beheerder op code of omschrijving en neemt een bronregel over als nieuw bewerkbaar concept. Het fysieke bouwdeel heeft een eigen lokale unieke code. Gebreken worden op exacte classificatie en expliciete categorie gekoppeld. Activiteiten worden alleen op exacte code (punten verwijderd, voorloopnullen behouden) automatisch als passend getoond; afwijkende broncodes vragen expliciete handmatige zoekkeuze. Broncoderingen voor ernst/intensiteit/omvang, BTW-code en onbekend prijspeil zijn geen vastgestelde waarden. Een broncyclus is slechts een te beoordelen voorstel; prijs, BTW, risicobeoordeling en uitvoeringsjaar worden niet ingevuld. De bestaande dossier-POST, rechten en revisies blijven de enige opslagroute. De historische NEN 2767-2:2008 werd op 1 december 2025 vervangen door NEN 2767-2:2025; bron: https://www.nen.nl/nen-2767-2-2025-nl-344679. De bronbestanden bevatten geen geverifieerde actuele NEN-conditiematrix of risicoprioriteitstabel. Geen normscore of prioriteit afleiden uit deze import.


### Conditie, risico en prioriteit

Onder Inspectie staat een afzonderlijke beleidsmatrix met bevestigde condities 1–6 en onbekend, afgezet tegen het hoogste geregistreerde gebrekrisico per bouwdeel. Elk bouwdeel telt eenmaal; geen gebrek is niet hetzelfde als laag risico. De prioriteitenlijst sorteert geregistreerde gebreken op kritiek/hoog/middel/laag en binnen die groep op vastgelegd technisch uiterste jaar. Onbekend blijft onbekend, en de aanwezigheid van een maatregel wordt apart getoond. Geen automatische NEN-score, afgeleide risicocategorie of wijziging van de jaarplanning. Bij een bronactiviteit gekozen vanuit een specifieke gebrekregel blijft de koppeling aan dat gebrek behouden; server-side controleert de adapter dat dit hetzelfde fysieke bouwdeel is. Lege raming en btw mogen niet ongemerkt nul worden.

## Vastgesteld functioneel eindbeeld MJOP en DMJOP (12 december 2026)

Eén gebouwgebonden dataset en werkbank. Vraaggestuurde MJOP/DMJOP-intake; vóór inspectie per opdrachtgever een beleidsprofiel met zeven drie aaneengesloten RI-posities op 1–9, PRI 1–4 afzonderlijk, herbruikbare sjablonen. Technische observaties (conditie 1–6, gebreken, foto's, aspecten) blijven onafhankelijk van beleid. Bewaar berekende en handmatig gemotiveerde RI/PRI en gebruikte beleidsversie; bestaande veiligheid en technische deadlines blijven leidend. Geen normatieve NEN-tabel of automatische normscore claimen.

Vervolgketen: integrale bouwdeelwerkplek; technisch adviesjaar en uiterste termijn met onderbouwing; oorspronkelijke technische nulmeting bewaren; optimalisatie door clustering op zone, steiger, bouwplaats, discipline en uitvoerbaarheid; expliciete kostenvergelijking op gelijk prijspeil, gevolgen voor restlevensduur en cycli, verschuivingsmotivatie, menselijke goedkeuring. Managementsamenvatting verklaart keuzes en geraamde besparingen. DMJOP gebruikt dezelfde data met onderbouwde energetische nulmeting en besparing uitsluitend in procenten (geen geldbedragen), samenhang tussen maatregelen, investeringsmeerprijs, opdrachtgevergebonden afschrijvingsbeleid en actuele RVO-regelingen met voorwaarden, bron, peildatum, onzekerheid en status. Potentiële subsidie niet als toegekend rekenen. Rapportagestudio maakt professionele MJOP/DMJOP-rapporten met foto's, matrix, grafieken, scenariovergelijking, kosten en motivaties uit vastgelegde brondata, revisiecontrole, PDF, goedkeuring, verzending en archief. Uitvoering en nacalculatie voeden het gebouwendossier en beoordeelde kennis terug.

Eerste implementatie in #2433: gebouwgebonden beleidsversies in bestaande dossieropslag, draagbare sjablooncode (nog geen centrale opdrachtgeverbibliotheek), RI/PRI per gebrek, expliciete herbeoordeling, matrix met muis en toetsenbord. Nog geen nieuwe planjaarberekening, optimalisatie, energiemodel, afschrijving, subsidie- of rapportverzendketen. Geen DDL, externe provider of productieactie.

Aanvulling #2433: geïntegreerde bouwdeelselectie met gekoppelde foto's, gebreken, RI/PRI, maatregelen en gekozen planjaren; zeven hoofdtabs, financiële subnavigatie en oude formulier-/bibliotheeklinks behouden. RI/PRI-matrix en beoordeelde afwijkingen komen vanuit de immutable rapportdata in HTML/PDF en feitelijke managementtekst. Geen nieuwe planjaarberekening of automatische verschuiving.

## Technisch planjaar en clusteroptimalisatie – volgende functionele batch

Expliciete, optionele planjaarregels in versievaste beleidsprofielen (6 conditietermijnen, 9 RI-termijnen, 4 PRI-termijnen, bron); kortste termijn vanaf inspectiedatum, technische bovengrens en kritiek risico leidend. Alleen actuele bevestigde conditie en RI/PRI leveren een voorstel; expliciete bevestiging, afwijkingsmotivering en bronfingerprint; bronwijziging signaleert herbeoordeling. Geen standaard normtermijnen.

Planning kan een afzonderlijk clusterscenario vastleggen met 2–6 maatregelen in dezelfde zone, originele kostenposten steiger en bouwplaats en gezamenlijke kosten, prijspeil, technische en levensduurafweging. De rekenkern verdeelt gecombineerde kosten exact in centen, past besparing vóór factoren/index/btw uitsluitend bij de eerste gecombineerde uitvoering toe en laat basis en cyclusinterval ongemoeid. Herhaalde planjaren en totale horizonvergelijking blijven zichtbaar. Gewijzigde bron deactiveert optimalisatie. Kritieke/achterstallige maatregelen en uitstel voorbij technische grens geweigerd. Eén cluster per alternatief scenario; automatische clusterherkenning, meerdere clusters in één scenario, aparte akkoordworkflow en DMJOP-vervolgfuncties nog open. Bestaande HTML/PDF en managementnarratief nemen vastgelegde planjaar- en clusterbesluiten over. Geen DDL of productie.

Vervolg: read-only combinatiekansen binnen dezelfde bekende uitvoeringszone en maximaal twee jaar spreiding (bewuste eerste productkeuze); vroegste basisjaar, geen geschatte besparing en geen automatische opslag. De beheerder selecteert en bevestigt de kostenopbouw. Uitgebreide directe kostenvergelijking, huidige planhorizonvergelijking en verouderingssignalen. Eén cluster per alternatief scenario blijft de begrenzing.

## DMJOP energieprestatie en afschrijving – eerste bronimplementatie

Financieel → Verduurzaming is zichtbaar bij een actief DMJOP-profiel. Per alternatief scenario wordt één gecombineerde, door een deskundige aangeleverde jaarlijkse energieberekening vastgelegd: nulmeting en modeljaar, bron voor beide, dezelfde energieafbakening, methodiek, interactie van maatregelen en onzekerheidsmarge in procentpunten. De rekenkern bepaalt het verschil in procenten (ook stijgend verbruik blijft zichtbaar); geen optelling van maatregelpercentages, geen energiegeld, geen standaard 0% bij onbekende bron. De scenariovergelijking toont de nulmeting naast het resultaat. Materiële bronwijzigingen vragen herbeoordeling. Geen eigen energetische simulatie of tijdreeks in deze eerste versie.

Per maatregel in een alternatief scenario kan expliciet een lineair, volledig-jaar afschrijvingsbeleid worden vastgelegd met aanschafgrondslag, restwaarde, bron, technische en economische levensduur. Startjaar moet overeenkomen met de eerste geplande uitvoering. Alle centen sluiten exact; wijziging bron deactiveert de actuele staat, eerdere dossierrevisies blijven behouden. Afschrijving is geen onderhoudsuitgave of reservering; geen automatische subsidieaftrek. HTML/PDF en managementtekst tonen bevroren planinformatie alleen voor volledig gebouw. Geen tweede gegevensopslag, nieuwe tabel of productieactie. Unit- en HTTP-regressies toegevoegd, vrijgave na CI en echte Office-test-acceptatie. Energie-tijdreeks, centrale afschrijvingssjablonen, aparte investeringsmeerprijs en RVO-bibliotheek/subsidies volgen.

## RVO-bronwijzer en netto investeringen – eerste bronimplementatie

Financieel → Subsidies verschijnt alleen bij DMJOP. De vaste versieerbare bronwijzer verwijst naar officiële RVO-pagina's voor SVVE-maatregelen, SVVE-onderzoek/DMJOP-advies, SVOH, ISDE, DUMAVA en EIA. Bronpagina en controlepeildatum zijn zichtbaar. De regeling- en tariefvoorwaarden verschillen per aanvraagjaar en doelgroep; deze verwijzingen zijn geen automatische geschiktheidstoets of gegarandeerd budget. De actuele specifieke bronrevisie, peildatum, aanvrager/technische voorwaarden, cumulatie, aanvraag-/meldingsdeadline en planjaarmotivatie worden bij elke beoordeling expliciet geregistreerd. Geen tarieven of bedragen vooraf ingevuld. Vaste, procentuele en eenheidstarieven worden uit expliciet onderbouwde invoer tot het vastgelegde maximum en de subsidiabele grondslag berekend. EIA registreert alleen fiscale aftrek, nooit kasontvangst. De SVVE-adviesbron is zichtbaar maar advieskosten staan buiten de uitvoeringsraming; aparte beoordeling van adviesfacturen volgt.

Per alternatief scenario en maatregel één financieringsbeoordeling gekoppeld aan de daadwerkelijk eerste geplande uitvoering en haar prijs-/btw-basis. Het reguliere alternatief moet op dezelfde grondslag zijn geraamd; de meer-/minderinvestering is het verschil. Potentiële en aangevraagde bedragen worden uitsluitend in een uitdrukkelijk voorwaardelijk nettoperspectief meegenomen; toegekende bedragen vereisen beschikking, ontvangen bedragen bewijs. Ontvangst is onderdeel van toekenning, geen tweede aftrek. EIA-verklaring is geen garantie over belastingaanslag. Eén regeling per maatregel; dubbele aanvraag-, beschikking- of ontvangstverwijzingen per scenario geweigerd. Geen multi-regelingcumulatie of toerekening van één beschikking over meerdere maatregelen in deze versie. Vervanging van een actieve aangevraagde/toegekende regeling door een andere wordt geweigerd. Materiële bronwijziging sluit verouderde ramingen uit de nettovergelijking; historische revisies blijven. Hercontrole-indicatie 90 dagen na vastgelegde bronpeildatum (productkeuze, geen wettelijke termijn); uitvoering na regelingsjaar en termijnen vóór uitvoeringsjaar worden gesignaleerd. Geen automatische planjaarwijziging, subsidieverzending, DDL, reserverings-/kasstroomwijziging of productieactie. Alleen volledige gebouwscope; vergelijking betreft uitsluitend onderzochte eerste uitvoeringen, niet de totale planhorizon. HTML/PDF en managementtekst uit bevroren planinformatie. PHP- en HTTP-regressies toegevoegd; CI, review, merge en echte Office-test-acceptatie vereist.

## Professionele rapportage en bytevast PDF-archief

De bestaande gebouwrapporten krijgen een herkenbaar MJOP-/DMJOP-voorblad, compacte managementsamenvatting uit de geselecteerde bronmomentopname en een echte inhoudsopgave. HTML heeft directe hoofdstukankers; de PDF-inhoudsopgave verwijst naar de daadwerkelijk opgebouwde pagina's, inclusief A3-jaarmatrices en conditionele financiële/DMJOP-hoofdstukken. De energievergelijking visualiseert uitsluitend de vastgelegde modeluitkomst tegenover de nulmeting (100%); onbekende of verouderde bronnen leveren geen grafiek met fictieve nullen. Bestaande foto’s, risicobeoordeling, jaarplanning, kostenfactoren, kapitalisatie en managementteksten blijven behouden.

Optionele interne bytevaste PDF-archivering: uitsluitend Office-test, `OFFICE_TEST_MJOP_PDF_ARCHIVE_ENABLED=enabled` na bevoegde acceptatie van bestaande private documentroot en documentregister. Bij vastleggen wordt één PDF uit de immutable snapshot opgebouwd en geregistreerd met `OfficePrivateFileStorage`, `OfficeDocumentRegistry`, bron `maintenance_report_pdf` en exclusieve duurzame gebouwcontext. De PDF-hash, grootte en document-ID worden in dezelfde bestaande snapshot/SQL-transactie bewaard. Een fout verhindert rapportvastlegging; een niet-geregistreerd content-addressed origineel kan achterblijven bij rollback. Lezen controleert reporthash, gebouw-ACL, exacte bron/documentkoppeling, exclusieve context, bestandshash en grootte; ontbrekende/gewijzigde bestanden worden niet ongemerkt opnieuw gegenereerd. Oudere snapshot-only versies blijven leesbaar en worden expliciet onderscheiden. Geen DDL of nieuw rapportregister. Vlag standaard uit; nieuwe bron- en MariaDB-regressies moeten slagen voordat activering mogelijk is.

Externe goedkeuring, formele uitgifte en verzending zijn nadrukkelijk niet gerealiseerd door deze archivering. De bestaande centrale rapportgoedkeuring en uitgifteschema’s zijn projectgebonden (SQL contextrestrictie); de bestaande maildienst kan alleen uitgegeven offerte-PDF's als gecontroleerde bijlage verwerken. Voor gebouwrapporten moet eerst de centrale goedkeurings-/uitgiftegrens veilig worden uitgebreid en moet de maildienst de exacte goedgekeurde documenthash plus verzendbewijs kunnen borgen. Geen kunstmatige projectkoppeling, lokale tweede goedkeuringsdatabase of ongeteste e-mailverzending.
