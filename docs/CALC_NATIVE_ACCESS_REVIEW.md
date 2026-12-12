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
