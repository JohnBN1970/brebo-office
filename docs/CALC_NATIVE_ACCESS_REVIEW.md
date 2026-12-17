# Native .calc: afgeschermde bronreview

Vervolg op #2397. Lees historische Access/Jet-bestanden rechtstreeks met een
vertrouwde, lokaal geïnstalleerde MDB Tools-reader. Dit is uitsluitend
bronreview, geen import in Office.

## Uitvoeren

Gebruik Linux, Python 3.9+ en MDB Tools (mdb-tables, mdb-schema, mdb-count,
mdb-export). Draai als gewone gebruiker op een afzonderlijke offline werkplek,
niet op de webserver of als root. Gebruik een private directory buiten Git,
de webroot en externe synchronisatie, bij voorkeur versleutelde opslag.

    umask 077
    mkdir -m 700 "$HOME/calc-review"
    python3 scripts/calc/import_access_preview.py "/private/voorbeeld.calc" \
      --output "$HOME/calc-review/bron-01"

De outputdirectory mag niet bestaan. De tool bewaart een private bronkopie,
SHA-256, schema-inventaris en ruwe exports per tabel met recordaantalcontrole.
Het oorspronkelijke bestand blijft ongewijzigd. De terminal toont geen
klantgegevens. Bij fouten wordt de onvolledige uitvoer verwijderd.

Open raw-csv niet in Excel; velden zijn onbetrouwbare tekst. Schema-uitvoer
nooit als SQL uitvoeren. Linked tables en saved queries niet uitvoeren.
De readeruitvoer is niet bewezen verliesloos: controleer veldtypen, Currency,
precisie, null-marker, memo's, datums, formules, relaties en totalen tegen het
origineel. Geen echte klantbestanden in CI of Git.

Synthetische contracttest: python3 scripts/ci/test_calc_access_preview.py
MDB Tools documentatie: https://manpages.debian.org/trixie/mdbtools/mdb-export.1.en.html

Volgende stap: echte bronreview en een versievaste mapping naar bestaande
canonieke Calc-opslag met alle afgesproken kostencomponenten, hoofdstukken,
paragrafen, recepten, normen, uren, tarieven, commerciële instellingen, btw
en onbekende bronvelden. Exacte financiële reconciliatie, rechten,
duplicaatcontrole, versiebeheer en expliciete atomaire importbevestiging.
Geen automatische prijs-/normwijziging.


## Bulkarchieven en beoogde uploadcapaciteit

Dezelfde bronreview kan een groot ZIP- of TAR-archief (ook TAR.GZ/TGZ,
TAR.BZ2, TAR.XZ) met oorspronkelijke projectmappen verwerken:

    umask 077
    mkdir -m 700 "$HOME/calc-bulk-review"
    python3 scripts/calc/import_access_archive.py "/private/calculaties.zip" \
      --workspace "$HOME/calc-bulk-review"

Voorlopige technische bovengrenzen: 10 GiB per archief, 50 GiB private
reviewopslag per geautoriseerde importscope, 5 GiB extra vrije schijfruimte,
maximaal 20.000 archiefitems / 5.000 .calc-bestanden, maximaal 100 GiB
gedeclareerde uitgepakte omvang. De bestaande grens van 64 MiB per individueel
.calc-bestand en de bestaande bronreviewlimieten blijven gelden. Meerdere
archieven kunnen in dezelfde private scope worden verwerkt. Dit is geen
toezegging dat de VPS daadwerkelijk deze capaciteit vrij heeft.

Verwerking streamt één bron tegelijk; geen willekeurige archiefpaden,
symlinks, hardlinks of bijzondere bestanden uitpakken. Bronbestanden en
reviewresultaten zijn privé. Exact identieke bytes worden binnen dezelfde
geautoriseerde werkruimte herkend via SHA-256; bestaande reviews opnieuw
gecontroleerd vóór hergebruik. Bij een onderbreking blijven afgeronde
bronreviews beschikbaar. Een nieuw archief kan eerdere bronnen hergebruiken.
De private batchmanifesten bevatten per bestand de status, grootte en hash.
Een onleesbaar .calc-bestand blokkeert niet de andere bronnen; een structureel
onveilig archief, ontoereikende ruimte of ontbrekende reader blokkeert de batch.
Bewaar het originele archief apart en verander het niet tijdens verwerking.

De toekomstige webupload in Calc Beheer moet dezelfde 10 GiB-cap als
initiële bovengrens gebruiken, uploaden in hervatbare chunks (bijvoorbeeld
16 MiB), vooraf server-side ruimte/quota reserveren, per chunk en volledige
bronhash verifiëren en na ontvangst afzonderlijk laten beoordelen. Beheer-
autorisatie, scope-isolatie, CSRF, vervaldatum, limieten voor gelijktijdige
uploads en gecontroleerde opschoning zijn verplicht. Geen directe globale
verhoging van PHP/nginx-uploadlimieten, geen webrootopslag en geen
rechtstreekse AI-providerupload. Eerst echte VPS-capaciteit vaststellen.
Deze batch implementeert de **offline archiefverwerking**, niet de
webupload, native mapping of vrijgave van kennis.


## Integraal historisch dossier — mapcontext en documenten

De opdrachtgever wil ook offerteaanvragen, tekeningen, bestekken, offertes,
opdrachten en andere documenten uit dezelfde ZIP/TAR benutten om complete
historische dossiers te reconstrueren. De archiefreview inventariseert nu
alle reguliere bestanden en de oorspronkelijke mapboom, niet alleen .calc.
Iedere leesbare bron krijgt een SHA-256; identieke inhoud kan binnen de batch
worden herkend zonder afzonderlijke dossiercontexten samen te voegen.
De originele archiefbron moet beschikbaar blijven: niet-Calc-documenten
worden nog niet apart opgeslagen of in Office gekoppeld. Geneste archieven
worden gemarkeerd, niet recursief uitgepakt.

    python3 scripts/calc/import_access_archive.py "/private/projecten.zip" \
      --workspace "$HOME/calc-bulk-review" --inventory-only

