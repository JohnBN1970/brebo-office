# Markt- & Kennismonitor — #2549, eerste bouwbatch

Deze wijziging is een afgebakende bronbasis, geen vrijgegeven marktadvies. De bestaande CompanyControl-router, native sessie, modulepermissies, dashboardcatalogus en centrale ontwikkelstraat blijven eigenaar. Geen parallel platform, eigen deploymentworkflow of productiehandeling.

## Bronnen en grenzen
- CBS Bouwen en wonen, Prijzen en Arbeid en inkomen: exact de RSS-links uit https://www.cbs.nl/nl-nl/rss-feeds. CBS staat bronvermelde weergave van koppen toe. IPLO: https://iplo.nl/actueel/abonneren/ publiceert https://iplo.nl/nieuws/?rss=true. Live transport en XML-contract moeten op Office-test bevestigd worden.
- RVO: gepubliceerde CC0 JSON API https://www.rvo.nl/api/v1/opendata/articles (https://data.overheid.nl/dataset/nieuwsberichten-rvo-nl). De begrensde adapter verwerkt de waargenomen array met created/changed, titel en relatieve nieuws-URL. Dekking/paginering en publicatiebetekenis blijven onzeker; elke succesvolle import is expliciet partial. KOOP: SRU-documentatie op https://data.overheid.nl/dataset/officiele-bekendmakingen; CQL/selectie en juridische status moeten worden gevalideerd. EIB en branchebron: toegestane feed/API en hergebruik nog vaststellen. Daarom KOOP, EIB en branchebron zichtbaar als niet geconfigureerd, geen scraping of gefingeerde data.
- RSS-koppen, URL, publicatietijd, importtijd, broncode, respons- en inhoudhash; ongewijzigd herhalen creëert geen dubbele publicatierevisie. Een importpoging is afzonderlijk bewijs, geen dubbele publicatie. Uitval is zichtbaar, eerdere revisies blijven bewaard.
- Maximaal vijf kandidaten per afgesloten week (maandag 08:00 Amsterdam, afgelopen zeven dagen). Regelmatige selectie op titel, geen definitief juridisch of technisch advies. Geen automatische impact of fictieve indexen.

## Activering en acceptatie (nog niet uitgevoerd)
- Geregistreerde migratie `market-monitor-evidence-20261214-v1` via centrale shared-testinstaller opt-in `OFFICE_TEST_MARKET_MONITOR_SCHEMA_INSTALL`. De VPS-deployer doet geen DDL; vóór native activering een aparte gereviewde, backup-gated plan/apply/verify via bestaande bevoegde VPS-route toevoegen. Geen handmatige ongecontroleerde SQL. Geen productie.
- Expliciete native modulegrants `market_monitor:read` en voor herimport óók `market_monitor:import`; geen impliciete rol- of projecttoegang. Geen automatische grant. Gate `OFFICE_TEST_MARKET_MONITOR_ENABLED` en `OFFICE_TEST_MARKET_MONITOR_SCHEMA_VERIFIED` standaard uit.
- CLI `php office-independent/bin/office-market-monitor-import.php OFFICE-TEST` vereist dezelfde testdatabase, geverifieerd schema en afzonderlijk `OFFICE_TEST_MARKET_MONITOR_JOB_ENABLED`. De geplande maandag 08:00 Europe/Amsterdam-job nog via bestaande bevoegde VPS-bedrijfsoperatieroute installeren met niet-root runtime-identiteit en bestaande private configuratie. Geen automatische timer of workflow activeren vanuit deze PR.
- CI: broncontract en disposable DB-proeven; ingelogde HTTP-/VPS-praktijkacceptatie volgt via centrale route. Proef: onbevoegde read/POST geweigerd, expliciet toegestane herimport met CSRF en origin, fixture/revisie/idempotentie/uitval, bronlink en dashboardtegel; geen externe transporten in CI.

## Volgende functionele batches
1. Gevalideerde RVO/KOOP/EIB/brancheadapters, beveiligde geplande weekimport, historische uitgegeven weeksnapshots en inhoudelijke beoordeling/advies.
2. Historische indices per vijf componenten (bron, basisperiode, scope, revisie, meting/prognose), reproduceerbare scenario's; ontbrekend/ongeschikt indexbewijs blokkeert toepassing.
3. AI-engine-adapter met bestaande project-/bouwdeel-/Calc-/MJOP-rechten, alleen voorstellen; bron en exacte getroffen recordrevisies, financiële en kwalitatieve gevolgen, menselijke goedkeuring, geen mutatie van geaccepteerde/uitgegeven/vergrendelde records. Verwerking uitsluitend via bestaande domeinservices.
4. Rapportagestudio met bronnen, managementsamenvatting, PDF, weekhistorie en echte ketenacceptatie.

