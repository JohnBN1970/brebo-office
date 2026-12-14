# Kozijn Klaar — intakecontract v1 (testvoorbereiding #2575)

Hergebruik van `OfficeCanonicalIntakeAdapter`, `OfficeCanonicalIntakeBuildingHandoff` en `OfficeCanonicalIntakeRepository`. Geen nieuwe CRM- of intake-master. De huidige HTTP-ontvanger blijft ongewijzigd: alleen bestaande website-/emailbronnen; Kozijn Klaar niet actief. Voor de volgende batch zijn een geregistreerde additieve migratie, schema-audit, onafhankelijke bronsecret, gecontroleerde testtransportlimiet en expliciete opt-in vereist.

## Contract

De vertrouwde toekomstige adapter levert uitsluitend `source=kozijnklaar`, stabiele `request_id`, `disciplines=["levering_montage"]` en `kozijnklaar_details`. De eerste testversie accepteert geen contactgegevens, adres, relatie-/gebouw-ID, attributie, uploads of prijsvelden. Alleen fictieve gegevens. Een latere commerciële versie vereist een afzonderlijke gecontroleerde uitbreiding voor identiteit en toestemming/grondslag.

```json
{"source":"kozijnklaar","request_id":"KK-FICTIEF-1","disciplines":["levering_montage"],"kozijnklaar_details":{"version":"kozijnklaar-intake-v1","designs":[{"id":1,"product":"kozijn","width_mm":1500,"height_mm":1400,"material":"Kunststof","layout":"two","color":"antraciet","quantity":2,"location":"Woonkamer"}],"benefit":{"version":"klikvoordeel-demo-v1","answers":{"dimensions":"yes","photos":"unknown","combined":null,"flexible":"no","clear":"yes"}},"situation":"Bestaande woning","notes":"Fictief"}}
```

- Ontwerp-id positief en uniek binnen aanvraag; volgorde blijft behouden. Maximaal 30 regels, 1–100 stuks per regel. Breedte 400–6000 mm, hoogte 400–3500 mm, typeafhankelijke indeling, uitsluitend huidige websitekeuzes. Maten blijven indicatief.
- Ruimte maximaal 60 Unicode-codepunten, toelichting maximaal 500, geen besturingscodes behalve regeleinden/tabs in toelichting. Geen stil afkappen. Alle vijf antwoordvelden expliciet, ook null (niet ingevuld). Voorbereidingsantwoorden zijn zelfrapportage, geen kortingsrecht.
- Server berekent aantallen en indicatief totaaloppervlak exact in gehele mm², zonder float of browserwaarde. Antwoorden en contractversies bewaard; status `benefit_review=not_assessed`, geen korting, offerte, boeking of klant-/projectaanmaak.
- Genormaliseerde JSON (vaste sleutelvolgorde, onveranderde ontwerpvolgorde) plus SHA-256 opgeslagen in één aan de canonieke aanvraag gekoppeld detailrecord. Dezelfde bestaande transactie vergrendelt de canonieke aanvraag en bewaart aanvraag, disciplines, event en detail. Exacte retry behoudt hetzelfde request-ID; afwijking, ontbrekende detailrecord of beschadigde hash wordt geweigerd. Ontbrekend schema veroorzaakt rollback. Geen DDL in applicatiepad.
- Maximaal 32768 bytes voor de opgeslagen genormaliseerde details. De 30-regelproef omvat maximale maten, aantallen en vier-byte Unicode. De algemene 8192-byte grens voor website/email blijft intact. Voor de bron `kozijnklaar` is in de Office-test receiver een afzonderlijke 49152-byte grens en eigen HMAC-secret/featureflag voorbereid. De route blijft uit totdat `OFFICE_KOZIJNKLAAR_INTAKE_ENABLED=enabled`, de eigen secret en het aparte detailschema aantoonbaar zijn ingericht. Rate limiting blijft een upstream-eis; nonce voorkomt alleen herhaling, niet volumemisbruik.

## Bewijs en grenzen

Bestaande adapter- en MySQL-integratiecontroles uitgebreid: maximale invoer, manipulatie, exacte totalen, rollback bij ontbrekend detailschema, idempotentie, conflicten, read-back. Het aparte schema-voorstel wordt alleen in de disposable CI-fixture geïnstalleerd. Geen migratierunner-/VPS- of HTTP-activering in deze batch. CRM-weergave en geautoriseerde toegang, brug naar website, testtransport, definitieve kortingsregels en margebewaking zijn vervolgwerk. Volg centraal integratieslot #2408; geen productie.

## Expliciete testmigratie
`office-independent/deployment/vps/install-office-kozijnklaar-intake-test.php` is CLI-only, vereist expliciete `OFFICE_KOZIJNKLAAR_INTAKE_SCHEMA_INSTALL=explicit`, exact native VPS testdatabase `brebo_office_test`, bestaande canonieke intake- en nonce-tabellen en afwezige doeltabel. Geen HTTP-DDL of automatische installatie. DDL is additief en MySQL auto-commit; controleer de volledige preflight en inspecteer gedeeltelijke installatie bij fout.


## End-to-end bewijs
De MySQL handoff-test en secure receiver-test voeren nu ook een volledig fictieve Kozijn Klaar-aanvraag uit via HMAC-authenticatie, bestaande nonceguard, canonical adapter, building handoff en repository. Ze controleren exacte read-back/hash, retry en replay, payloadconflict en een geldige 30-ontwerp-envelope groter dan 8 KiB (bronlimiet 48 KiB). Website/email behouden 8 KiB. Alleen disposable MySQL in CI; geen VPS/Office-test-schema-installatie of bronactivatie.
