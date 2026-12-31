# Typecalculatie -> werkbegroting -> adreswerkkaart: integratiecontract

Status: eerste ontwikkelbatch; **geen** runtime-activatie of Office-test-acceptatie.
Issue: #2395. Gebruik bestaande services; bouw geen tweede calculatie-, woning- of werkbegrotingsregister.

## Hergebruik
- `OfficeCalcDwellingApplication::prepare`: bestaande woningselectie, woningidentiteit, revisies, hoeveelheden en afwijkingen per receptregel.
- `OfficeCalcBuildingRecipe::calculate`: exacte kostencategorieen en receptberekening; herberekening op server.
- Bestaande Deal -> offerte -> opdracht -> werkbegroting-overdracht, met versiebeveiliging en autorisatie.

## Financieel contract
1. Een woningtype met acht geselecteerde woningen krijgt acht afzonderlijke objectidentiteiten; de typehoeveelheid wordt eenmaal gedefinieerd.
2. De kostprijsregels worden eenmaal doorgerekend over de selectie; per-adres afwijkingen komen uit `line_quantities`. Geen acht kopieen van recepten of achtvoudige afronding van gezamenlijke inkoopverpakkingen.
3. Na geaccepteerde opdracht: onveranderlijke werkbegroting-baseline op exacte calculatierevisie. Latere wijzigingen zijn afzonderlijke, geautoriseerde revisies.
4. De werkbegroting bevat directe kosten en uren; **geen** commerciële marge, winst, risico of staartkosten. Commerciele opslagen blijven in calculatie/offerte.
5. Vergelijking begroot/werkelijk per kostencomponent en per adres mag nooit stilzwijgend ontbrekende brondata als nul tonen.

## Adreswerkkaart
- Adres is een eigen object gekoppeld aan woningtype, niet opgenomen in de definitie van het type.
- Elke taak verwijst naar woning, element, receptregel, opdrachtversie en werkbegrotingspost waar toepasselijk.
- Statusovergang: open -> uitgevoerd -> gecontroleerd; gereedmelding en controle door bevoegde, afzonderlijk vastgelegde rollen.
- Fotos, opmerkingen, afwijkingen en tijdstempels zijn auditbaar; uitvoeringsstatus verandert de baseline niet.
- Printbare PDF is project-/adresgebonden en respecteert dezelfde rechten.

## Oplevering
- Optioneel PDF/CSV-overdrachtspakket met productbladen, garanties en onderbouwde onderhoudsadviezen.
- Geen automatische koppeling, synchronisatie of afhankelijkheid met de zelfstandige MJOP-werkbank.

## Verplichte regressies
- Type A x8: identieke regels -> acht woningen, juiste totaalkostprijs.
- Woning 6: extra kozijn -> alleen woning 6 wijzigt; overige zeven identiek.
- Receptrevisie, gebouwrevisie, woningrevisie en autorisatie blokkeren verouderde schrijfacties.
- Materiaalverlies/verpakking en afhankelijke receptregels blijven exact; geen dubbeltelling.
- Werkbegroting-baseline blijft gelijk na goedgekeurde afwijking; wijziging afzonderlijk zichtbaar.
- Verkoopmarge en cumulatieve staartkosten veranderen werkbegrotingskostprijs niet.
- Voorman meldt uitgevoerd; projectleider controleert; onbevoegde toegang wordt geweigerd.
- PDF/CSV bevat uitsluitend geautoriseerde woninggegevens; MJOP wordt niet aangeroepen.

## Uitvoeringspoort
Voor implementatie actuele develop, open PR-overlap, centrale status en `docs/OFFICE_TEST_DEVELOPMENT_PIPELINE.md` controleren. Kleine functionele batches, bestaande CI, merge volgens branchregels, Office-test-release en ingelogde praktijkacceptatie. Niet 'gereed' verklaren zonder bewijs.