De inventarisatiemodus werkt ook zonder MDB Tools en bewaart een afzonderlijk
privémanifest, zonder eerdere volledige Calc-review te overschrijven.
Mapnamen, bestandsnamen en extensies leveren uitsluitend classificatie- en
projectgroeperingsvoorstellen. Onbekende en tegenstrijdige aanwijzingen
blijven ter beoordeling; jaartallen en generieke archiefmappen zijn geen
projectidentiteit. Geen inhoudelijke documentinterpretatie, BAG-adres,
gebouwidentiteit, relatie, opdrachtstatus of calculatiegoedkeuring afleiden
uit bestandsnamen. Echte inhoudsanalyse is een vervolgstap.

Beoogde logische structuur per dossier (digitale links in Office, niet
fysiek hernoemen of verplaatsen van de bron):

- Aanvraag en correspondentie (CRM / Deal / historische status).
- Gebouwen, adres-/blokgegevens, tekeningen, bestekken en inspecties.
- Calculaties, offertes en aantoonbare opdrachtbevestigingen.
- Werkvoorbereiding, planning, inkoop en uitvoering.
- Rapportage, oplevering, garanties en financiële documenten.

De volgende inhoudelijke beoordelingslaag moet adres-/gebouwvoorstellen uit
documenten met paginaverwijzing en bronrevisie vergelijken met bestaande
gebouwrecords (BAG/PDOK of Belgische adresbron), relaties en CRM-/projectdata.
Eén project kan meerdere gebouwen betreffen en één gebouw meerdere
projecten. Bij exact geverifieerde identiteit bestaande records koppelen;
bij unieke nieuwe identiteit gecontroleerd laten aanmaken via bestaande
OfficeBuildingCreateService, CRM-/projectservices en
OfficeProjectDocumentService. Bij conflict, gebrek aan rechten of
ontbrekende gegevens een beoordelingspunt aanmaken. Geen automatisch
actief project, nieuwe factuur, opdracht of kennisgoedkeuring uit een
historische map. Eerst dry-run met aantallen, onderbouwing, doublures,
nieuwe/te koppelen records en onzekerheden; expliciete batchbevestiging,
revisie-/ACL-/hashcontrole, idempotentie en audit voor daadwerkelijke
canonieke verwerking. Geen parallel gebouw- of documentregister.

De nieuwe dossierinventaris is alleen-lezen en gebruikt geen AI-provider.
De echte documentinhoud, automatische gebouwherkenning en het
goedgekeurd aanmaken/koppelen zijn nog niet gerealiseerd.


## Beheer: archief eerst, API-koppelingen later

Onder Instellingen / API & Integraties staat de centrale Office-test-ingang
`/office-test/instellingen/integraties`. De bestaande sitebeheerderstoegang
en testdatabasegrens zijn verplicht. Microsoft 365 en Zoho WorkDrive zijn
uitsluitend niet-actieve bronopties; geen OAuth-configuratie, tokens, externe
requests of nieuwe providerregisters in deze batch.

De private uploadontvangst ondersteunt 8 MiB-delen, een SHA-256 per deel,
sequentiële offsets, veilige herhaling, controle van eerder ontvangen delen
bij hervatten, maximaal 10 GiB per bestand en 50 GiB gereserveerd per
sitebeheerder. Eén globale opslaglock bewaakt gelijktijdige reserveringen;
minimaal 5 GiB vrij plus een kleine werkbuffer blijft gereserveerd. De
ontvangstmap moet vooraf door bevoegd serverbeheer zijn ingericht buiten
webroot en release, eigendom van de uitvoerende gebruiker, mode 0700.
De API retourneert geen fysieke paden. Ontvangen bytes blijven ongewijzigd
in een private staging-job en zijn **niet** automatisch geïmporteerd.
De volledige hash en archief-/inhoudcontrole blijven een aparte workerstap.
Alleen onvolledige uploads kunnen via het scherm worden geannuleerd.
Ontvangen archieven en reserveringen vragen een gecontroleerd
bewaar-/opruimproces. Geen automatische verwijdering van ontvangen brondata.

Vrijgavevoorwaarden (nog niet uitgevoerd): bestaande Office-test-deployment,
private uploadroot en werkelijke vrije ruimte verifiëren, alleen de
betreffende uploadroute voor 8 MiB requestbodies toestaan in nginx/PHP,
daarna `OFFICE_ARCHIVE_UPLOAD_ROOT` en
`OFFICE_TEST_ARCHIVE_UPLOAD_ENABLED=enabled` via bestaande bevoegde
serverconfiguratie instellen. Geen globale uploadlimieten verhogen.
Voer een echte ingelogde hervat-/ACL-/quota-/hashproef uit. De worker
die een ontvangen job veilig overdraagt aan de bestaande native
archiefreview, status terugmeldt, complete archiefhash vastlegt en
verwerkingsruimte reserveert moet nog worden aangesloten. Geen subprocessen
vanuit de webrequest. Geen automatisch kennisgebruik of canonieke
recordaanmaak. PHP-test gebruikt uitsluitend fictieve bytes en een
tijdelijke private opslag; geen echte webserver- of VPS-capaciteitsproef.

Later kunnen Microsoft Graph en Zoho WorkDrive via afzonderlijke read-only
adapters in dezelfde private ingest-/reviewketen invoeren. Bronidentiteit,
providerbestands-ID, versietoken, exacte bronhash, scope/rechten en audit
zijn verplicht; pas daarna incrementele synchronisatie. Geen tweede
documentregister, geen externe wijzigrechten en geen OAuth-geheimen in
browser/Git/logs. Bestaande ZIP/TAR blijft eerste prioriteit.


## Ontvangen upload naar dossierinventaris (offline worker)

Een volledig ontvangen upload blijft onveranderlijk. De gecontroleerde
CLI-route hercontroleert de bestaande sitebeheerder en eigenaarscope in
de testdatabase, en start de vaste Python-inventarisatiewerker zonder
shell of databasegeheimen in de childomgeving. Gebruik de bevoegde
Office-test-CLI-context (niet root, dezelfde private opslaggebruiker,
vertrouwde broncheckout buiten de webroot):

    php scripts/calc/process_uploaded_archive.php --owner=BEHEERDER_ID --job=UPLOAD_ID

