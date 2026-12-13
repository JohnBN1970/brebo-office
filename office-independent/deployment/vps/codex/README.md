# Gecontroleerde overdracht voor #2499

Alleen voor de bestaande bevoegde Sandbox-beheerder onder de dedicated brokeridentiteit.
Geen wijziging aan socket, timer, workflows, sudo of deployment. Installeer deze map naast
het brokerscript als alleen-lezen beheerde code. Gebruik Node 22+, Git en npm ci --ignore-scripts
met de vastgelegde lockfile. Controleer het meegeleverde Codex CLI-platformpakket en de
toegang tot de officiële SDK in een geïsoleerde testomgeving. Geef de broker geen schrijfrechten
op GitHub. Zonder bestaande bevoegdheid, passende gegevensverwerking of SDK-toegang blijft de
opdracht bij de ontwikkelaar. De webgebruiker kan geen bouwopdracht geven.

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