## Uitbreiding: indexeringscentrum (zelfde PR)
Geregistreerde tweede additieve migratie `market-index-evidence-20261214-v1`; dezelfde centrale opt-in. Handmatig bronbewijs per component, exacte reeks, basis, maand, toepassingsgebied, meting/prognose, URL en bronpublicatiedatum. Aparte `market_monitor:index_create` en `market_monitor:index_review` naast read; eigen invoer kan niet goedgekeurd worden. Een nieuwe revisie maakt oudere bewijsregels ongeschikt voor nieuw scenario totdat de actuele revisie onafhankelijk is beoordeeld. De indexformule rekent per kostencomponent in integercenten met half-up afronding; alle vijf componenten zijn verplicht, ontbrekend bewijs bij een positief bedrag blokkeert het totaal. Een nieuwbouwreeks wordt niet gebruikt voor onderhoud of renovatie, prognose is expliciet een scenario. Geen automatische wijziging van domeinrecords. Handmatig overgenomen indexen zijn geen automatische StatLine-indeximport.

De CBS-documentatie en de IPLO-abonneerpagina bevestigen de feedlinks; live Office-test transport blijft open. De RVO open-data JSON-endpointstructuur is bekeken (created, changed, relative URL); dekking/paginering nog niet vastgesteld. Geen volledige RVO-weekdekking claimen.

## Uitbreiding: bronbeoordeling en weekconcept
Bronnotitie met classificatie, praktische consequentie, aanbevolen actie en (bij definitieve regels verplicht) officiële referentie. Gescheiden assessment_create/assessment_review; vierogenprincipe, bronhash en actuele revisie gecontroleerd onder dezelfde importlock. Weekconcept vastleggen met report_create, onveranderlijke bron-/beoordelingssnapshot en hash, herhaalde gelijke vastlegging idempotent. Concept-PDF via het bestaande Rapportagestudio-draftcontract en OfficeReportPdfRenderer. Geen formele Rapportagestudio-opslag, nummeruitgifte of verzending; de bestaande report-contextgate kent geen company-context. Geen automatische toepassing. RVO blijft partial totdat paginering en live dekking zijn bewezen.

## AI-impactprotocol (in bouw; nog niet aangesloten op dossiers)
Bestaande ondertekende `/v1/agent/propose`, budget/replay-guard en niet-opslag providertransport hergebruikt. Nieuw kind `market_impact`: maximaal dertig gealiaste kandidaten, maximaal vijf impactbevindingen, financiële richting zonder verzonnen bedragen, kwaliteit, levensduur, uitvoering, argument en verificatiestap. Alleen aangeboden referenties zijn geldig; dubbele/onbekende referenties en extra actie- of bedragvelden worden geweigerd. Geen externe tools of wijzigingen. Standaard uit: Office `OFFICE_TEST_AI_MARKET_IMPACT_ENABLED` en `OFFICE_TEST_AI_MARKET_IMPACT_PRIVACY_VERIFIED`, Worker `OFFICE_AGENT_MARKET_IMPACT_ENABLED` en `OFFICE_AGENT_MARKET_IMPACT_PRIVACY_VERIFIED`. Nog geen HTTP-gebruikersroute voor deze functie: eerst concrete Calc/MJOP/project-ACL, actualiteitstokens, gegevenspreview, expliciete toestemming en voorstelopslag met vierogenbeoordeling koppelen. Geen provideractivatie of live gegevensproef in CI.

## Bewezen centrale branch-CI
- [49258372862](https://github.com/JohnBN1970/brebo-office/actions/runs/49258372862): bronbasis.
- [49259126284](https://github.com/JohnBN1970/brebo-office/actions/runs/49259126284): indexregister en scenario's.
- [49259845170](https://github.com/JohnBN1970/brebo-office/actions/runs/49259845170): RVO, bronbeoordeling en weekconcept-PDF.
Alle drie: browser/core/AI/source gate geslaagd; release- en acceptatiejobs op ontwikkelbranch overgeslagen, geen Office-test-uitrol.

## Native impactcontext (in bouw)
Herbruikbare read-only adapter voor concept-Calc, receptmetadata, MJOP/DMJOP en projectbouwdelen. Hergebruikt de bestaande domeinrechten en Calc-revisietoken; lokale recordidentiteiten, hashes en financiële grondslag worden gescheiden van maximaal 30 gealiaste kandidaatlabels. Geen gegevensverzending of wijziging door deze adapter. CI op de vorige AI-protocolhead 875f97cb is groen: https://github.com/JohnBN1970/brebo-office/actions/runs/49260653110. Nieuwe dossiercontexttests nog te verifiëren; gebruikerspreview, opslag en beoordeling volgen.