De worker verifieert ieder ontvangen 8 MiB-deel en de volledige SHA-256,
inventariseert ZIP/TAR via de bestaande inventory-only route, hercontroleert
de bron en publiceert een privémanifest en een afzonderlijk begrensd
statusbestand. Alleen een exact bij de upload passende status wordt in
Beheer weergegeven, inclusief bestand-/map-/calc-aantallen, ongelezen
bestanden, kandidaatdossiers en maximaal twintig mapvoorstellen. Geen
MDB Tools nodig voor deze stap; geen documentinhoudsanalyse of canonieke
wijziging. De UI kan worden vernieuwd zonder de bron opnieuw te uploaden.

Eén inventarisatiewerker tegelijk per uploadroot, aparte werklock; gewone
uploads worden niet voor de volledige duur van een inventarisatie vergrendeld.
De ontvangstquota omvatten 65 MiB inventarisruimte per job; 256 MiB globale
werkbuffer naast de 5 GiB vrije reserve en alle openstaande uploadreserveringen.
Inventarismanifest maximaal 64 MiB, maximaal 32 padcomponenten, geen
uitpakken naar archiefpaden. Een onderbroken worker kan opnieuw worden
gestart; de UI toont de laatst opgeslagen status (processing is geen
actieve heartbeat). Geen automatische bronverwijdering.

Nog open: daadwerkelijke installatie van de private root en geautoriseerde
CLI-runtime op VPS, scoped bodylimieten, gecontroleerde automatische
worker-aanroep, echte ingelogde upload en verwerking, retentie en
inhoudsanalyse / canonieke import. De worker is handmatig via CLI te
starten, geen nieuwe timer/achtergrondproces geactiveerd. Cross-language
CI-fixtures testen PHP upload → Python review → PHP status zonder klantdata.


## Eerste lokale documentinhoud — brongebonden aanwijzingen

De ontvangen-uploadworker activeert nu beperkte, lokale tekstherkenning
in dezelfde gehashte inventarispass. Ook offline mogelijk met
`--inventory-only --inspect-documents`. Herkenning is geen AI-goedkeuring.
PDF: vaste lokale `/usr/bin/pdftotext` indien aanwezig, maximaal eerste
20 pagina's, 12 seconden subprocesslimiet, geheugen-/CPU-/outputgrenzen,
geen shell, lege invoer en minimale omgeving. DOCX: uitsluitend begrensde
`word/document.xml`, geen relaties, macro's, DTD's of externe entiteiten.
TXT: strikte UTF-8. Maximaal 250 documenten en 256 MiB geplande invoer per
batch, 16 MiB per bron, begrensde tekst en maximaal 12 aanwijzingen per
document. De resterende bronnen blijven zichtbaar als niet onderzocht;
een vervolgpass en OCR/CAD/beeldherkenning zijn nog niet gerealiseerd.
Een ontbrekende parser of onleesbaar/beeld-PDF wordt niet als gelezen
document geregistreerd.

Expliciet gelabelde project-/werk-/objectadressen, afzonderlijke
factuuradressen, projectnummer/-naam, opdrachtgever en documentkoppen
worden als conceptaanwijzingen bewaard met exact bronhash, archiefpad
en pagina-/alinea-/regelverwijzing. Losse NL-postcodes zijn uitsluitend
ongeclassificeerde aanwijzingen; geen automatische projectadresaanname.
Belgische adressen kunnen via expliciete labels worden voorgesteld,
maar er is nog geen landspecifieke postcode- of adresverificatie.
Herhaalde identieke inhoud binnen een dossier telt niet dubbel voor
dezelfde adresaanwijzing; verschillende dossiercontexten blijven apart.
Beheer toont aantallen tekstgecontroleerd/nog te beoordelen en bij
maximaal 20 dossierkandidaten de eerste adresaanwijzing met bronlocator.
Volledige evidence blijft in het private manifest. Geen nieuwe
gebouwrecords, relaties, Deal-statussen, kennis of facturen.

Deze lokale parsers moeten vóór live verwerking van onbetrouwbare
klantdocumenten in een afgeschermde, niet-root worker-runtime met
beperkte filesystemrechten en netwerktoegang worden geaccepteerd.
Geen providerverzending of OCR geactiveerd. BAG/Belgische broncontrole,
matching aan de bestaande gebouw-/relatie-/projectregistraties,
menselijke review en canonieke opslag blijven volgende stappen.


## Adresvoorstellen beoordelen tegen het bestaande gebouwregister

Alle expliciete locatieaanwijzingen binnen de begrensde tekstpass worden
in een afzonderlijk privé-indexbestand met bronhash, archiefpad,
dossiercontext, locator en stabiele voorstel-ID aangeboden. Maximaal
3.000 aanwijzingen en 8 MiB index; 73 MiB inventarisreserve per upload.
De UI toont pagina's van 25, ook aanwijzingen zonder herkenbare projectmap.
De API controleert eigenaar, exacte inventarisversie en indexhash. Geen
willekeurige adresvelden uit een browserrequest overnemen.

