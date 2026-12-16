# CompanyControl — samenhang van de werkplek

## Inrichting van 9 december 2026

CompanyControl gebruikt de bestaande Office-router, gegevensmodellen en toegangscontrole. De werkplek verbindt bestaande dossiers. Een menu of documentingang verleent geen aanvullende rechten.

| Onderdeel | Ingang en samenhang |
| --- | --- |
| Mijn werkplek | Startpagina voor dagelijkse ingangen; Mijn dashboard voor cijfers; Dashboardbouwer en Wallboard voor de bestaande persoonlijke indeling. |
| Sales | Lead → Deal → bestaande calculatie/offerteketen → project. Een nieuwe Deal vraagt eerst de naam en relatie, daarna de bestaande of nieuwe gebouwen. |
| Relaties | Eén register voor relaties en contactpersonen; klant- en leveranciersselecties gebruiken hetzelfde register. |
| Gebouwen | Eén gebouwendossier met zones, bouwdelen en gekoppelde, toegankelijke projecten. Vanuit het project blijft het gebouw op iedere tab zichtbaar. |
| Projecten | Projectidentiteit, gebouwen en primaire dossiertabs blijven bij elkaar. Aanvullende rapportages, procesformulieren en controles staan onder Meer onderdelen. Projectmanager opent met het bestaande project-ID. |
| Inzet | Projectplanning, OnSite en urencontrole gebruiken de bestaande project-/Inzet-routes. |
| Finance | Overzicht voor financiële sturing; verkoopfacturen en inkoopfacturen voor verwerking. Betaalregistratie blijft bij de inkoopfactuur. Bank toont de bestaande bankfunctie volgens de afzonderlijke bankrechten. |
| Werkbanken | Calculatie, Offertestudio, MJOP, Inspectie, Projectmanager en Rapportagestudio krijgen één eigen menu-ingang wanneer de bestaande route en activatie beschikbaar zijn. Projectmanager en Rapportagestudio gebruiken de bestaande geautoriseerde projectkeuze. Engineering blijft dossiergebonden zolang er geen zelfstandige ingang is. |
| Documenten en communicatie | De centrale ingang selecteert een toegankelijk project. Projectdocumenten verwijst vervolgens met dat project-ID naar Rapportagestudio en Projectmanager. |
| Kennis en kwaliteit | De bestaande kwaliteit-, risico- en inkooproutes blijven afhankelijk van hun bestaande activatie en toegang. |

## Dossiercontext en navigatie

- Hoofdmenu-items zijn module-ingangen, geen aanmaakacties of weergavekeuzes. Nieuwe lead staat in Leads; de legacy-ingang Nieuwe inkoopfactuur staat in Finance. Dashboardbouwer en Wallboard staan onder Mijn dashboard; Planschema en Planbord staan binnen Projectoverzicht. Arbeid & Inzet blijft een eigen werkprocesingang met eigen dashboard, zonder tweede module-tab. Technische routecodes gantt/kanban blijven ongewijzigd.
- Werkbanken is de enige eigenaar van specialistische menu-ingangen. Nieuwe inspectie blijft een contextactie in het projectdossier; de legacy-aanmaakroute blijft bestaan, maar wordt niet als zelfstandige werkbank aangeboden. Een beschikbare inspectielijst blijft ook zichtbaar als de native projectmodule uitstaat. De MJOP-inspectiematrix blijft bereikbaar binnen MJOP. Zonder zelfstandige rapportenlijst wordt Rapporten niet als tweede menu-eigenaar getoond.
- Financiële administratie en Inkoopfacturen blijven afzonderlijke werkprocesingangen; de bestaande rechten en activatie blijven leidend.

- Het gedeelde menu bevat alleen bestaande routerbestemmingen met een aanwezige handler. Bestaande modulevlaggen blijven gelden. Routebeschikbaarheid vervangt geen autorisatie.
- Documenten, Rapportagestudio en Projectmanager openen waar nodig eerst de bestaande projectkeuze. De editors krijgen altijd de vereiste context en het bijbehorende ID. Een menu-ingang verandert nooit de toegangsrechten.
- Gebouw → project → gebouwen/documenten/rapportage is in beide richtingen verbonden. Toegang tot een gebouw via het register verleent geen projecttoegang.
- De projectkop toont maximaal twee gekoppelde gebouwen en een ingang naar het volledige gebouwenoverzicht. Namen komen uit de reeds geautoriseerde projectgegevens.
- De gedeelde navigatie blijft aanwezig bij HTML-formulierfouten 400, 409 en 422. Redirects, JSON, downloads, printweergaven en toegangsfouten blijven zelfstandig.

