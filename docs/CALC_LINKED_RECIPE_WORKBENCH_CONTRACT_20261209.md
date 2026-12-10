# Calculatiewerkbank: voorbereiding gekoppelde recepten (2026-12-09)

Status: interfacecontract op featurebranch; **geen** runtime-integratie of productieactivatie.

## Bestaande aansluitpunten

- `web/themes/custom/brebo_office/js/calculation-grid.js` heeft al receptkoppen (`data-recipe-header`), subregels (`data-recipe-id`), inklappen/uitklappen en live sommen.
- `web/modules/custom/brebo_calculation/src/Service/RecipeManager.php` bewaart een versievaste snapshot en controleert dat alleen ontgrendelde conceptversies wijzigbaar zijn.
- `office-independent/src/Calculation/OfficeCalcCostBreakdown.php` onderscheidt labor/material/equipment/subcontract/other en rekent met exacte decimale bedragen.
- `LinkedRecipeCalculator.php` is voorlopig een **losse rekenkern**; de 16-kozijnen-test moet eerst aantoonbaar draaien.

## Contract voor koppeling (nog te implementeren)

Per receptkop: `recipe_instance_id`, `calculation_id`, `calculation_version`, `snapshot_hash`, `quantity`, `unit`, `description`.
Per subregel: `line_key`, `parent_line_key` (optioneel), `category`, `source`, `factor`, `waste_pct`, `pack_size`, `price_basis` (`consumption_unit` of `package`), `unit_cost`, `manual_override` (optioneel), `sort_order`.
Serverresultaat per regel: `base_quantity`, `required_quantity`, `purchase_quantity`, `cost_total`, `hours_total` (alleen arbeid).
Serverresultaat per recept: totalen per kostencategorie, totaal directe kosten, uren en eventuele validatiefouten.

## Verplichte veiligheidsregels

1. UI-voorvertoning is nooit de boekhoudkundige waarheid: de server herberekent bij opslaan.
2. Receptbibliotheekwijzigingen wijzigen bestaande calculatie-snapshots niet stilzwijgend.
3. Alleen conceptversies kunnen wijzigen; elke mutatie respecteert Office-rechten.
4. Materiaalprijs per meter/stuk versus prijs per verpakking expliciet onderscheiden; afronding van verpakkingen alleen voor inkoophoeveelheid, niet automatisch voor arbeid of overige regels.
5. Verlies wordt toegepast op materiaalverbruik; optionele arbeid mag volledig ontbreken.
6. Afhankelijkheden worden gevalideerd; onbekende verwijzingen en cycli blokkeren.
7. Staartkosten en verkoopprijs volgen pas na vaststelling van directe kosten en worden niet dubbel geteld.
8. Bestaande hoofdregel/subregel-interactie hergebruiken, geen tweede concurrerend grid bouwen.

## Acceptatievolgorde

1. GitHub Actions draait aantoonbaar `tests/linked_recipe_16_frames.php` en slaagt.
2. Unit-test prijsbasis en verpakkingsafronding, plus test op foutieve afhankelijkheden.
3. Serveradapter: snapshot -> gekoppelde rekenregels -> kostenverdeling.
4. Grid toont de serverresultaten in bestaande uitklapbare subregels.
5. Bewerken van maat, aantal, norm, prijs of verlies -> serverherberekening; vergrendelde versie blijft onveranderd.
6. End-to-end test van 16 kozijnen inclusief kostenverdeling, staartkosten en werkbegroting, uitsluitend op Office-test.

## Staartkosten: centraal en per recept (besluit 2026-12-09)

- Eén centrale berekeningsbron; centrale percentages voor algemene kosten (AK), risico/onvoorzien en winst zijn standaardwaarden voor elk recept.
- Per recept worden de toegerekende AK, risico, winst, directe kosten en verkoopprijs zichtbaar. Per recept mag de gebruiker één of meer percentages overschrijven. Een motivering/toelichting is **optioneel**, nooit een opslag- of wijzigingsblokkade.
- De UI toont per percentage of het centrale standaardtarief is geërfd dan wel een lokale afwijking geldt; herstel naar standaard moet mogelijk zijn.
- De centrale totalen zijn de som van de berekende receptresultaten plus expliciet benoemde niet-receptregels. Geen tweede procentuele opslag over reeds toegerekende staartkosten.
- Leg bij wijziging server-side in de revisiehistorie vast: recept-ID, calculatieversie, veld, oude en nieuwe waarde, gebruiker en tijdstip; optionele toelichting alleen wanneer ingevuld. Behoud bestaande Office-rechten en versiebeveiliging.
- Bij wijziging van centrale percentages worden alleen receptpercentages zonder lokale override opnieuw afgeleid. Vastgestelde/vergrendelde calculaties wijzigen niet.
- Leg de berekeningsgrondslag en volgorde van AK, risico en winst expliciet vast en test die op centafronding; voorbeeldpercentages zijn geen productie-default.
- Scheid commerciële winst van directe kostprijs en de vergrendelde werkbegroting. Centrale commerciële correctie moet expliciet worden getoond en precies eenmaal verwerkt.
- Deze paragraaf is een **vastgelegd functioneel besluit**, nog geen bewijs van implementatie of testsucces.