Op expliciete beoordelaarsactie (afzonderlijke featureflag
`OFFICE_TEST_ARCHIVE_ADDRESS_REVIEW_ENABLED=enabled`, bestaande native
projectflags, sitebeheer en CSRF) kan een volledig enkelvoudig adres
worden gecontroleerd via de bestaande BAG/PDOK- of Vlaamse adresadapter.
Stuur alleen de geparseerde adresvelden, nooit de documenttekst of het
bestand. Zoek en verifieer de unieke exacte match; geen eerste fuzzy
resultaat kiezen. Onvolledige adressen, huisnummerreeksen, afwijkende
postcode/land en gewijzigde bronresultaten blijven handmatige review.
Vergelijk vervolgens alleen bestaande actieve, toegankelijke gebouwen
via registergrant of projectlidmaatschap. Gelijk BAG-adres en gelijk
adrescomponenten zijn aanwijzingen; afwijkende bestaande adresgegevens
worden als conflict gemarkeerd. Geen uitspraak over niet-toegankelijke
records of automatische nieuwe aanmaak. Een gebouw kan meerdere adressen
of projecten hebben; een officieel adres is geen gebouwidentiteit.
Er wordt niets canoniek opgeslagen of gekoppeld. De vergelijking is
voorlopig een live read-only resultaat; besluitopslag en atomaire
canonieke verwerking volgen. Echte API-toegang en Office-test-praktijk
nog te verifiëren; synthetische tests gebruiken fictieve adresresponses.


## Blijvende adresbeoordeling (voorbereiding op gecontroleerde import)

De geautoriseerde beoordelaar kan per bronaanwijzing kiezen: bestaand
gebouw voorstellen, nieuw gebouw voorstellen, handmatig beoordelen of
geen projectadres. Een nieuwe/match-beslissing vergt een opnieuw
uitgevoerde officiële vergelijking die exact overeenkomt met de eerder
getoonde vergelijking; conflicten en niet-toegankelijke kandidaten
worden niet als bestaand doel aanvaard. Geen zichtbare match is geen
bewijs dat het register geen gebouw bevat. Nieuw is daarom uitsluitend
een voorstel, met verplichte motivering. Handmatige review/afwijzing
vereist ook een motivering en maakt geen externe request.

Per ontvangen upload is een afgeschermde besluitgeschiedenis beschikbaar:
bronhash, exacte manifest- en aanwijzingshash, dossiercontext, actor,
tijd, revisie, vorige recordhash, gekozen doel en officiële
adressnapshot (indien van toepassing). Atomaire privéopslag,
optimistische revisiecontrole, veilige herhaling en dezelfde
worker→upload-lockvolgorde voorkomen dubbele writes en gelijktijdige
bronvervanging. Maximaal 6.000 historie-events en 12 MiB ledger;
86 MiB totale inventaris-/besluitreserve per upload. Geen oude
beslissing overschrijven of verwijderen. Na nieuwe manifestversie
blijven eerdere besluiten bewaard maar worden niet automatisch
overgenomen. De getoonde besluitstatus bevat geen historische
gebouwidentificatie die na intrekking van leesrechten kan lekken.
De schermtellingen zijn gebaseerd op de huidige bronversie.

Deze fase registreert een reviewbesluit, geen goedkeuring voor
canonieke uitvoering. Voor daadwerkelijke koppeling of aanmaak moet
Office onder de bestaande mutatiegrenzen opnieuw autoriseren, de bron
en geselecteerde objectrevisie verifiëren, de volledige centrale
duplicatencontrole en dossier-/adrescontext toetsen, en transactioneel
via bestaande gebouw-, CRM-, project- en documentservices verwerken.
Geen nieuwe canonieke tabel, automatische statusovergang, facturatie
of importautorisatie. CI-fixtures voor positieve/negatieve
adresbesluiten, herhaling, revisieconflict, workerlock, gewijzigde
bronversie, ingetrokken ACL en beschadigde geschiedenis.


## Eerste canonieke gebouwverwerking — afzonderlijke bevestiging

Nieuwe, standaard uitgeschakelde flag
`OFFICE_TEST_ARCHIVE_BUILDING_APPLY_ENABLED=enabled` plus bestaande
Office-test-, upload-, review-, native-project-, gebouwcreatie-, grant-,
BAG- en auditflags. De sitebeheerder moet daarnaast actuele CRM-schrijfrechten
hebben; voor bestaande gebouwen is een actuele registergrant of
project-managegrant vereist. De aparte POST-actie vereist CSRF, expliciete
uitvoeringsbevestiging, actuele bronmanifestversie, voorstel-ID, revisie
en recordhash. Alleen server-side opgeslagen beslissingen; geen vrij
aangeleverde doel-ID of adres als mutatie-invoer.

Onder de bestaande worker→upload-lockvolgorde wordt het exacte besluit
geladen. De canonieke service start één DB-transactie, controleert actor
en schrijft via de bestaande OfficeBuildingCreateService en OfficeBuildingAudit.
De actuele officiële adresvergelijking moet overeenkomen met het
gereviewde besluit; voor een bestaand doel worden ook adresgegevens,
identiteit en schrijfgrant onder lock gecontroleerd. Bestaand gebouw
wordt alleen als bronassociatie bevestigd in het bestaande registeraudit;
geen project- of documentrelatie aangemaakt. Nieuw uitsluitend met een
geverifieerde Nederlandse BAG-identiteit; de bestaande unieke BAG-key
en centrale adres-/BAG-dubbelingencontrole (ook niet-zichtbare records)
blijven leidend. De naam is standaard het officiële straatadres.
De bestaande creatieservice herverifieert het BAG-adres en controleert
het tegen de geselecteerde snapshot vóór opslag. Gebouw, grant en audit
worden gezamenlijk teruggedraaid bij fout.

De audit bevat een vaste bronassociatiesleutel, bron-/manifest-/voorstelhash,
besluithash en revisie; geen documenttekst of archiefpad in het gedeelde
gebouwregister. Dezelfde exacte verwerking levert bij retry het bestaande
auditresultaat op, zonder tweede gebouw of audit-event. Gewijzigde
beslissing na een eerdere verwerking wordt geweigerd; correctie vraagt
de bestaande reguliere review-/beheerketen. Geen verdere bronwrites
nodig voor het DB-receipt. Het scherm toont na bevestigde commit de
gebouwlink; na herladen levert dezelfde uitvoeringsactie het receipt op.
Geen automatische uitvoering van een volledige batch.

