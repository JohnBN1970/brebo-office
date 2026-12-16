# CompanyControl — standaardrecepten en parametrische calculatie

## Besluit

Een recept is een versiebeheerd standaardsjabloon met een set calculatieregels. Het is geen eigenschap van een gebouw en mag niet afhankelijk zijn van een vooraf gekoppeld bouwdeel.

De volgorde is:

1. **Standaardrecept kiezen** uit de meegeleverde, versiebeheerde pakketbibliotheek.
2. **Receptinstantie toevoegen** aan de bestaande CRM-calculatie; de regels worden opgeslagen in de bestaande canonieke `calculations`, `calculation_versions` en `calculation_lines`.
3. **Parameters invullen** zoals aantal, maatvoering, normen, materiaalverbruik, verlies en verpakking.
4. **Optioneel koppelen** aan een gebouw/bouwdeel of later aan gecontroleerde take-off-/woninggegevens.
5. **Parametrisch herberekenen** op basis van de gekoppelde of calculatie-eigen hoeveelheid.
6. **Controleren en overdragen** naar de bestaande offerte- en werkbegrotingsketen.

## Scheiding van begrippen

- **Standaardsjabloon:** immutable, versiebeheerde definitie in de broncode/package. Bevat regelcodes, omschrijvingen, kostensoorten, eenheden, meetbasis en voorlopige factoren.
- **Receptinstantie:** de gekozen en bewerkbare kopie in één calculatie. De oorspronkelijke templatecode en versie blijven als herkomst bewaard.
- **Hoeveelheidsbron:** optioneel een bouwdeel, woningtype, documentreview of expliciete calculatiehoeveelheid. De bron wordt niet door het recept aangemaakt of gewijzigd.

Een recept zonder gebouwbron gebruikt tijdelijk één basis-eenheid uit het sjabloon. Een calculator kan een calculatie-eigen hoeveelheid invullen. Bij latere koppeling aan een bouwdeel volgt een lege hoeveelheidinvoer de gecontroleerde bronhoeveelheid; een expliciete override blijft bewust behouden.

## Meegeleverde startbibliotheek

De eerste pakketset bevat:
- Kunststof kozijn vervangen — basis (st)
- HR++ glas vervangen — basis (m²)
- Gevel schilderen — basis (m²)
- Gevel na-isoleren — basis (m²)

De factoren zijn voorlopige startaannames, geen vastgestelde BREBO-normen. Materiaal- en arbeidsprijzen zijn bewust € 0,00 placeholders. Een calculator moet actuele prijzen, tariefcodes en normbronnen controleren voordat de calculatie als offertebasis wordt geaccepteerd. De templates maken geen materiaalcatalogusrecords of goedgekeurde prijsreceipts aan.

## Technische grenzen

- Geen nieuwe receptendatabase of parallelle calculatieregels: bestaande canonieke Calc-regels en revisie-/auditketen blijven leidend.
- Geen gebouwlinkrecord voor een ongekoppelde template-instantie. De bestaande `office_calc_line_building_sources`-tabel wordt pas gevuld wanneer daadwerkelijk een bouwdeel is geselecteerd.
- Een template-instantie kan één keer van ongekoppeld naar een passend bouwdeel worden gekoppeld. De bron-ID, revisie en eenheid worden server-side gecontroleerd.
- Bestaande prijsbronnen blijven server-side gevalideerd en als snapshot bewaard. Handmatige prijzen zijn mogelijk; een materiaalkeuze vereist bestaande materiaalrechten en een actuele goedgekeurde bron.
- De templatecode en versie zijn immutable per instantie. Voor een ander sjabloon wordt een nieuwe instantie aangemaakt.
- Een geaccepteerde calculatie blijft vergrendeld. De bestaande optimistic revision, CSRF, ACL en auditregels blijven gelden.

## Acceptatie

- Bibliotheek is zichtbaar zonder gebouwkoppeling.
- Standaardrecept kan aan een CRM-calculatie worden toegevoegd zonder gebouw- of bouwdeelrecord.
- Aantal 16 naar 17 herberekent alle regels en arbeidsuren zonder dubbele canonieke regels.
- Geen gebouwbronrecord wordt aangemaakt zolang het recept ongekoppeld is.
- Later koppelen aan een passend bouwdeel legt de bestaande bronlink en revisie vast; lege hoeveelheid volgt dan de bouwdeelbron.
- Een afwijkende eenheid, ongeldige templateversie, onbevoegde gebruiker of verouderde calculatierevisie wordt server-side geweigerd.
- Nulprijzen en voorlopige normen blijven zichtbaar als niet-goedgekeurde startaannames; ze zijn geen bevestigde offerteprijzen.
- Functionele runtimeacceptatie op Office-test blijft apart van CI en deploymentbewijs.
