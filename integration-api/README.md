# BREBO Integration API

Cloudflare Worker voor de stateless analyse van communicatie uit BREBO Office.
De Worker kan niets verzenden of in BREBO Office wijzigen. Resultaten hebben
altijd `stored: false`, `sent: false` en verplichte menselijke controle.

De Worker begrenst analyses vooraf met een atomaire limiet per minuut en een
conservatief maandelijks tokenbudget. De budgetbewaking reserveert de maximale uitvoer plus een schatting van
de invoer; openbare webzoekacties reserveren extra token-equivalenten.
Dit is een technische gebruiksgrens, geen gegarandeerd factuurplafond:
zoektools, providerprijzen en werkelijk tokengebruik kunnen afwijken.

## Lokaal controleren

```bash
npm install
npm run check
```

De tests gebruiken uitsluitend fictieve waarden en een lokale, nagebootste
OpenAI-respons. Ze maken geen externe AI-kosten.

## Secrets

Maak voor lokale ontwikkeling een niet-gecommit bestand `.dev.vars`:

```text
OPENAI_API_KEY=<lokale testsleutel>
BREBO_SHARED_SECRET=<lang willekeurig omgevingssecret>
DOCUMENT_EXTRACTION_TOKEN=<lang willekeurig extraction-secret>
```

Voor Cloudflare worden deze waarden uitsluitend als secrets ingesteld:

```bash
npx wrangler secret put OPENAI_API_KEY
npx wrangler secret put BREBO_SHARED_SECRET
npx wrangler secret put DOCUMENT_EXTRACTION_TOKEN
```

Zet secrets nooit in `wrangler.jsonc`, Git, logs of Drupal-config-export.

## Limieten

- `MAX_ANALYSES_PER_WINDOW`: maximaal aantal toegestane analyses per venster.
- `RATE_WINDOW_SECONDS`: lengte van het analysevenster in seconden.
- `MONTHLY_TOKEN_BUDGET`: conservatief tokenbudget per UTC-kalendermaand.
- `MAX_EXTRACTIONS_PER_WINDOW`: maximaal aantal documentextracties per venster.
- `EXTRACTION_RATE_WINDOW_SECONDS`: lengte van het documentextractievenster in seconden.
- `MONTHLY_EXTRACTION_BUDGET`: maximaal aantal gereserveerde extracties per maand.

Een overschrijding geeft een generieke `429` terug. Alleen tellers en perioden
worden bewaard; nooit communicatie-inhoud, projectgegevens of AI-uitvoer.

## Productiedeployment en managed extraction acceptance

Wijzigingen onder `integration-api/**` worden via de centrale Office-test-CI
gevalideerd, inclusief een Worker dry-run. Een develop-merge publiceert de
gedeelde Cloudflare Worker niet. De bestaande workflow
`integration-api-deploy.yml` is uitsluitend handmatig en gebruikt de
beschermde Environment `production`. Publicatie vereist afzonderlijk
bevoegd releaseakkoord; start deze niet vanuit een Office-test-batch.
Na een bevoegde release voert de workflow een productie-smoke uit op
`/v1/internal/document-extraction`. Die acceptance bewijst dat het endpoint
zonder bearer-token fail-closed is en dat een synthetische PNG via de echte
Workers AI binding naar niet-lege tekst wordt omgezet. De smoke gebruikt geen
klantdata en bewaart het testdocument niet.


## Innovatie: openbare zoekfunctie afzonderlijk vrijgeven

De bestaande ondertekende agent-route krijgt uitsluitend na bevoegde
Worker-release en privacytoets de volgende bindings/flags (elk exact
`enabled`):

- `OFFICE_AGENT_PROPOSALS_ENABLED`
- `OFFICE_AGENT_INNOVATION_ENABLED`
- `OFFICE_AGENT_INNOVATION_PRIVACY_VERIFIED`
- `OFFICE_AGENT_INNOVATION_WEB_ENABLED`
- `OFFICE_AGENT_INNOVATION_WEB_PRIVACY_VERIFIED`

Ontbrekend/uitgeschakeld blokkeert de route. Behoud alle andere bestaande
bindings, secrets, Finance- en extractiefuncties; geen globale reset.
Verifieer modelbeschikbaarheid en ondersteuning van Responses API
`web_search`, prijs-/budgetlimieten en account-specifieke retentievoorwaarden.
`store:false` is geen bewijs van Zero Data Retention of afwezigheid van
misbruikmonitoring. Alleen apart vrijgegeven algemene vragen; geen
vertrouwelijke concepten, dossiers, persoonsgegevens of octrooidetails.
Referentie: https://developers.openai.com/api/docs/guides/tools-web-search
en https://developers.openai.com/api/docs/guides/your-data.

De lokale VPS-preflight en de fictieve ingelogde praktijkproef staan in
de centrale ontwikkelstraat. Een geslaagde routeprobe bewijst geen
werkelijke zoekactie of modelcompatibiliteit.
