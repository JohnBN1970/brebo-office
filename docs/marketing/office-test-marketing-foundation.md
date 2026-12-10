# CompanyControl — Marketing aansluiten

## Uitbreiding: Marketing als eigenaar van content en kanalen

De vervolgbatch op actuele develop breidt de oorspronkelijke CRM-resultatenwerkplek uit met één native redactie en afzonderlijke werkplekken voor websiteprojecten, 12Build en websitecontrole. De oorspronkelijke CRM-cohorten blijven behouden. De onderstaande technische grenzen van de eerste batch blijven gelden waar ze niet expliciet zijn uitgebreid.

| Onderdeel | Functioneel eigenaar | Canonieke bron en verbinding | Bewezen grens vóór livevrijgave |
| --- | --- | --- | --- |
| 12Build | Marketing | Genormaliseerde uitnodiging → canonieke intake `twelvebuild` → gecontroleerde koppeling → bestaande CRM-lead | Native leeswerkplek en pure mapper; geen bewezen actuele API-configuratie, paging of duurzame synchronisatie |
| Projecten op de website | Marketing | Openbare presentatie verwijst naar bestaand `office_projects`-dossier; project, gebouw en documenten blijven Office-bronnen | Privéconcept/preview; native publicatieadapter en websiteconsumer ontbreken |
| Websitecontrole | Marketing | Expliciete controle van de vaste publieke startpagina, robots.txt en sitemap.xml | Werkelijke HTTP-/inhoudsobservatie met datum; geen automatisch interval, historie, Search Console of GA4 |
| Webteksten en SEO | Marketing | Gemeenschappelijk contentconcept met bronfeiten, titel, tekst, SEO-velden, CTA en landingspagina | Redactie/preview/export-import; centrale opslag vereist de gecontroleerde nieuwe schemagate en Marketingrechten |
| Google Ads en SEA | Marketing | Dezelfde redactie met doelgroep, doel, regio, zoekwoorden, koppen, omschrijvingen, gewenste planning en budget | Concepten; geen Ads-account, externe creatie, activatie of uitgaven |
| Social media | Marketing | Kanaalvariant LinkedIn/Facebook/Instagram met tekst, beeldreferentie en gewenst moment | Concepten; geen kanaalverbinding, geplande externe taak of gepubliceerde post |
| AI-voorstellen | Marketing, met bestaande AI-infrastructuur | Expliciet gekozen broninhoud → bestaande gesigneerde Integration API → bestaande provider → voorstel → menselijke beoordeling | Nieuwe Marketingcontractcode standaard uit; worker/runtime niet als actief claimen zonder afzonderlijk bewijs |

### Redactie en exacte revisies

- Eén formuliermodel ondersteunt web/SEO, websiteproject, Google Ads en social media. Kanaalafhankelijke velden worden interactief zichtbaar. Onvolledige concepten blijven bewerkbaar; invoerfouten behouden de ingevoerde tekst. Campagne blijft exact het bestaande vrije CRM-veld, inclusief hoofdletters en spaties. Er wordt geen externe campagne-ID uit een naam afgeleid.
- De privépreview escaped alle inhoud en haalt geen afbeeldingen of opgegeven URL's op. Een JSON-download kan als nieuw concept worden geopend. De import neemt geen goedkeuring, actor, record-ID, rechten of publicatiestatus over. Zonder centrale opslag wordt expliciet gemeld dat sluiten/herladen het formulier niet bewaart.
- De eigen `office_marketing_content_revisions` is een append-only redactionele opslag, geen tweede CRM, projectledger of documentenarchief. De primaire sleutel `(content_id, revision)` bewaakt gelijktijdige verwerking. Elke rij heeft actor, auteur, actie, toestand, exacte inhoudshash, optionele beoordeelde revisie en toelichting. Projectmetadata moet met de gehashte inhoud overeenkomen.
- `draft → review → approved` betreft alleen inhoudelijke goedkeuring. De auteur kan de eigen tekst niet goedkeuren. Terugsturen vereist toelichting. Wijzigingen na goedkeuring leveren een nieuwe conceptrevisie op; historisch bewijs blijft intact. Archiveren wist geen historie. Er is geen `published`-actie zonder een daadwerkelijk aangesloten publicatieketen.
- Iedere POST behoudt zijn oorspronkelijke verwachte revisie. Bij een intussen gewijzigde tekst geven ook preview, prompt en AI een conflict; de gebruiker kan eigen invoer downloaden maar ontvangt geen verse opslag-/goedkeuringstoken. Niet-opgeslagen tekst toont geen goedkeuracties. Beoordeling vereist daarnaast de hash van de getoonde opgeslagen revisie.
- Hergebruik is uitsluitend vanuit de exact gekozen huidige goedgekeurde bronrevisie. Een nieuwe kanaalvariant is weer een concept; bron-ID, revisie en hash blijven herleidbaar. Bestaande bronfeiten blijven intact, ook als de publicatietekst langer is dan het bronfeitenveld. Media hebben een afzonderlijke vrijgave nodig.

