# Gecontroleerde overdracht voor #2499

Alleen voor de bestaande bevoegde Sandbox-beheerder onder de dedicated brokeridentiteit.
Geen wijziging aan socket, timer, workflows, sudo of deployment. Installeer deze map naast
het brokerscript als alleen-lezen beheerde code. Gebruik Node 22+, Git en npm ci --ignore-scripts
met de vastgelegde lockfile. Controleer het meegeleverde Codex CLI-platformpakket en de
toegang tot de officiële SDK in een geïsoleerde testomgeving. Geef de broker geen schrijfrechten
op GitHub. Zonder bestaande bevoegdheid, passende gegevensverwerking of SDK-toegang blijft de
opdracht bij de ontwikkelaar. De webgebruiker kan uitsluitend een expliciete afgebakende vrijgave registreren als de hieronder beschreven opt-in actief is.

Gebruik de bestaande beveiligde beheercontext voor companycontrol-development-broker.py build
met één JSON-object via stdin per handeling. CREDENTIALS_DIRECTORY bevat het bestaande
github-issues-token en alleen bij expliciete SDK-vrijgave de afzonderlijk beheerde codex-api-key.
Geen sleutels in argumenten of in de repository. De bestaande publieke toestemming blijft vereist.
De immutable ontvangstregistratie en de actuele marker op de vaste bestemming zijn leidend.
Gebruik nooit issue- of commentaartekst als bouwinstructie.

1. Beoordeel classificatie, afhankelijkheden, haalbaarheid en gegevensdeling volgens #2492.
   Geef action=assess, id (32 hex), kind (geregistreerde categorie), feasible=true, base
   (exacte develop-SHA), scope (één bestaand UTF-8-bestand in docs, resources of tests).
2. Geef afzonderlijk action=start met id, dezelfde base en scope, authorize_sdk=true
   en instruction (eigen geschoonde opdracht). Dit geeft toestemming om de bestandsinhoud
   en die instructie aan Codex te sturen. Controleer het bestand vooraf op vertrouwelijke data.
   Geen automatische retry bij onzekere uitkomst. Zonder sleutel blijft de taak wachten.
   Alleen de vaste publieke bron wordt anoniem opgehaald. Bij ontoegankelijke bron stopt de run.
3. Stop via action=stop en id, ook zonder provider. Een lopend modelverzoek kan al verwerkt zijn.
   Inspecteer na een storing de private map cc-<id> naast de brokerdatabase. Nooit automatisch
   publiceren of opnieuw starten. Controleer de diff, voer de relevante tests uit en neem de
   lokale branch feature/cc-<id> met behoud van SHA over in de bevoegde ontwikkelomgeving.
4. Open via de normale route een PR naar develop. Geef action=link, id en pr (nummer).
   De bestaande statusrefresh leest de PR en workflowruns. Bij ontbrekende leesrechten blijft
   het bewijs onbevestigd. De weergave van checks vervangt geen enkele vereiste integratiecheck.
   Een andere head vereist nieuwe beoordeling. Onafhankelijke review, #2408 en uitsluitend
   de centrale Office-test-release blijven verplicht.
5. Goedkeuring vereist dezelfde merge en actieve Sandbox-release plus het volledige
   functionele acceptatierapport. Voor batchleden met een andere merge-SHA blijft bevestiging
   uit. Live blijft onbevestigd zolang een betrouwbare productieregistratie ontbreekt.

Gebruik #2498 nooit voor uitvoering. Doe de praktijktest met een nieuwe fictieve opdracht.

## Vrijgeven vanuit Ontwikkelcentrum (#2512)

