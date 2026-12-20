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

## Duurzame toelating van een productieaanvraag (component, nog geen activeringsroute)

`scripts/deployment/companycontrol_release_admission.py` hergebruikt de bestaande releasebeleidsproef. Het neemt één immutable aanvraag aan, uitsluitend na cryptografische verificatie van drie afzonderlijke, vooraf geconfigureerde Ed25519-identiteiten: aanvrager, onafhankelijke goedkeurder en runtime-verificateur. Beide goedkeuringen zijn gebonden aan de manifesthash en hun eigen expliciete bevestiging; het runtimebewijs moet alle bestaande beleidsvoorwaarden bevatten. Het programma controleert handtekeningen over deterministische UTF-8-JSON, weigert dubbele JSON-velden aan de CLI-grens en accepteert geen caller-geleverde trustroots, commands of opslagpaden.

De niet-root CLI gebruikt uitsluitend een nog te provisioneren root-beheerd configuratiebestand `/etc/companycontrol/release-admission.json` (type `companycontrol.release-admission-config.v1`, numerieke `service_uid` en de drie rollen met `actor` en `public_key_der_hex`). De voorgestelde staatmap `/var/lib/companycontrol-release` moet uitsluitend bij die service-identiteit horen en mode 0700 hebben; de ledger is mode 0600. De private sleutels blijven bij de afzonderlijke bevoegde partijen en komen nooit in Office-test, GitHub-broncode of de gateway. Deze paden en accounts zijn in dit onderdeel niet op een VPS geïnstalleerd of actief verklaard.

De ledger registreert de ondertekende aanvraag en identiteiten atomisch met een exclusieve SQLite-transactie. Een dubbele manifesthash, tag of kandidaat-SHA wordt geweigerd; zodra een aanvraag is geregistreerd, is een tweede aanvraag geblokkeerd. Geen timeout, automatische reset of vrijgave na een crash. Een geldige aanvraag heeft uitsluitend status `queued`, met `publication_allowed=false` en `actions_executed=0`. De gateway laat nog geen productiecode, migratie of transport uitvoeren. De beschermde runner moet de bewijsstukken en actuele runtime opnieuw onafhankelijk verifiëren, de volledige lifecycle/audit, herstel en vrijgave van het duurzame slot afhandelen en de bestaande goedgekeurde release-tag/Environment-route gebruiken. Een geldige ondertekening bewijst op zichzelf niet dat de gesigneerde runtimebeweringen juist zijn. De runtime-verificateur, trust-provisioning, GitHub-Environment-beveiliging en uitvoerende adapter blijven verplichte afzonderlijke integraties; geen productieactivering op basis van deze component alleen.

De bestaande centrale CI voert de uitgebreide `scripts/ci/test_companycontrol_release_policy.py` uit met vers gegenereerde fictieve sleutels en een tijdelijke ledger: positieve aanvraag, gewijzigde bron, onjuiste rollen/handtekening, ontbrekende onafhankelijke sleutel, verlopen bewijs, ongeldige bevestiging, dubbele aanvraag, concurrerende aanvragen en onveilige lokale opslag. Er is geen externe netwerkverbinding of live-mail in deze proef.

## Uitvoeringscoördinator (afhankelijke broncomponent)

`scripts/deployment/companycontrol_release_execution.py` neemt alleen een al duurzaam toegelaten, cryptografisch geverifieerde aanvraag in behandeling. Een afzonderlijk vers ondertekend uitvoeringsbewijs van de vooraf vertrouwde runtime-verificateur legt manifesthash, daadwerkelijke beschermde Environment `production`, vrijgavetag, exacte run-commit, provider-run-ID en hash van het geverifieerde goedkeuringsbewijs vast. De eerdere onafhankelijke goedkeuringen worden opnieuw geauthenticeerd en tegen de bestaande beleidsproef gecontroleerd; verlopen observaties of goedkeuring blokkeren ook vlak vóór migratie én vlak vóór activering. De ondertekening door de verificateur is geen bewijs dat een onbevoegd aangeleverde bewering waar is: de echte provider- en runtimeverificateur moeten dit bewijs nog onafhankelijk produceren.

De coördinator reserveert de uitvoering atomisch in dezelfde private ledger, en registreert iedere fase vóór aanroep van een door bevoegde hostcode geïnstalleerde adapter. De fasen volgen het bestaande releasebeleid: hercontrole van de beschermde grens, manifest en runtime, geverifieerd herstelpunt, beoordeelde migratie, activering van exact het pakket en health/acceptatie. De adapter ontvangt uitsluitend snapshots van het geverifieerde manifest, uitvoeringsbewijs en oorspronkelijke ondertekende toelatings- en uitvoeringsenveloppen; geen request-gestuurd commandopad. Een fase telt alleen na expliciet geverifieerd succes van de vertrouwde adapter. Een fout of crash blokkeert volgende aanvragen voor handmatig beoordeeld herstel; geen automatische retry, timeout-steal of destructieve rollback. Pas na alle geverifieerde stappen krijgt de uitvoering status `succeeded` en is een nieuwe aanvraag mogelijk. De oorspronkelijke manifest-, tag- en kandidaat-idempotentie blijft permanent behouden.

De centrale CI gebruikt uitsluitend een fictieve adapter zonder externe effecten en echte synthetische handtekeningen/ledger. De component is nog niet aangesloten op een beschermde GitHub Environment, echte onafhankelijke approvals, producer van runtimebewijs, immutable productieartifact, daadwerkelijke migratie-/activeringsadapter of VPS. Het is geen nieuwe workflow, geen productiecommandoroute en geen vrijgave van mail of andere data. Live uitvoering mag pas na afzonderlijke acceptatie en autorisatie van de volledige bestaande releaseketen.


## Host-adaptercontract (voorbereidende broncomponent, niet operationeel)

De afzonderlijke broncomponent `scripts/deployment/companycontrol_release_adapter.py` beperkt de hostaanroep tot één vooraf vastgelegde, lokaal beheerde fasehelper en een gesloten lijst van de bestaande zes uitvoeringsfasen. De adapter controleert de exacte bytes van het artifact, acceptatiebewijs, componenten en vijf planbestanden tegen het reeds toegelaten manifest, weigert afwijkende eigendom/rechten, symlinks, niet-reguliere bestanden, gewijzigde helperhash en ongedefinieerde fasebewijzen. De fasehelper moet zelf de werkelijke providergoedkeuring, onafhankelijke ondertekeningen en runtimepostcondities opnieuw verifiëren; de adapter geeft de oorspronkelijke gesigneerde bewijzen daarvoor door. Een fixturebewijs of alleen een succesvolle exitcode is geen vrijgavebewijs.

De voorgestelde productieconfiguratie en staging zijn nog niet ingericht. De CLI weigert zonder afzonderlijk bevoegd beheerde, root-owned configuratie, service-identiteit, gepinde fasehelper en geverifieerde staging. De fixture kiest tijdelijke lokale bestanden en een synthetische helper die geen netwerk-, migratie- of activeringsacties uitvoert. Het veiligheidsmodel veronderstelt dat de root-beheerde configuratie, staging en helper voor de release-service niet wijzigbaar zijn; de hosthelper moet zelf de geautoriseerde werkelijke uitvoering, immutable pakket en herstelgrens borgen. Dit is uitdrukkelijk geen installatie-instructie, productiehelper, provider-verificateur of live vrijgave. Onafhankelijke tweede goedkeuring, echte Environment-bescherming, hostacceptatie, echte backup/restore en activering/rollback blijven verplichte afzonderlijke bewijsvoorwaarden. Geen productie- of mailactivatie.