### Rechten en activering

Bestaande Marketing-/CRM-resultaten en opgeslagen intake behouden het bestaande actieve-accountleesbereik. Een preview van eigen invoer en de begrensde controle van de vaste openbare website bewaren geen bedrijfsrecords. Centrale content vereist expliciet `marketing/read`; opslaan `marketing/edit`, beoordelen `marketing/review`, AI `marketing/ai` plus bewerkrecht. Projectgebonden inhoud vereist ook actuele canonieke projecttoegang. Geen van deze grants wordt uit CRM-bewerkrecht afgeleid of automatisch toegekend. De catalogus past projecttoegang vóór de resultaatlimiet toe.

Centrale opslag vereist `OFFICE_MARKETING_CONTENT_SCHEMA_VERIFIED=enabled` én een geslaagde leescontrole van alle vereiste kolommen. Het ene additieve SQL-bestand is geregistreerd in de bestaande shared-hostinginstaller, met checksumledger, exacte tabel/kolom/PK-controle en zonder rechten of flags te activeren. De huidige VPS-release-route voert deze installer niet uit. De bestaande bevoegde VPS-schema-/activatieroute blijft dus een echte voorwaarde; er is geen nieuwe sudo-, HTTP-migratie- of deploymentroute gemaakt.

De AI-client gebruikt het vaste endpoint `/v1/marketing/propose`, contract `marketing-proposal-v1`, expliciete actor, inhoudstype en dezelfde SHA-256 als de opgeslagen content. Native activering vereist de bestaande AI-voorstelflag, de bewezen contractmarker en het bestaande gedeelde geheim. De worker vereist bovendien `MARKETING_AI_PROPOSALS_ENABLED=enabled`; deze wordt niet in de standaardconfiguratie gezet. HMAC, tijdvenster, begrensde UTF-8-body, dezelfde ReplayGuard en UsageGuard/budgetreservering gaan vóór de bestaande provider. Alleen tekst met `humanReviewRequired=true` en `suggestedTools=[]` wordt geaccepteerd. Geen fictief project-ID, tweede provider, mail-, advertentie- of publicatietool. Workeruitrol is een afzonderlijk beschermd productietraject en wordt door deze Office-test-batch niet gestart.

### Websitecontrole en echte meetgegevens

Een gewone GET haalt niets extern op. De geauthenticeerde POST met CSRF leest maximaal drie vaste HTTPS-adressen op `brebobv.nl`, met korte tijdslimieten, begrensde inhoud/headers, TLS-controle, publieke DNS-validatie en gepinde IP-bestemming. Redirects, proxycredentials en verwijzingen in ontvangen inhoud worden niet gevolgd. De uitkomst wordt alleen gedurende de sessie getoond, met het werkelijke meetmoment.

HTTP-fout, redirect en niet vastgestelde bereikbaarheid blijven afzonderlijk. Titel, meta-omschrijving, H1, canonical, robots-instructies en sitemapvermeldingen zijn observaties; ze bewijzen geen indexatie, ranking, bezoekers, conversies of omzet. Stilte in intake wordt niet als website-uitval gebruikt. Google Ads-kosten, bereik en resultaten blijven onbekend zonder echte meetbron, account, valuta, tijdzone en meetperiode.

### Externe aansluitingen die nog werkelijk moeten worden afgemaakt

