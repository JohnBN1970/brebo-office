# BREBO Office-documentatie

Deze map bevat de bestuurlijke en technische documentatie van BREBO Office.

## Actueel beginnen

1. Lees [AGENTS.md](../AGENTS.md) voor de vaste uitvoeringsafspraken.
2. Lees de [centrale ontwikkelstatus](OFFICE_DEVELOPMENT_STATUS.md) en controleer daarna live develop, open PR’s en Actions.
3. Volg de [centrale Office-test-pipeline](OFFICE_TEST_DEVELOPMENT_PIPELINE.md); [VPS-uitrol](OFFICE_TEST_VPS_GITHUB_DEPLOY.md) beschrijft de bestaande VPS-route.
4. De [repositorysanering](OFFICE_REPOSITORY_SANITATION.md) legt verwijderingen, behouden afhankelijkheden en verificatiegrenzen vast.

## Achtergrond en vastgelegde besluiten

Gedateerde continuïteits- en acceptatiestukken bewaren hun oorspronkelijke bewijs en besluiten. Hun oude branch-, PR- en releasegegevens zijn geen actuele vrijgavestatus.

| Document | Doel |
| --- | --- |
| [BREBO continuïteit](BREBO_CONTINUITEIT.md) | Historische overdracht en vaste uitgangspunten; actuele uitvoering staat in de centrale ontwikkelstatus |
| [Roadmap](ROADMAP.md) | Mijlpalen, actuele fase, softwarekernarchitectuur en eerstvolgende ontwikkelstappen |
| [Calculatie continuïteit](BREBO_CALCULATIE_CONTINUITEIT.md) | Moduleachtergrond voor Calculatie, inclusief kern-/adaptergrens en Workspace v2 |
| [Calculatiearchitectuur](BREBO_CALCULATIE_ARCHITECTUUR.md) | Functionele en technische calculatiearchitectuur; referentiemodel voor de BREBO-softwarekern |
| [Project continuïteit](BREBO_PROJECT_CONTINUITY.md) | Project-/publicatieachtergrond en toepassing van de kern-/adapterarchitectuur |
| [Finance continuïteit 2026-09-29](BREBO_CONTINUITEIT_FINANCE_2026-09-29.md) | Historische Finance-werkstand van 29 september 2026 en vastgelegde architectuur |
| [Wijzigingsregister](WIJZIGINGSREGISTER.md) | Herleidbare vastlegging van belangrijke wijzigingen en besluiten |
| [BMS-backlog](BMS_BACKLOG.md) | Geprioriteerde proces- en ontwikkelopgaven |
| [CIM](CIM.md) | Repository-referentie voor het Canonical Information Model en het principe dat het gebouw centraal staat |
| [Appendix A](APPENDIX_A.md) | Beheerste reconstructie van aanvullingen en ontwikkelbesluiten na Proceshandboek v1.0 van 7 augustus 2026 |
| [BMS/CIM/Drupal aansluitcontrole](BMS_CIM_DRUPAL_ALIGNMENT.md) | Toets van de actuele Drupal-objectstructuur aan Proceshandboek, CIM en latere ontwikkelbesluiten |
| [Technische architectuur](ARCHITECTUUR.md) | Hoofdlijnen van de technische inrichting en beheersmaatregelen |
| [Test- en acceptatiedossier](TEST_EN_ACCEPTATIE.md) | Bewijs van controles, testresultaten en resterende acceptatiepunten |

## Documentprincipes

- Bij iedere nieuwe chat of ontwikkelsessie worden eerst AGENTS.md, de centrale ontwikkelstatus en de centrale pipeline gelezen; bestaande architectuur en besluiten blijven leidend.
- Het BMS beschrijft de bedrijfsprocessen; technische implementatiedetails staan in de architectuurdocumentatie.
- Het CIM vormt de leidende informatiestructuur voor objectrelaties en de vertaling naar domeincontracten, adapters, API's, workflows en AI.
- De BREBO-softwarekern bezit businesslogica en canonieke operationele waarheid; Drupal en gebruikersinterfaces zijn vervangbare adapters/consumers.
- Het gebouw staat centraal; projecten zijn tijdelijke uitvoeringseenheden rond een of meer gebouwen.
- Appendix A registreert aanvullingen en ontwikkelbesluiten na de peildatum van het Proceshandboek zonder het handboek stilzwijgend te wijzigen.
- De aansluitcontrole voorkomt dat bestaande BREBO Office-objecten onnodig worden gedupliceerd en maakt legacy-afwijkingen expliciet.
- AI-uitvoer is ondersteunend en blijft een concept totdat een bevoegd persoon deze heeft beoordeeld.
- Vastgestelde missie, visie en werkprincipes worden alleen via een afzonderlijk besluit gewijzigd.
- Elke gerealiseerde technische mijlpaal wordt herleidbaar gekoppeld aan een commit en testbewijs.

Laatst bijgewerkt: 9 december 2026.
