# CompanyControl — projectwerkplek

## Vastgestelde gebruikersstructuur (10 december 2026)

Acht hoofdonderdelen: Overzicht, Werk, Werkbegroting, Inzet, Inkoop, Verkoop, Dossier en VGM. Gebouwen blijven in de projectkop bereikbaar. Werk bevat Kickstart, Werkpakketten, Planning, Uitvoering, Extra werk en Oplevering. De werkpakket- en Kickstart-ingangen worden niet in een algemeen gereedschapsmenu verstopt.

## Functionele grenzen

- Kickstart: hergebruik de bestaande geautoriseerde startdossiers, revisies, projectleider, vragen, goedkeuring en uitvoeringsstartgate. Bestaande technische voorbereiding is bereikbaar als detail. Een korte, deels automatisch gevulde checklist is het beoogde vervolg; geen nieuwe goedkeuringsprocedure.
- Werkpakketten: maken via bestaande WBS-writer en canonieke projectstructuur, ook bij kleine projecten met één pakket. Vrijgeven via bestaande OnSite-managementroute, per geselecteerde projectmedewerker en exacte revisie met instructies/documenten. Geen nieuwe werkpakketopslag, geen automatische publicatie, geen omzeiling van schema- of autorisatiegates. Bestaande RBS blijft in deze eerste batch bereikbaar. Vereenvoudiging van het aanmaakformulier volgt afzonderlijk.
- Inzet: bestaande projectteam-, weekplanning- en urencontrolebronnen. OnSite registreert aanwezigheid met de bestaande projectzones en stuurt de klokgegevens automatisch naar Office/Inzet; geen handmatige urenstaat of verzendactie door de medewerker. Bij ontbrekende verbinding volgt synchronisatie zodra de bestaande transportketen dat toestaat; niet ontvangen registraties worden nooit als verwerkt aangemerkt. Werkelijke uren en afwijkingen verschijnen bij het juiste project en de juiste medewerker. Bestaande beoordelingsrechten, vierogencontrole, correctiehistorie en financiële waardering blijven intact. Alleen goedgekeurde en gewaardeerde uren tellen als geboekte arbeidskosten in de Werkbegroting; nog niet goedgekeurde uren blijven afzonderlijk zichtbaar. Geen dubbele registratie of tweede urenadministratie. De volledige live keten moet nog aantoonbaar worden geaccepteerd.
- Werkbegroting: vergrendelde baseline, bestaande materiaal- en arbeidskostencontrole en verplichtingenvergelijking. Verkoopmutaties worden niet zonder bestaande goedkeuring in de kostenbaseline verwerkt.
- Inkoop: bestaande projectgerichte inkoop/governance en verplichtingen; de werkbegroting behoudt haar controlefunctie. Verkoop: bestaande contracten, termijnen en meer-/minderwerk, met bestaande Finance-ACL en formulieren.
- Dossier: bestaande projectdocumenten en rapportages. Beoogde gezamenlijke registratie, zoekfunctie en tijdlijn voor vergaderingen, werkplannen, communicatie, e-mail, foto's en spraakopnamen zijn afzonderlijke functionele vervolgstappen.
- Extra werk: nog niet beoordeelde werkzaamheden moeten later vanuit Office of OnSite kunnen worden geregistreerd; daarna verrekenbaar meerwerk, minderwerk of interne kosten. Deze eerste batch biedt de bestaande meldingen en verkooproute, geen nieuwe registratie.
- VGM: bestaande geautoriseerde risicoroute. Specifieke VGM-plannen, toolboxen, werkplekinspecties en incidentregistratie zijn nog niet als volledige keten aangesloten.

De eerste wijziging betreft de native Office-test-projectcontroller. Geen productiewijziging, databasemigratie, nieuwe route, nieuwe workflow of schema-activatie. Legacy tabparameters, de bestaande V3-compatibiliteitslaag en schrijvende controllers blijven behouden. De actieve VPS-release en ingelogde gebruikersacceptatie worden afzonderlijk gecontroleerd.