- 12Build: huidige private configuratie en aangewezen API-gebruiker verifiëren, exacte uitnodigings-/pagingcontracten bevestigen, gerichte transportbasis uit #1939 afronden, duurzame synchronisatie/review en canonieke idempotente handoff aansluiten. Bronvalidatie blijft intact; `12build` is de leverancier, `twelvebuild` de nieuwe canonieke broncode. Historische registraties blijven alleen-lezen.
- Website: de legacy publicatiebasis en huidige websiteprojectnodes zijn geen native contentadapter. Een release-/intrekkingscontract en consumer van exacte goedgekeurde revisies ontbreken nog. Bestaande openbare websitecontent wordt niet door deze code gewijzigd.
- Google Ads: OAuth en Cloud-projecttoegang vaststellen, account/valuta/tijdzone expliciet koppelen, externe creatie gescheiden van budgetactivering implementeren. Een toekomstige campagnecreate moet expliciet gepauzeerd zijn; geen statusdefault gebruiken. Een gemiddeld dagbudget is geen harde daglimiet en een interne budgetgrens is geen actieve Google Ads-spendcap.
- Social: per kanaal de juiste accountrechten, mediarechten, bevestigde externe post-ID en fout-/herhaalafhandeling aansluiten. Een gewenste datum is geen gepubliceerde of extern ingeplande post.