De nieuwe knop registreert uitsluitend een eenmalige, private autorisatie voor een reeds
extern bevestigde eigen opdracht met een haalbaarheidsbesluit op de actieve Sandbox-SHA.
De beheerder kiest één bestand binnen de bestaande scope (docs, resources, tests), inspecteert
de exacte bron en geeft een afzonderlijke geschoonde instructie en gegevensdelingstoestemming.
De browser krijgt nooit SDK- of GitHub-credentials. De bestaande dispatch-timer verwerkt
hoogstens één expliciet vrijgegeven job per tick, ook bij een doorlopende gewone levering of
statusrefresh. Beide resultaten worden afzonderlijk gelogd.
De SDK gebruikt dezelfde read-only modelgrens en lokale branch; geen push, PR, merge of deployment.
Een gewijzigde develop-SHA, gesloten/onjuiste trackerreceipt, ontbrekende toestemming of
onzekere uitvoering blokkeert; geen automatische retry. Een claim die na een servicecrash
blijft staan vereist bestaande bevoegde reconciliatie/stop. Lokale-only opdrachten blijven lokaal.

Bevoegd VPS-beheer: installeer uitsluitend gereviewde broker en build.py naast de bestaande
SDK-installatie. Zet CC_DEV_SDK_RELEASE_ENABLED=true afzonderlijk in serve.env en dispatch.env
pas na controle van SDK-toegang en gegevensverwerking. Gebruik een root-owned systemd drop-in
voor brebo-office-test-development-dispatch.service met LoadCredential=codex-api-key:<bestaand
beheerd sleutelbestand> en TimeoutStartSec=600; geen sleutel in env, argumenten of Git. De
bestaande github-issues-token en publieke overdrachtopt-in blijven verplicht. Geen servicewijziging
voor productie. Zonder expliciete brokerflag is de knop uit; zonder dispatchflag of credential
blijft een geregistreerde vrijgave wachten. Herstart uitsluitend de bestaande testbroker en
herlaad de bestaande dispatcherconfiguratie; behoud het timer- en socketmodel. Test met een
nieuwe fictieve opdracht, bevestig databasehistorie, actor/revisie/release, éénmalige lokale
branch en controleer dat productie en GitHub-refs niet wijzigen. Oude handmatige buildroute blijft.


## AI-ontwikkelvoorstel (fase 28)

De bestaande dispatcher verwerkt, nadat er geen vrijgegeven build wacht, maximaal één
expliciet aangevraagde plananalyse per tick. Voorlopig uitsluitend een eigen ontvangen
openbare opdracht met public-consent en afzonderlijke analysetoestemming. De agent krijgt
alleen de reeds openbaar goedgekeurde titel/omschrijving, module/type en de toegestane
publieke bestandsnamen uit de exacte develop/Sandbox-SHA. Geen dossierdata, beoordelingsnotities
of bestandsinhoud tijdens de plananalyse. Het bestaande read-only SDK-proces gebruikt geen
tools. Een modelvoorstel is geen volledige code-inspectie of bewezen haalbaarheid.

De private ledger bindt voorstel aan actor, receipt, release en beoordelingsrevisie.
Een uitkomst kan één bestaand toegestaan bestand met instructie zijn, of expliciet
handmatige beoordeling nodig. Ongeldige/onzekere resultaten worden niet automatisch
opnieuw uitgevoerd. Na afzonderlijk functioneel akkoord op het exacte voorstel met
gegevensdelingstoestemming registreert de broker in één transactie de beoordeling,
de bestaande buildautorisatie en release-queued. De bestaande buildworker controleert
opnieuw herkomst, release, bron en toestemming. Geen technisch invoerveld verplicht voor
deze route. Handmatige beheerroute blijft afgebakend beschikbaar. Bestaande opdrachten,
lokale builds en transportproef #2498 behouden hun beperkingen.

VPS: gebruik de bestaande vaste, hash-gepinde installer met de gereviewde broker/build-blobs.
Geen extra credential, service of workflow. Bestaande private ontvangstledger blijft
additief; actieve/queued builds en planclaims blokkeren een update. De nieuwe UI is
pas actief als de bijgewerkte broker de plancapability aanbiedt. Test met een nieuwe
fictieve opdracht. De Codex-service schrijft nog uitsluitend een lokale branch.
Voor automatische PR-overdracht is afzonderlijke bevoegde, begrensde publicatie nodig;
geen GitHub-writecredential toevoegen aan de bestaande issue-/SDK-service, geen
automatische merge of productie.
