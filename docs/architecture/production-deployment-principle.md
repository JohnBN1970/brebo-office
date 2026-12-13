# CompanyControl — centraal productie-releaseprincipe

Status: vastgesteld architectuurprincipe, technische productie-releasegateway nog niet geverifieerd of aangesloten. Ontwerpbesluit #2485, 13 december 2026.

## Eén ontwikkelstraat, twee omgevingen

CompanyControl Sandbox (huidig office-test.brebobv.nl, beoogd ccsb.brebobv.nl) is de ontwikkel- en acceptatieomgeving. CompanyControl (huidig office.brebobv.nl, beoogd cc.brebobv.nl) is de liveproductie. De nieuwe domeinen zijn nog geen geverifieerde runtime-adressen.

De centrale keten is:

featurebranch → functionele batch/PR → geïntegreerde CI → merge naar develop → bestaande centrale sandboxuitrol → ingelogde functionele acceptatie → immutable releasekandidaat met manifest → afzonderlijke productieaanvraag → onafhankelijke goedkeuring → productie-preflight en back-up → gecontroleerde activering → live healthcheck/acceptatie.

Een develop-merge of groene bronpoort is geen toestemming om productie te wijzigen. Het releasepakket moet exact de geteste sandboxbron en expliciet beoordeelde afhankelijkheden bevatten; geen nieuwste develop ophalen bij vrijgave. Migraties en runtime-instellingen krijgen hun eigen geverifieerde plan. Nooit sandboxrecords of testtransportinstellingen naar live kopiëren.

## Historische productieworkflow: geblokkeerd in de bron

De oude workflow `.github/workflows/sboffice-deploy-develop.yml` (Deploy BREBO Office Production) bevat een handmatige develop-dispatch en historische Drupal-archiefroute. De taak is in de quarantainebron onvoorwaardelijk geblokkeerd met `if: ${{ false }}`. Het oude pad is alleen bewaard voor inventarisatie; geen nieuw secretsgebruik, SSH-verbinding, updb, cache rebuild of upload.

De historische configuratie verwees naar `~/domains/brebobv.nl/public_html/sboffice` en de Drupal-webroot `sboffice/web`, met bestaande DEPLOY-secrets. Dit is geen bevestiging van de werkelijke huidige productie-installatie of van de geschiktheid voor de native Office-release. De runtime, toegang en daadwerkelijke workflow- en Environment-instellingen moeten door bevoegde beheerders worden vastgesteld.

De bronquarantaine is geen garantie dat oudere refs of historische reruns niet meer uitvoerbaar zijn. Vóór productiebediening moet bevoegd repository- en serverbeheer de oude workflow feitelijk uitgeschakeld houden, historische dispatch/rerun-risico's controleren, oude deploymentcredentials intrekken of aantoonbaar beperken, en de beschermde Environment-configuratie en servergrens verifiëren. Deze bronwijziging voert die acties niet uit.

## Vrijgavevoorwaarden voor de toekomstige centrale gateway

- Exacte immutable release-identiteit (release-* tag, manifesthash en actief geteste SHA); geen dynamische ontwikkelbranch als productiebron.
- Geverifieerde opgenomen batches, CI, review, functionele acceptatie, migraties, featureflags, website- en appcompatibiliteit.
- Expliciete aanvraag vanuit de bevoegde bediening, gebonden aan dezelfde manifesthash, afzonderlijke menselijke goedkeurder, geen zelfgoedkeuring of beheerderbypass. Werkelijke branch-/tag-/Environmentbescherming verifiëren voordat de route beschikbaar komt.
- Beperkte server-side gateway met aparte productie-identiteit, geen productie-SSH- of DB-geheim in Sandbox, geen willekeurige shell vanuit de browser. Idempotentie, concurrency, audit en actuele release-identiteit.
- Preflight van echte productie, versie, schema/configdrift, gevalideerde back-up van live data/opslag/config en herstelplan. Alleen gecontroleerde migraties; codeactivering en herstel toetsen aan de actuele runtime in een veilige aparte omgeving.
- Atomaire activering waar de vastgestelde productiearchitectuur dit ondersteunt, kritieke healthchecks, gebruikersacceptatie en beoordeelde rollback zonder verlies van echte bedrijfsgegevens. Geen automatische destructieve downmigraties.

Gebruik de bestaande centrale ontwikkelstraat; geen module-specifieke productie-deploypipelines. Git blijft de bron voor applicatiecode. De ontwikkelinterface is provider-onafhankelijk; GitHub blijft voorlopig de technische integratieomgeving. Eigen broncodehosting is een afzonderlijke latere migratie.

De uiteindelijke publicatieknop blijft uitgeschakeld totdat deze voorwaarden aantoonbaar zijn ingevuld. De eerste daadwerkelijke live-release vereist afzonderlijke expliciete toestemming.


## Uitvoerbare beleidsproef (nog geen releasegateway)

`scripts/deployment/companycontrol_release_policy.py` bevat een zuivere, provider-neutrale beslisfunctie voor een Office-only kandidaat. De centrale CI gebruikt uitsluitend fictieve manifesten, observaties en twee fictieve goedkeurders. De componentlijst volgt het huidige VPS-bronpakket: Office, finance-core, mail-core, geselecteerde mail-gatewaycode en archive-worker. Een gekoppelde website-release is bewust niet ondersteund.

De proef bindt de kandidaat, release-tag, livebasisversie, componenthashes, pakkethash, acceptatiehash, opgenomen batches en hashes van migratie-, configuratie-, compatibiliteits-, back-up- en herstelplannen aan één manifestidentiteit. Alle tien bewijsvoorwaarden moeten bevestigd zijn; gewijzigde versies/hashes, ontbrekend of ouder dan vijf minuten runtimebewijs, een dubbele of concurrerende aanvraag, zelfgoedkeuring, onjuiste rollen en een gewijzigde of verlopen goedkeuring blokkeren het plan. De proef geeft zelfs bij volledig groene fixture-invoer altijd `publication_allowed=false` en `actions_executed=0`.

De invoer van deze functie is nadrukkelijk **niet** een vertrouwensgrens. Een toekomstige afzonderlijke, bevoegde verifier moet echte identiteiten, rechten, handtekeningen, Git/tagbescherming, bronintegriteit, CI/review, functionele acceptatie, daadwerkelijke runtime, planinhoud en actuele back-up/rollback-bewijzen onafhankelijk vaststellen. Het manifest maakt nog geen daadwerkelijk pakket, de fixture bewijst geen productiecompatibiliteit. De tijdgrenzen in de proef (5 minuten voor observaties, 60 minuten voor goedkeuring) zijn voorlopige veiligheidsdefaults en worden bij de echte gateway beoordeeld. De werkelijke gateway moet een exclusief en duurzaam idempotentieslot nemen, vlak vóór activering opnieuw verifiëren en status/audit teruggeven. Geen browserinvoer rechtstreeks als geverifieerd bewijs gebruiken.

Er is geen server-, database-, shell-, netwerk- of deploymentaanroep in de beleidsfunctie. Geen liveknop, releasecredential of activering in deze batch.