## Formulieren

Relatieaanmaak, relatiebeheer, leadaanmaak, leadbewerking en Dealaanmaak gebruiken vaste veldgroepen, een duidelijke opslaanzone en passende invoertypen. De bestaande veldnamen, CSRF-tokens, revisies, opslag en validatieregels blijven leidend. Invoer die een validatiefout overleeft blijft zichtbaar, inclusief relatietype en wijzigingsreden. Nieuwe gebouwgegevens zijn een aanvullend onderdeel binnen de Deal en openen bij reeds ingevulde gegevens.

De statische vormgeving van deze formulieren, startpagina, documenten en projectdossier staat in gedeelde CSS-bestanden. De twee bestaande dynamische fotomarkercoördinaten in het projectdossier blijven intact. De bestaande productiefallback voor projectvormgeving blijft behouden.

## Dashboards

- Overzicht, inzet en werkbegroting krijgen afzonderlijke groepen. Finance gebruikt één bestaande financiële KPI-weergave in plaats van dubbele kaarten en grafieken.
- Een bevestigde nulwaarde is onderscheiden van een ontbrekende bron. Ontbrekende gegevens worden niet omgezet in een nulbedrag of een gunstige status.
- Financiële werklijsten gebruiken de bestaande native administratie voor inkoopconcepten, openstaande geboekte kosten, vervallen geboekte kosten en nog te waarderen uren. Omgekeerde boekingen, niet-kasposten en volledig betaalde kosten tellen niet mee bij openstaande kosten. De bronperiode en status blijven zichtbaar.
- De Wallboard-verversing bewaart bron- en statusinformatie en verwerkt geen onvolledig antwoord als een geldige nieuwe meting.
- Themavariabelen verzorgen tekstcontrast in dag- en nachtweergave. Smalle schermen krijgen gestapelde panelen; brede tabellen houden hun eigen scrolgebied.

## Verificatie en vrijgave

De bestaande centrale workflow `office-test-all-modules-auto.yml` blijft de enige ontwikkelstraat. De gewijzigde HTTP-regressies draaien echte handlers met fictieve databases en sessies. Ze toetsen project- en gebouwrechten, ingetrokken toegang, ongeldige invoer, dashboardinstellingen, CSRF, revisies en de context van documentlinks. Bestaande CRM-, Finance-, project- en Rapportagestudio-regressies blijven onderdeel van de controle.

De Chromium-controle gebruikt echte gerenderde HTTP-fixtures en de werkelijke stylesheets. Dit is bewijs van de bronweergave, niet van de ingelogde Office-test-runtime. Na merge moeten de centrale VPS-release, de CSS-responsen en de ingelogde gebruikersketen afzonderlijk worden bevestigd. Zie de actuele uitvoeringsstatus in `OFFICE_DEVELOPMENT_STATUS.md` en de gekoppelde PR/Actions-run.

## Expliciet open functionele punten

1. De actuele zelfstandige bronrouter bevat geen volledige native inspectie- en losse Offertestudio-handler. Ontbrekende menuverwijzingen worden niet meer als werkende ingang aangeboden. De bestaande Deal-/calculatie-offerteketen blijft behouden. Functioneel herstel is een afzonderlijke taak.
2. Een algemeen document aanmaken bij een relatie of personeelsdossier is nog niet aangesloten. De documentenpagina meldt dit en slaat niets op; projectrapportages gebruiken de bestaande Rapportagestudio.
3. Beschikbare routerbestanden bewijzen niet dat alle databaseschema's of runtimevlaggen aanwezig zijn. Onder meer de eerder gelogde governance-schemafout vereist beoordeling op de actuele runtime; deze batch voert geen migraties uit.
4. Ingeloogde praktijktests op Office-test vereisen een geautoriseerde sessie. Een geslaagde bronpoort, schermafbeelding of release-SHA sluit dat punt niet af.