Primaire technische bronnen, gecontroleerd 9/10 december 2026: [Google Ads-toegang](https://developers.google.com/google-ads/api/docs/api-policy/developer-token), [toegangsniveaus](https://developers.google.com/google-ads/api/docs/api-policy/access-levels), [responsive zoekadvertenties](https://developers.google.com/google-ads/api/docs/responsive-search-ads/overview), [campagnecreatie](https://developers.google.com/google-ads/api/docs/campaigns/create-campaigns) en [budgetten](https://developers.google.com/google-ads/api/docs/campaigns/budgets/overview). De actuele documentatie vermeldt Cloud-projecttoegang/OAuth na uitfasering van developer tokens; oude instructies hierover niet als huidige activeringsvoorwaarde overnemen.

### Test- en vrijgavebewijs

De bestaande centrale bronpoort bewaakt alle nieuwe PHP-gedrags- en HTTP-proeven, dezelfde MySQL-service voor echte schema/revisie/reviewproeven, begrensde AI-workerfixtures zonder providerverzoek en de uitgebreide bestaande Chromiumwerkplekproef. De centrale VPS-route controleert ook de nieuwe bronbestanden en redactie-JavaScript. De uiteindelijke PR-beschrijving bevat definitieve headcontroles, exacte uitgerolde SHA, ingelogde proeven en de resterende runtimeblokkades. Een code-/fixtureproef is geen bewijs van een actieve externe koppeling.


**Ontwikkelbasis:** 9 december 2026, develop `077a589d0a523f97e657785da8d799bfa6b1fb71`.
De actuele PR, bronpoort, uitrol en acceptatie staan in [de centrale ontwikkelstatus](../OFFICE_DEVELOPMENT_STATUS.md). Een bronproef of loginredirect is geen ingelogde gebruikersacceptatie.

## Werkruimte en gegevens

Marketing is een leesvenster op de bestaande acquisitieketen. CRM blijft eigenaar van leads en deals; Intake bewaart de oorspronkelijke bronaanvragen en gecontroleerde koppelingen. Documenten en projecten worden geopend via hun bestaande geautoriseerde dossiers.

| Scherm of verbinding | Gedrag |
| --- | --- |
| Marketingoverzicht | Jaar ontvangen, bron en exacte campagnenaam; aantallen leads, bestaande gekoppelde deals, conversie en ontbrekende campagnenamen |
| Bron- en campagnegroepen | Volledige SQL-totalen per selectie; maximaal 200 zichtbare groepen, 500 filteropties en twintig recente dossiers |
| Doorklik naar CRM | Jaar, bron en campagne blijven behouden; `resultaten=alle` opent een leeslijst met ook geconverteerde en gearchiveerde leads |
| Gewone leadwerkvoorraad | Bestaande standaardselectie van actieve, nog niet geconverteerde leads blijft behouden |
| Nieuw leadformulier | Een gekozen bestaande actieve bron en campagnenaam kunnen worden vooringevuld; de bestaande validatie en schrijfrechten blijven gelden |
| Lead → Deal | De bestaande conversiekoppeling is aanklikbaar |
| Deal → herkomst | Teruglink naar de oorspronkelijke lead en het bijbehorende Marketingresultaat |
| Gecontroleerde intakeherkomst | Alleen bestaande, geverifieerde intake-leadlinks; broncode, campagne-ID en eerste contactkanaal blijven afzonderlijk herkenbaar |
| Intake koppelen | Het bestaande formulier accepteert gecontroleerde contextvoorinvulling; POST blijft een expliciete identiteitbevestiging, CSRF en actuele CRM-bewerkrechten vereisen |
| Materiaal en projectreferenties | Links naar bestaande Documenten en Projecten; de doelroute handhaaft project- en documenttoegang |

## Telregels

Het CRM-overzicht gebruikt het ontvangenjaar van de lead. De uitkomst is de **huidige** stand van die jaargroep, geen reconstructie van een historische peildatum. Geconverteerde, afgewezen en gearchiveerde leads blijven meetellen als historische resultaten.

- Ontvangen leads: alle leads in de geselecteerde jaargroep, inclusief apart getoonde junk.
- Geldige leads: alle leads in die selectie behalve junk.
- Leads met een deal: geldige leads met een positieve koppeling naar een daadwerkelijk bestaand dealrecord.
- Deals: afzonderlijke bestaande deal-ID's van die geldige leads.
- Conversie: geldige leads met een bestaande deal gedeeld door alle geldige leads. Zonder geldige leads is er geen percentage.
- Zonder campagnenaam en onbekende bron: aandachtspunten bij geldige leads.
- Ontbrekende tabellen of brongegevens geven “Niet beschikbaar”; een geslaagde lege selectie geeft nul aantallen en geen conversiegrondslag.

Een campagnenaam is het bestaande vrije tekstveld op de lead. De selectie en groepering vergelijken de tekst exact, ook bij een MySQL-collation die normaal hoofdletters en spaties samenvoegt. Een dergelijke tekstwaarde wordt nooit als gecontroleerde campagne-ID behandeld.

De intakeweergave heeft een **eigen ontvangenjaarscohort**. Bron- en campagnefilters van CRM worden daar niet stilzwijgend op toegepast. Meerdere intakes kunnen bij één lead horen: afzonderlijke aanvragen, gekoppelde aanvragen en afzonderlijke gekoppelde leads worden daarom apart geteld. Een link telt alleen met een bestaande lead, vastgelegde controleur en controledatum.

Geen offertewaarde als omzet, geen verzonnen campagnebudgetten, kosten of ROI en geen automatisch samengestelde klantidentiteit.

## Herstel in de intakeketen

`OfficeCanonicalIntakeBuildingHandoff` ontving al gevalideerde Marketing-attributie, maar gaf die niet als vierde argument door aan `OfficeCanonicalIntakeRepository::register`. Dat veroorzaakte verlies in de werkelijke gebouw-/ontvangstketen. De bestaande opslag, idempotentie en conflictcontrole worden nu volledig gebruikt.

De bestaande MySQL-proeven voor de handoff en de HMAC-beveiligde receiver controleren campagne-ID, broncode en kanaal na opslag, identieke herlevering en weigering van een conflicterende herlevering. De HTTP-ontvanger accepteert uitsluitend twee concrete geïsoleerde configuraties:

| Router/host | Database en gebruiker |
| --- | --- |
| Bestaande testmount op `brebobv.nl`, geen VPS-router | `u213420663_office_test` |
| Native testhost `office-test.brebobv.nl` met VPS-router ingeschakeld | `brebo_office_test` |

De ontvanger controleert ook de werkelijk geselecteerde database. De bestaande receiverflag, bronsecrets, TLS, HMAC, nonce en payloadgrenzen blijven verplicht. Deze wijziging configureert of activeert geen websitezender.

## Activering, rechten en vormgeving

`OfficeMarketingAvailability` bepaalt gezamenlijk de zichtbaarheid voor menu, startpagina en controller. De leeswerkruimte vereist de testmount, bestaande CRM-activatie, sessie-/loginconfiguratie en de CRM-leadschemagate.

De bestaande native VPS-index activeert deze leesprojectie bij een nog niet ingestelde Marketingflag, nadat de exacte release-, host-, TLS- en routergrenzen zijn gepasseerd. Een expliciete operatorwaarde zoals `disabled` wordt nooit overschreven. Er worden geen FPM-bestanden, schema's, schrijfflags, ontvangers of externe transports aangepast. Terugzetten van de release zet ook deze activeringscode terug.

Ieder verzoek gebruikt de bestaande Office-sessie en actuele actieve accountcontrole. Het leesbereik is gelijk aan de bestaande CRM-leadwerkruimte. Alleen de bestaande koppelcontroller schrijft, met actuele bewerkrechten en controle op het schrijfmoment.

Statische vormgeving staat in `resources/office-marketing.css`. Het scherm gebruikt de gedeelde CompanyControl-navigatie, kleuren en dag-/nachtmodus; formulieren hebben zichtbare labels en de kaarten en lijsten passen op smalle schermen.

## Verificatie

De bestaande centrale bronpoort bevat:

1. De gedeelde beschikbaarheids-/activeringsgrenzen en exacte ontvangeromgevingen.
2. De read-modelproef op SQLite en MySQL 8 met herleidbare aantallen, exact tekstfilter, dubbele intakekoppelingen, junk, archief, ontbrekende bronnen en veilige lege resultaten.
3. Echte PHP-HTTP-verzoeken op de Marketing-controller en CRM-handlers met fictieve records, sessies, rechten, CSRF, filters en dossierlinks.
4. De bestaande Chromium-werkplekproef, uitgebreid met Marketing met gegevens, zonder gegevens en met ontbrekende bron op 1440/390 px in dag-/nachtmodus.
5. De bestaande MySQL-handoff- en beveiligde-receiverworkflows, uitgebreid met attributiebehoud en conflictcontrole.

De centrale VPS-uitrol controleert het stylesheet, actieve release-SHA, bronbestanden en de anonieme Marketing-respons. `LOGIN_REQUIRED` bewijst de beveiligde ingang; de echte ingelogde gegevens- en doorklikproef blijft een afzonderlijk acceptatiepunt.

## Afbakening ten opzichte van oudere ontwikkeling

PR [#2033](https://github.com/JohnBN1970/brebo-office/pull/2033) bevat een oudere conceptbasis voor campagnebeheer en expliciete campagnelinks. Die vereist nog schema-installatie en volledige per-gebruikerautorisatie. De tabellen worden niet blind geïnstalleerd of gemengd met het vrije CRM-campagneveld.

PR [#425](https://github.com/JohnBN1970/brebo-office/pull/425) bevat een oudere Drupal-publicatiebasis. Die wordt niet in native Office teruggebracht. In de oorspronkelijke batch #2327 waren campagneplanning, budgetbeheer, materiaalpublicatie, website/social-publicatie en campagne-CRUD geen onderdeel van de lees- en ketenaansluiting. De native vervolgbatch hierboven voegt redactionele concepten toe; externe publicatie blijft afzonderlijk open.

Geen tweede CRM, documentenopslag of factuuradministratie. Productie en de publieke website blijven buiten deze uitrol.

### Integratie met de gedeelde AI-motor en installatiebron

Integratie met calculatiebatch #2334 behoudt één provider en één centrale Integration API-proef. Marketing eist lege calculatie- en receptvoorstelarrays in het gedeelde providerantwoord; een schema-geldig antwoord met zulke voorstellen wordt geweigerd voordat een Marketingvoorstel teruggaat. De bestaande Marketingrespons blijft tekst met verplichte menselijke beoordeling.

De nieuwe Marketing- en Calc-AI-schemafiles staan beide in de bestaande `schema/`-reconciliatie. De verpakkingsproef controleert exacte bytes in candidate en ontwikkelbron; migratie-ID en SQL-checksum blijven ongewijzigd. Dit herstelt het installatiepakket en verleent geen VPS-databaserechten of runtimevrijgave.