Nieuwe Vlaamse gebouwen blijven bewust geblokkeerd totdat een gelijkwaardig
canoniek uniek adres-/objectidentiteitscontract beschikbaar is. Bestaande
Vlaamse gebouwen kunnen bij een exacte, gereviewde match en schrijfrecht
worden bevestigd. Officieel adres betekent niet automatisch een uniek
fysiek gebouw; blokken en meerdere huisnummers blijven reviewwerk.
Algemene doublure-architectuur #1798 en gecombineerde MariaDB-concurrentieproef
met overige gebouwschrijvers nog te accepteren. Geen koppeling aan CRM,
projecten, documenten of AI-kennis in deze batch. Featureflag niet geactiveerd,
geen echte data of externe providerverzoeken vanuit de ontwikkeltests.


## Historisch dossier verbinden met een bestaand project

Nieuwe afzonderlijke, standaard uitgeschakelde flag
`OFFICE_TEST_ARCHIVE_PROJECT_ASSOCIATION_ENABLED=enabled` plus alle
bestaande gebouwverwerkingsgrenzen. De werknemer is actief sitebeheerder
met CRM-schrijfrecht en bestaande gebouwbeheergrant. Het exacte opgeslagen
adresbesluit moet al een canoniek gebouw-auditreceipt hebben; geen
nieuwe gebouwactie nodig om projecten op te vragen. Actuele locatie,
BAG-identiteit waar toepasselijk en gebouwbeheerrecht worden onder
DB-lock gecontroleerd. De worker levert bij alle adresgebonden
dossierkandidaten een compacte gehashte map-/rolsamenvatting binnen de
bestaande 8 MiB adresindex; oudere inventarisaties zonder deze metadata
vragen een nieuwe worker-run. Adresaanwijzingen zelf wijzigen niet.
Geen mapnaam als geverifieerde projectidentiteit gebruiken.

Beheer toont alleen bestaande projecten bij het bevestigde gebouw met
actuele projectlees-/beheerrechten, maximaal 50 kandidaten, plus de
oorspronkelijke dossiernaam en aantallen per voorgestelde documentrol.
Ook afgesloten projecten kunnen worden gekozen. Alleen manage mag
expliciet verbinden na CSRF en verificatie van de projectfingerprint,
het actuele bronmanifest, besluitrevisie, sitebeheer en gebouwgrant.
Eén historische map kan aan één bestaand project verbonden worden;
verschillende mappen kunnen hetzelfde project hebben, en een gebouw
kan meerdere projecten hebben. Geen automatische keuze van de eerste
match. Het bestaande gebouwauditregister legt in projectcontext een
brongebonden associatie vast met archive-/manifest-/dossieridentiteit,
gebouwreceipt, besluit- en projecthash. Herhaling geeft hetzelfde
receipt, een ander project voor hetzelfde dossier wordt geblokkeerd.
Geen projectgebouwrelatie aanmaken of projectstatus wijzigen, geen
opdracht/factuur, geen documenten overdragen. Na intrekking van
projectrechten wordt geen verborgen projectidentiteit getoond.
Geen nieuwe canonieke tabellen. Testcases in de bestaande centrale
bronpoort voor meerdere projecten op één gebouw, verborgen en read-only
projecten, veranderde project-/gebouwgegevens, auditrollback,
herhaling, conflict, ingetrokken rechten en onveranderde projecttabellen.
Echte MariaDB-concurrentie, integratie, upload en ingelogde acceptatie
blijven vereist. Nieuw historisch project, relatie-identiteit en
daadwerkelijke documentoverdracht blijven open; de volgende stap moet
de bestaande documentregistratie en private originele bronopslag
gebruiken in plaats van een tweede documentregister.


## Eerste gecontroleerde documentoverdracht

De offline inventarisatiewerker bereidt binnen reeds herkende adresgebonden
dossiers maximaal 128 bronvoorkomens en 128 MiB unieke originele bytes voor
(25 MiB per bestand). PDF, JPEG, PNG, TXT, DOCX, XLSX, PPTX en EML zijn
kandidaten op extensie; server-side MIME-validatie vóór overdracht blijft
verplicht. Geen macrobestanden, CAD, .calc, geneste archieven of onbeperkte
extractie. Bronleden worden niet als bestemmingspaden gebruikt: uitsluitend
private SHA-256-bestanden, opnieuw gecontroleerd op bytes, grootte, eigenaar,
rechten en hash. Gehashte afzonderlijke documentindex is gebonden aan de
exacte upload, het archief en manifest; eerdere adresbesluiten veranderen
niet. Buiten deze eerste begrensde pass blijven bestanden in het oorspronkelijke
archief. De beheerder ziet het verschil tussen voorbereid en totaal. Een
volgende selectieve voorbereidingspass moet nog worden gebouwd.

De nieuwe afzonderlijke standaard uitgeschakelde flag
`OFFICE_TEST_ARCHIVE_DOCUMENT_TRANSFER_ENABLED=enabled` vereist alle
bestaande project-/gebouw-/testgrenzen en bestaande
`OFFICE_DOCUMENT_STORAGE_ROOT`. Onder dezelfde bronlock en bestaande
projecttransactie kan de beheerder uitsluitend een eerder bevestigd
projectdossier en de exact bijbehorende opgeslagen gebouwbeslissing
selecteren. Rechten, huidige projectfingerprint, bronversie en
canoniek associatiereceipt opnieuw controleren. Beoordelaar kiest één
voorbereid document, bevestigt expliciet via CSRF-POST, en de server
verifieert het oorspronkelijke bestand opnieuw. Via bestaande
OfficePrivateFileStorage en OfficeDocumentRegistry wordt de originele
inhoud één keer opgeslagen per SHA-256; documentregistratie, bronreceipt
en exclusieve projectcontext zijn één transactie. Identieke herhaling
geeft hetzelfde document; andere mapvoorkomens behouden hun eigen
documentidentiteit en delen de originele bytes. Geen cross-project
bronhergebruik of verruiming van bestaande contextrechten. De huidige
projectdossierlijst toont geregistreerde stukken. Geen documenttekst of
fysieke padnaam in de API-uitvoer; bronpad alleen in eigenaar-review.
Een DB-rollback kan, zoals bij de bestaande documentregistratie,
een niet-geregistreerd immutabel origineel laten staan; gecontroleerde
opruiming is nog niet ingericht. 215 MiB jobreserve en 512 MiB globale
werkbuffer naast bestaande vrije reserve; actuele VPS-capaciteit
en documentopslag moeten nog worden gecontroleerd.