Geen wijzigingen aan website, productie, databaseopbouw, bedrijfsregels of externe verzend-/betaaltransporten. Repositorysanering blijft een afzonderlijke werkstroom.

## Planningsbesluit 12 december 2026

- Nederlandse gebruikersbenamingen: Planschema, Planbord, IJkpunt en Arbeidsplanning. Overallplanning toont de gezamenlijke projectactiviteiten en capaciteit; projectplanning is WBS-gebonden; arbeidsplanning wijst medewerkers toe. Resources beheert beschikbaarheid, vakanties en bedrijfskalender.
- Standaard Nederlandse feestdagen als kalenderreferentie (bron: https://www.rijksoverheid.nl/themas/werk/werkloos-worden/vraag-en-antwoord/arbeidsovereenkomst-en-cao/officiele-feestdagen). Een feestdag is niet automatisch vrij; de testleesweergave respecteert expliciete sluitingscodes via OFFICE_TEST_INZET_CLOSED_HOLIDAYS (new_year,good_friday,easter_1,easter_2,kings_day,liberation_day,ascension,pentecost_1,pentecost_2,christmas_1,christmas_2). Zonder instelling geen aanname van bedrijfssluiting op een doordeweekse feestdag. De bestaande beschikbaarheidsperioden zijn UTC; volledige verlofdagen verminderen de 8-uursreferentie, gedeeltelijke perioden worden gemarkeerd en overlappende diensten gesignaleerd. Contracturen, beheerinterface en doorschuifmotor nog niet geïmplementeerd.
- Eén urenketen: gepland, geregistreerd en goedgekeurd zijn aparte bronwaarden; alleen goedgekeurde uren worden definitief geboekt. Een niet-beschikbare bron is niet nul. Groen goed, oranje kritisch, rood overschrijding of conflict; zonder betrouwbare gegevens geen schijngroen.
- Herplanning is een voorstel met behoud van benodigde uren, afhankelijkheden, uitgevoerde delen en vaste contractuele ijkpunten. Pas na menselijke bevestiging en revisiecontrole worden gekoppelde wijzigingen verwerkt. Dit is de vervolgspecificatie; geen automatische planningmutaties in deze leesbatch.

### Kloktijd, standaardpauze, normdag en nacalculatie

Native OnSite-inbox blijft eigenaar van oorspronkelijk IN/OUT-bewijs. Live bruto kloktijd en netto kloktijd lopen mee met serverpeildatum en bronverversing elke 15 seconden; tijdens verstreken standaardpauzes loopt alleen bruto door. Geen mobiele pauzeknoppen. Vaste reproduceerbare beleidsversie BREBO_STANDARD_V1 gebruikt de eerder besproken standaardvensters 09:30–09:45, 12:00–12:30 en 14:30–14:45 in lokale tijd; uitsluitend overlap met aanwezigheid wordt afgetrokken. Dit is een bedrijfsregel, geen waargenomen pauze. Resources wordt eigenaar van toekomstige ingangsdatumgebonden versies en overrides; de beheerinterface is nog niet gerealiseerd.

Bij expliciete normale goedkeuring wordt netto tijd tot maximaal één normdag van 8 uur per medewerker en werkdatum geboekt; ook over meerdere projecten, onder medewerkerlock en met behoud van vierogencontrole. Kortere werkdagen tellen naar rato, meer- of minderuren en nachtdiensten vereisen een bewuste afwijkende beoordeling. Oorspronkelijke IN/OUT-paren worden niet gewijzigd. De afzonderlijke nacalculatie leest beoordeelde oorspronkelijke klokparen, trekt de vaste standaardpauzes af en vergelijkt die exacte netto tijd met de vastgestelde werkbegroting en normgoedkeuring. Financiële waardering blijft op basis van goedgekeurde uren, niet van voorlopige aanwezigheid. Historische nettopauzes zijn een herleidbare V1-berekening, geen retroactief geboekte wijzigingen. Onzekere of dubbelzinnige sessies blijven controlepunten. Geen productie- of schemawijziging.
