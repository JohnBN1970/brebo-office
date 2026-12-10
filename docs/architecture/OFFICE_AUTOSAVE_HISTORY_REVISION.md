# Office opslag- en revisiestandaard

## Vastgestelde functionele regels
- Reguliere gegevens: autosave; formele besluiten en vrijgaven: expliciete bevestiging.
- Save Guard voorkomt navigatie bij onbevestigde opslag. Probeer eerst op te slaan; bij fout: opslaan en doorgaan, doorgaan zonder opslaan, of blijven. Bij lopende opslag eerst wachten. Browserwaarschuwing bij sluiten/verversen indien nodig.
- Centrale opslagindicator: gewijzigd, bezig, opgeslagen, mislukt.
- Elke daadwerkelijk opgeslagen mutatie registreert actor, tijdstip, veld, oude en nieuwe waarde en bron in dezelfde transactie. Geen historie voor no-op. Historie direct actualiseren; gewone gebruikers kunnen deze niet wijzigen.
- Technische dataversie voor concurrency is geen formele revisie. Bestaande technische revision-velden en Calc–Deal-bewaking behouden totdat een compatibele migratie is getest.
- Formele revisie uitsluitend bij een door een bevoegde medewerker binnen bestaand mandaat behandeld extern wijzigingsverzoek op een vrijgegeven onderdeel, bij gecontroleerd terughalen. Externe aanvrager, ontvangstdatum, reden, bewijs/correspondentie en gevolgen vastleggen. Vorige vrijgave onveranderd bewaren.
- Interne correctie is geen formele revisie, ook na vrijgave: gecontroleerde correctie en hernieuwde vrijgave met behoud van eerdere vastgestelde inhoud en auditspoor.
- Extern verzoek vóór vrijgave: gewone mutatie. Geen revisie bij autosave, eerste vrijgave of hernieuwde vrijgave.

## Implementatievolgorde en vrijgavepoorten
1. Inventariseer technische revision-afhankelijkheden en Calc-impact; onderscheid technische dataversie, inhoudelijke hercontrole en formele revisie.
2. Bouw transactionele mutatiehistorie voor Deal-blokken; test no-op, rollback, actor, concurrency en bestaande data.
3. Bouw herbruikbare autosave-controller (voorgestelde debounce 800 ms), opslagindicator en Save Guard. Serialiseer writes, behoud invoer bij fouten, geen stille rebase bij conflicten. Alleen inschakelen als stap 2 bewezen is.
4. Bouw externe wijzigingsverzoeken en formele revisies met immutable vrijgavesnapshots; test interne correcties afzonderlijk.
5. Office-test acceptatie; geen productieactivatie. Geen herinterpretatie van historische technische revisies als formele revisies.

## Dealonderhandeling en meerdere calculaties
- Verzending van de offerte is het commerciële vrijgavemoment. Een extern wijzigingsverzoek na verzending start Onderhandeling; een concept is geen verzendbewijs.
- Bestaande rollen en mandaten blijven gelden; geen afzonderlijke verplichte goedkeuring voor normale onderhandelingen.
- Een Deal kan meerdere zelfstandige calculaties en offerteversies bevatten. De eerdere één-concept-per-Deal beperking vervalt na compatibele migratie; bestaande IDs en historie blijven behouden.
- Onderhandeling ondersteunt commerciële prijsaanpassing zonder kostprijswijziging, revisie van bestaande calculatie, of een nieuwe calculatie met nieuwe offerte binnen dezelfde Deal.
- De geaccepteerde offerte bepaalt de exacte calculatie-ID en versie voor de werkbegroting. Geen selectie op nieuwste ID of datum. Bij ontbreken van een calculatie blijft de bestaande directe opdrachtketen beschikbaar waar toegestaan.
- Bewaar alle verzonden offertes en oorspronkelijke calculaties; geen overschrijving. Leg financiële verschillen en oorzaken vast zonder dubbeltelling.
- Eerst inventarisatie van unieke constraints, launch-idempotentie en acceptatiepaden; daarna expliciete nieuwe-calculatieactie, actuele selectie en regressietests. Geen verwijdering van bestaande constraints voordat vervangende integriteitsregels bewezen zijn.