CI: nieuwe offline staging-/duplicaat-/tamperproef, projecttransactiegrens
en uitgebreide bestaande geïsoleerde MariaDB-documentregistratieproef
voor bytevast teruglezen, retry, contextscheiding, rechten, deduplicatie,
rollback en bronwijziging. Geen echte documenten in Git; nog geen
serveractivering of liveacceptatie. Nieuwe relaties/projecten en
volledige documentformaten, vervolgpass, automatische worker en
AI-kennisopbouw blijven open.


## Reviewcorrectie — totale TAR- en verwerkingsgrenzen

De 100 GiB expansiegrens geldt voor TAR nu ook voor de werkelijke
gedecomprimeerde stroom, inclusief raw headers, PAX/GNU-extensies,
blokpadding en trailer. GZIP, BZIP2 en XZ worden expliciet met een
begrensde leesadapter gedecodeerd vóór de streaming TAR-parser.
De raw headercount (inclusief verborgen metadata) deelt de 20.000-grens.
Een extensieheader mag maximaal 1 MiB bevatten, samen maximaal 16 MiB
metadata en maximaal 16 opeenvolgende extensieheaders. Geen downgrade
naar een onleesbaar bestand bij overschrijding: de hele inventarisatie
wordt geblokkeerd. Ook na het eindblok wordt de decoder begrensd uitgelezen.
De bestaande selectieve voorbereidingspass gebruikt dezelfde parser na
de volledige brongebonden inventarisatie.

Voor de gehele job, inclusief hashing, parsing, documentvoorbereiding
en bronhercontrole, geldt één wall-clockdeadline van 60 minuten en in
de CLI een CPU-softlimit van 45 minuten met een harde marge van 5
seconden. De niet-root PHP CLI-wrapper gebruikt aanvullend het vaste
GNU timeout-programma als onafhankelijke harde wall-clockbewaking
(3610 seconden, TERM, na 10 seconden KILL). Geen nieuwe web-subprocessen.
Bij normale overschrijding: geblokkeerde status en vrijgave van locks.
Een harde kill kan de vorige processing-status laten staan; de
vergrendeling vervalt bij procesbeëindiging en de bestaande herstart
blijft vereist. Grote echte archieven moeten nog op de VPS worden
geaccepteerd; deze tijdsgrenzen kunnen een vervolgbatch vereisen.
Synthetische regressies voor alle ondersteunde TAR-encodings, verborgen
PAX-bytes, headeraantallen, cumulatieve/individuele metadata, trailer,
jobdeadline en hervatten na blokkade. Geen nieuwe bron- of DB-mutaties.


### Compatibiliteitscorrectie na herreview

De eerdere `frombuf`-override werd vanaf Python 3.14 niet meer
aangeroepen door het interne TAR-pad. De guard zit nu in de gezamenlijke
`TarInfo._proc_member`-dispatch, vóór PAX/GNU-payloadverwerking, zowel
bij het oudere `fromtarfile`-pad als bij het nieuwe `_fromtarfile`-pad.
Bronpaden gecontroleerd in CPython 3.12.3 en 3.14.4. Dezelfde
header-/metadata-/ketengrenzen blijven gehandhaafd. GNU sparse
PAX-parsers worden eveneens geweigerd vóór mapverwerking. Beschadigde
gzip/bzip2/xz-decodering (ook een afgeknotte trailer) wordt als
`calc_archive_tar_decode_failed` een batchblokkade, nooit een
ongelezen individuele bron of onafgevangen workerfout.
De bestaande centrale CI draait de archief- en uploadworkerproeven
zowel met runner-`python3` als met vaste `/usr/bin/python3`, de
VPS-entrypoint. Nieuwe tests voor GNU lange bestandsnamen, corrupte
streams, afgeknotte trailers en herstart na beschadigde XZ. De twee
oorspronkelijke metadata-regressies blijven ongewijzigd. Geen
versieafhankelijke versoepeling van grenzen. Nieuwe exacte-head CI
en Codex-herreview zijn vereist vóór integratie.


## VPS-runtimebatch na bronmerge #2439

De bestaande Office-test-releasebouwer neemt exact zeven benodigde CLI-
en Pythonbestanden uit `scripts/calc` op in
`runtime/archive-worker`, buiten `public`. Geen dubbele canonieke
bronnen of algemene repositorykopie. Git-blobs, bestandstypen, exacte
allowlist en PHP-syntax worden vóór releaseomschakeling en bij herhaalde
uitrol gecontroleerd. Een ontbrekend/gewijzigd bestand of extra bestand
blokkeert de release; geen herstel in een bestaande immutable release.
De PHP-wrapper accepteert alleen de bestaande checkoutlayout of het
releasepad met bijpassende bron-SHA-marker. Het bestaande VPS-readiness-
script draait de niet-root, data- en DB-vrije `--check-runtime`-proef,
inclusief vaste Python/timeout, PHP-extensies en Python-imports.
Optionele pdftotext/MDB Tools worden afzonderlijk gemeld; hun afwezigheid
betekent geen bewezen tekst-/native-calculatieextractie. Ontbrekende
runtime-afhankelijkheden mogen de overige modules niet blokkeren.

Na bevoegde inrichting van private opslag en CLI-omgeving is het vaste
release-entrypoint:

    /usr/bin/php /srv/brebo/office-test/current/runtime/archive-worker/process_uploaded_archive.php --next

Deze mode kiest maximaal één volledig ontvangen upload zonder
inventarisatiestatus, met een nog bevoegde actieve sitebeheerder.
De bestaande globale workerlock controleert de status opnieuw vóór
verwerking; gelijktijdige aanroepen kunnen geen gereed of geblokkeerd
archief automatisch opnieuw verwerken. De bestaande expliciete
`--owner=...` en `--job=...` blijven beschikbaar voor beheerherstart.
Geen PHP-websubprocessen, geen gegevens- of DB-geheimen in de Python-env,
geen automatische canonieke verwerking. Een afgebroken job met
processing-status vereist nog expliciete beheerherstart.

