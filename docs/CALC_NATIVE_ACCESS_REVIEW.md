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
