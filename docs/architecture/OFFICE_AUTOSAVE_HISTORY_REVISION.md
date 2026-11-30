# Office opslag- en revisiestandaard

## Vastgestelde functionele regels
- Reguliere gegevens: autosave; formele besluiten en vrijgaven: expliciete bevestiging.
- Save Guard voorkomt navigatie bij onbevestigde opslag. Probeer eerst op te slaan; bij fout: opslaan en doorgaan, doorgaan zonder opslaan, of blijven. Bij lopende opslag eerst wachten. Browserwaarschuwing bij sluiten/verversen indien nodig.
- Centrale opslagindicator: gewijzigd, bezig, opgeslagen, mislukt.
- Elke daadwerkelijk opgeslagen mutatie registreert actor, tijdstip, veld, oude en nieuwe waarde en bron in dezelfde transactie. Geen historie voor no-op. Historie direct actualiseren; gewone gebruikers kunnen deze niet wijzigen.
- Technische dataversie voor concurrency is geen formele revisie. Bestaande technische revision-velden en Calc–Deal-bewaking behouden totdat een compatibele migratie is getest.
- Formele revisie uitsluitend bij een goedgekeurd extern wijzigingsverzoek op een vrijgegeven onderdeel, bij gecontroleerd terughalen. Externe aanvrager, ontvangstdatum, reden, bewijs/correspondentie en gevolgen vastleggen. Vorige vrijgave onveranderd bewaren.
- Interne correctie is geen formele revisie, ook na vrijgave: gecontroleerde correctie en hernieuwde vrijgave met behoud van eerdere vastgestelde inhoud en auditspoor.
- Extern verzoek vóór vrijgave: gewone mutatie. Geen revisie bij autosave, eerste vrijgave of hernieuwde vrijgave.

## Implementatievolgorde en vrijgavepoorten
1. Inventariseer technische revision-afhankelijkheden en Calc-impact; onderscheid technische dataversie, inhoudelijke hercontrole en formele revisie.
2. Bouw transactionele mutatiehistorie voor Deal-blokken; test no-op, rollback, actor, concurrency en bestaande data.
3. Bouw herbruikbare autosave-controller (voorgestelde debounce 800 ms), opslagindicator en Save Guard. Serialiseer writes, behoud invoer bij fouten, geen stille rebase bij conflicten. Alleen inschakelen als stap 2 bewezen is.
4. Bouw externe wijzigingsverzoeken en formele revisies met immutable vrijgavesnapshots; test interne correcties afzonderlijk.
5. Office-test acceptatie; geen productieactivatie. Geen herinterpretatie van historische technische revisies als formele revisies.