Deze batch levert het releasepakket en de schedulable CLI-aanroep,
**geen geïnstalleerde timer en geen activering**. Bevoegd serverbeheer
moet de feitelijke gebruiker van de geïsoleerde Office-test-FPM-pool,
private opslagroot buiten alle releases/webroots (0700, dezelfde
niet-root-eigenaar), daadwerkelijke vrije capaciteit voor de 10 GiB
uploadgrens en open reserveringen, aparte afgeschermde CLI-DB-configuratie,
scoped 8 MiB requestbodies en parserisolatie verifiëren. CLI-configuratie
moet Office-test en `brebo_office_test` afdwingen. Geen geheimen in Git,
webpagina, crontabregel of procesargumenten. Pas daarna via bevoegd
beheer een timer/periodieke aanroep en de uploadflag vrijgeven, en een
echte ingelogde fictieve upload, inventarisatie en ACL-proef uitvoeren.
De upload-/review-/schrijfflags blijven standaard uit. De bestaande
CPU/geheugen/expansie- en tijdgrenzen blijven ongewijzigd; zij vormen geen
filesystem- of netwerk-sandbox voor native parsers. Native .calc-mapping,
grote-archiefvervolgpasses, retentie, nieuwe relaties/projecten en
AI-kennisopbouw blijven afzonderlijke vervolgstappen.


## Externe calculatierevisies — private datum- en identiteitsreview (#2615)

De bronreader exporteert Access-datums met expliciete ISO-datum-/tijdnotatie,
maar een lokale Access-tijd heeft niet vanzelf een tijdzone. Gebruik bij een
bevoegde private review de reeds geverifieerde bronpakketten, bijvoorbeeld:

    python3 -B -E -s scripts/calc/import_access_revision_review.py /private/review/bron-01 --source-timezone Europe/Amsterdam

Kies de tijdzone uitsluitend wanneer de werkelijke bron-tijdzone is vastgesteld;
Europe/Amsterdam is een voorbeeld, geen standaard. De diagnose controleert
pakketintegriteit, versie 29 en de ruwe calculatieheaders. Zij normaliseert
gewijzigd naar UTC, onderscheidt ontbrekende en ongeldige datums, onzekere
datumprecisie en dubbelzinnige/niet-bestaande lokale tijden rond zomertijd.
Meerdere headers vereisen scope-review, ook bij identieke controletotalen.
De CLI toont geen klant- of projectreferentiewaarden; de interne private
metadata houdt de ruwe datumvelden en docnr/projectnr/offertenr/titel als
onbewezen aanwijzingen. Niet-gecontroleerde provider- of uploaddatums zijn
geen automatische vervanging. Een beheerder kan later aantoonbare
provider-/bestandswijzigingsdatums als afzonderlijke fallback beoordelen.

Na bevestigde koppeling aan één bestaande canonieke calculatie kan
OfficeCalcExternalRevisionPlan chronologische revisievoorstellen opstellen.
Bestandsnaam, datum, gelijk bedrag en een lokaal docnr alleen vormen geen
canonieke identiteit. Bewaar alle bronrecords, inclusief ruwe tijd en
tijdzonegrondslag, originele SHA-256 en provideridentiteit; dedupliceer
identieke bytes binnen dezelfde geautoriseerde calculatie. Nagekomen
historische versies wijzigen nooit bestaande versie-ID's of acceptaties.
Dit is uitsluitend bronbewijs en een planning: automatische identiteit,
canonieke versie-opslag, bronaliasregistratie en werkbegrotingskoppeling zijn
nog niet vrijgegeven. Geen nieuwe database, opslagprovider of productieactie.


## Eerste native kostenprojectie uit de private bron (#2615)

De praktijkproef heeft voor alle drie de oorspronkelijke bronnen de 18
financiële controles op weergaveprecisie bevestigd. De eenvoudige kandidaat
met één header, één consistente docnr-scope in data/staart/uren, geen
uittrekstaat, unieke tariefgroepen op bestandsniveau en zonder financiële
mappingblokkades behalve de afwijkende tarief-docnr is de eerste proef voor
de native vertaalslag. Dit bewijst geen algemene scope-regel. De tweede
bron heeft drie headerrecords met slechts één afwijkende kolom
(levensduur); dat zijn niet aantoonbaar drie calculaties of revisies.

De nieuwe beperkte kandidaatadapter projecteert alleen compleet
geprijsde type-0-regels met exact representeerbare arbeid en materiaal,
expliciete eenheid/omschrijving, consistente norm en tarief, geen speciale
kostenclassificatie, complexe hoeveelheids- of prijsregels, en één
aantoonbare btw-grondslag op weergaveprecisie. Exacte directe componenten,
regeltotalen en uren sluiten op de opgeslagen staart- en headerwaarden
aan. Onondersteunde precisie of teken, incomplete kostenregel of
onbewezen scope blokkeert de kandidaat. De ruwe bron blijft volledig
bewaard; niet-geprojecteerde datarecords en de volledige commerciële
staart blijven open voor semantische mapping.

Bevoegde niet-root proef vanaf dezelfde gepinde checkout, buiten de
actieve release en zonder databaseverbinding:

    set -o pipefail
    python3 -B -E -s scripts/calc/import_access_native_candidate.py /private/review/bron-03 --private-payload |
      php scripts/calc/review_native_calc_candidate.php

