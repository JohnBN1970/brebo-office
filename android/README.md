# OnSite voor Android

Eerste native Android-testversie op hetzelfde Office API-contract als de bestaande iOS-app.
Android 8.0 (API 26) of nieuwer, met Google Play-services. Doelversie: Android 16 (API 36).

## Gebruik

1. Installeer de debug-APK op een testtoestel. Deze heet OnSite en heeft pakketnaam `nl.brebobv.onsite.test`.
2. Gebruik een persoonlijke, nog geldige Office-activatielink: `brebo-onsite://activate?token=…`.
   Tik op de link of plak deze in de app. Bevestig met **Toestel koppelen**.
3. Kies **Automatische aanwezigheid instellen**, lees de uitleg, geef nauwkeurige locatie en daarna achtergrondlocatie (**Altijd toestaan**).
4. Controleer dat de toegewezen projectzones verschijnen en de app bewaking actief meldt.
5. Verlaat een zone en kom terug. Controleer de in-/uitmeldingen in Office.
6. Herhaal zonder internet, herstel internet en controleer dat de wachtrij leegloopt zonder dubbele Office-events.
7. Controleer na herstart, ingetrokken locatierechten, pauzeren en intrekking van het toestel in Office.

**Deze test-APK gebruikt standaard https://office-test.brebobv.nl/office-test.**
De app schrijft aanwezigheid zodra een gekoppeld testtoestel een zoneovergang waarneemt.
De Android-implementatie wijzigt geen serverroutes, iOS-code of productie-instellingen.

## Werking en grenzen

- Activatie: POST `/api/onsite/v1/activate` met `activation_token`.
- Bootstrap: GET `/api/onsite/v1/bootstrap` met Bearer-apparaattoken.
- Aanwezigheid: POST `/api/onsite/v1/presence` met `event_id` en `event` met project_id, zone_id, kind (in/out), occurred_at.
- Het apparaattoken staat versleuteld met een sleutel in Android Keystore. App-back-up staat uit.
- Alleen zoneovergangen worden verstuurd, zonder medewerker-ID, GPS-punten of routehistorie.
- SQLite bewaart events en UUID's duurzaam; retries behouden dezelfde UUID.
- Alleen een expliciet `ok: true` verwijdert een event. Afgewezen events blijven zichtbaar als aantal; 401 stopt bewaking en vraagt nieuwe activatie. Tijdelijke fouten worden opnieuw geprobeerd.
- Ontkoppelen vraagt bevestiging voordat lokale niet-verstuurde meldingen worden verwijderd.
- Een volgende activatie kan nooit stilzwijgend events van een vorige koppeling naar een andere medewerker sturen.
- Projectzones worden volledig gevalideerd, maximaal 100 per toestel; een overschrijding wordt niet stilzwijgend afgekapt.
- Geofences verlopen na 24 uur. Office wordt bij openen en periodiek (circa 6 uur, door Android ingepland) ververst. Zonder verse Office-toewijzing stopt het verwerken van nieuwe overgangen.
- Bewaking wordt opnieuw aangevraagd na herstart of app-update. Zonder netwerk wordt gewacht op een verse toewijzing.
- De eerste vaststelling dat iemand al in een zone staat maakt geen verzonnen aankomsttijd; pas echte overgangen worden gemeld.
- Android kan geofence-meldingen vertragen. Force-stop, energiebesparing, uitgeschakelde locatie, ontbrekende Play-services of ingetrokken rechten kunnen bewaking onderbreken.
- De interface is in deze eerste testversie Nederlands. Office-taal wordt niet als volledige vertaling gepresenteerd.

## Bouwen en controleren

Benodigd: JDK 17, Android SDK platform 36 en Build Tools 35.0.0.
Stel `ANDROID_HOME` in of gebruik een lokale, niet ingecheckte `local.properties`.
Open deze map in Android Studio, of voer uit:

```sh
./gradlew :app:assembleDebug :app:testDebugUnitTest :app:lintDebug
```

Uitvoer: `app/build/outputs/apk/debug/app-debug.apk`.
Gradle 8.13 en Android Gradle Plugin 8.11.1 zijn vastgezet. De workflow
`onsite-android.yml` bouwt en controleert Android apart van de server.

Een distributieversie vereist een vaste releasehandtekening en een gekozen verspreidingskanaal.
De debughandtekening is uitsluitend voor deze testversie. Nog geen Play Store-publicatie
of verificatie van Android App Links; de bestaande custom activatielink wordt hergebruikt.


## Virtuele Android-telefoon