Python met zoneinfo en PHP met BCMath vereist. Zonder --private-payload
toont de Python-tool uitsluitend een geminimaliseerde telling. Het
vertrouwelijke payload mag nooit in de terminal, chat, logs of Git
terechtkomen; alleen rechtstreeks naar de lokale PHP-poort. Beide
programma's zijn read-only. Ook een geslaagde native controle geeft
uitsluitend direct_costs_hours_reconciled_only; geen bevestigde
bronidentiteit, geen volledig gemapte hiërarchie, commerciële bronsemantiek
of toestemming voor opslag/acceptatie. De bestaande offerte- en
werkbegrotingsketen mag pas worden gebruikt na volledige reconciliatie
en geautoriseerde atomaire import. Nagekomen historische versies mogen
niet de huidige hoogste-versienummerselectie onbedoeld veranderen.


## Historische commerciële bronprijs behouden

De bestaande native commerciële kernel rondt per regel/recept en per
AK-/risico-/winstlaag op centen af. De echte v29-bronnen gebruiken ook
componentgerichte opslagen en opeenvolgende opslaggrondslagen met
onafgeronde tussenwaarden. Maak daarom geen fictieve native percentages
of commerciële restcorrectie om een bronprijs te laten aansluiten.

`import_access_commercial_review.py` controleert de opgeslagen staart
in volgnr-volgorde: directe componenten (32), componentopslagen (1),
componentensubtotaal (4), cumulatieve opslagen (8), verkoop (64),
btw-grondslagen (256/512) en inclusief (128). De beperkte v29-proef
ondersteunt één hoge btw-grondslag en een lege lage grondslag. Bewaar
ruwe decimale bronwaarden; de absolute tolerantie 0,00000001 is alleen
voor binaire Double-exportartefacten in de bronrekentoets, niet voor
native opslag of afronding. Centbedragen zijn half-up gecontroleerd
tegen de header. Onbekende volgorde, negatieve/andere prijsgrondslagen,
onverwachte financiële velden of afwijkende totalen blokkeren de
brontrace. Betekenis van individuele opslaglabels/itemstyle, scope,
bronidentiteit en native commerciële binding blijven afzonderlijke
beoordeling.

De bestaande private native kandidaat kan met `--with-commercial-trace`
de bronstaart uit precies hetzelfde geverifieerde pakket meenemen:

    set -o pipefail
    python3 -B -E -s scripts/calc/import_access_native_candidate.py /private/review/bron-03 --with-commercial-trace --private-payload |
      php scripts/calc/review_native_calc_candidate.php

De PHP-poort controleert dezelfde bronhash en exacte directe kostbasis;
de Python-brontrace blijft niet-geauthenticeerd invoerbewijs, geen
native commerciële berekening. Ook bij succes blijven
`commercial_reconciled=false` en `import_approved=false`.
Geen bronpayload loggen of in Git opslaan. Voor live import zijn
canonieke, geautoriseerde opslag van de volledige historische bronrevisie
en staartsnapshot, expliciete actuele-versieselectie en integratie met
de bestaande offerte-/werkbegrotingsbewaking vereist.


## Atomaire native historieopslag — eerste afgeschermde schrijfcontract

De native versie-identiteit is stabiel. Een later gevonden oude bron krijgt
het volgende vrije versienummer; de oorspronkelijke wijzigingsdatum bepaalt
de plaats in de bronhistorie. Een speciaal niet-actief versiestatus
`external_history` is voor deze eerste fase gereserveerd. De gewone
werkbank, samenwerking, calculatienummer en conceptoffertebronselectie
sluiten die status uit, onafhankelijk van de importfeatureflag. Een
historische versie kan geen conceptofferte aanmaken. Bestaande
offerte-/acceptatieverwijzingen en financiële snapshots worden niet
hernumerd of gemuteerd. Een archiefversie wordt nog niet automatisch de
actuele calculatie.

`OfficeCalcExternalHistoryStore` schrijft uitsluitend vanuit CLI op een
geïsoleerde testdatabase, na afzonderlijke schema- en importvrijgave.
Bestaand sitebeheerrecht, CRM-/draftrecht, verwachte revisietoken en een
bestaande open Deal met actuele conceptversie zijn verplicht. Het interne
contract verwacht de exacte bevestigde review-JSON vanuit een vertrouwde
private serveradapter, gebonden aan de SHA-256, native identiteit,
bronmanifest, reviewer, complete mapping, datum en originele commerciële
brontrace. Het is geen HTTP-ingang; er bestaat nog geen werkelijke
reviewloader/goedkeuringsworkflow. Gebruik nooit request-JSON of losse
booleans als vertrouwensbron.

Voor deze beperkte eerste schrijfproef moeten **alle** datarecords in de
native projectie zijn verantwoord; `unprojected_data_ordinals` moet leeg
zijn. De eerdere echte bron 03 heeft nog niet-geprojecteerde structuur-
en tekstrecords en blijft daarom geblokkeerd voor deze opslag. De volledige
oorspronkelijke private bron moet bewaard blijven. Per opgeslagen versie
wordt alleen additionele versiegebonden bron- en commerciële
auditmetadata geregistreerd in `office_calc_external_version_sources`;
de financiële regels blijven in `calculation_versions` en
`calculation_lines`. De originele verkoopprijs wordt niet herberekend.

Bronhash/datumcontrole, native preflight, versie- en regelinsert, exacte
readback, commerciële bronbinding en bestaande revisieaudit vormen één
transactie. Identieke broninhoud binnen dezelfde calculatie is idempotent;
contradictorische datum/inhoud, incomplete mapping, gewijzigde readback of
auditfout blokkeert of rolt alles terug. Synthetische MariaDB-proeven zijn
toegevoegd aan de bestaande ingelogde werkbankacceptatie. De additieve
schemafunctie is aangesloten op de bestaande testinstaller met expliciete
opt-in `OFFICE_TEST_CALC_EXTERNAL_HISTORY_SCHEMA_INSTALL`; dit installeert
geen rechten en activeert geen runtimeflags. Geen productie- of
VPS-schema-installatie vanuit CI. Voor werkelijke uitrol zijn schema-
en bronacceptatie, vertrouwde reviewloader, volledige mapping,
actieve-versievrijgave en expliciete rollbackstrategie vereist: oudere
releases kennen de status external_history niet. Laat geen historische
rijen op een omgeving toe die kan terugvallen op een ongeschikte release.