De Android-workflow voert na de bouwcontrole acht instrumentatietests uit op
een Pixel 6-emulator met Android 15. Deze controleren het startscherm, ongeldige
activatie, een nieuwe activatielink en schermhercreatie, Android Keystore,
duurzame offline opslag, dubbele meldingen, afgewezen events en ontbrekende toestemming.

De emulator bouwt met API-adres https://127.0.0.1:1 en kan nooit de live Office-keten
activeren. De gewone test-APK behoudt de bestaande Office-host.
De schermafbeelding en testrapporten staan in het artifact OnSite-Android-emulator.
De emulator bewijst geen fysieke geofence-overgang of betrouwbaarheid onder
batterijbesparing; daarvoor blijft een toesteltest nodig.

Met een al gestart testtoestel of emulator zijn deze tests reproduceerbaar met:

```sh
./gradlew -PonsiteApiBaseUrl=https://127.0.0.1:1 :app:connectedDebugAndroidTest
```


## Afzonderlijke productie-vrijgave (#2609)

De bestaande Android-workflow bouwt uitsluitend bij een expliciete dispatch op
een goedgekeurde release-* tag en onder Environment production een vaste,
ondertekende APK. De gewone PR-/emulatortests blijven op Office-test of loopback.
De bestaande Codemagic-productieworkflow gebruikt dezelfde release-tag, SHA en
canonieke productie-API; de aparte TestFlight-testworkflow blijft ongewijzigd.

**Eerst servervrijgave:** de huidige native router, uitnodiging/download,
werkpakketten en meldingen zijn Office-test-afgebakend. Zet niet alleen de
mobiele URL om en verwijder geen testgrenzen om een build groen te krijgen.
Bevoegd beheer moet de afzonderlijke native productieroutes, DB-identiteit,
schema's, opslag-ACL, flags en pilotvrijgave bewijzen. De taal-/privacygrenzen
blijven intact. De read-only preflight controleert daarnaast zonder tokens
bootstrap, werkpakketten, meldingen en uitnodigingspagina; dit is geen
geauthenticeerd ketenbewijs. Geen productie- of testdata worden aangemaakt.

Configureer na servervrijgave dezelfde vier variabelen in de beschermde
GitHub Environment production en in de Codemagic-groep onsite_production_release:

- ONSITE_PRODUCTION_API_BASE_URL: https://office.brebobv.nl (canonieke live-host;
  indien de beheerde productiecontractroute afwijkt, eerst broncontrole, geen
  fallback).
- ONSITE_PRODUCTION_RELEASE_TAG: bestaande goedgekeurde release-* tag.
- ONSITE_PRODUCTION_RELEASE_SHA: volledige commit-SHA van die tag.
- ONSITE_PRODUCTION_RUNTIME_VERIFIED: RELEASE-PRODUCTION uitsluitend na
  gedocumenteerde vrijgave. Beide checkouts moeten daadwerkelijk op die tag-SHA staan.

Voor Android: stel de goedgekeurde oplopende ONSITE_ANDROID_RELEASE_VERSION_CODE,
de laatst uitgegeven ONSITE_ANDROID_LAST_RELEASE_VERSION_CODE (0 indien nooit
uitgegeven) en ONSITE_ANDROID_CERT_SHA256 (64 hextekens, vaste BREBO-certificaatvingerafdruk)
in. Plaats uitsluitend via bevoegd beheer de bestaande of blijvend geborgde
releasekeystore in de vier Environment-secrets ONSITE_ANDROID_KEYSTORE_B64,
ONSITE_ANDROID_KEYSTORE_PASSWORD, ONSITE_ANDROID_KEY_ALIAS en
ONSITE_ANDROID_KEY_PASSWORD. Nooit in Git, chat of logs. Bewaar een beveiligde
backup van de sleutel; genereer geen wegwerpsleutel op CI. De releasejob verifieert
de handtekening, package, versie en SHA-256 en produceert een privé-artifact.
Dit is **nog geen publicatie**: de bestaande uitnodigingsgebonden download moet
een geverifieerde productie-APK leveren in plaats van de huidige debug-test-APK.

Voor iOS: configureer in dezelfde Codemagic-groep de hoogste reeds gepubliceerde
of naar App Store Connect geüploade ONSITE_IOS_LAST_PUBLISHED_BUILD_NUMBER. De
bestaande gedeelde teller +13 moet strikt hoger zijn. Start brebo-onsite-ios
op de goedgekeurde tag (tag lokaal beschikbaar); test eerst met geïsoleerde
testmetadata en genereer daarna de productie-IPA. Upload is geen App Review
of livepublicatie. Controleer fysieke apparaten, app-review/distributie,
projectisolatie, intrekking, IN/UIT en Office-uren vóór vrijgave aan medewerkers.
