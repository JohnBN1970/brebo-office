# VPS Office-test via GitHub Actions

The existing central workflow `.github/workflows/office-test-all-modules-auto.yml` owns the VPS deployment job. There is no second deployment pipeline. Its source gate runs on PRs, and VPS deployment is opt-in on develop only. When VPS_OFFICE_TEST_DEPLOY_ENABLED=true, the legacy shared-hosting deployment job is skipped; only the VPS receives new test releases.

## One-time setup

1. Configure an SSH key restricted to the VPS `brebo-deploy` account. The account must be able to update `/srv/brebo/office-test/releases`, `current`, and the cached repository. Do not reuse the old shared-hosting SSH identity.
2. In GitHub, create environment `office-test-vps`. Configure secrets `VPS_OFFICE_TEST_HOST`, `VPS_OFFICE_TEST_PORT`, `VPS_OFFICE_TEST_USER` (exactly `brebo-deploy`), `VPS_OFFICE_TEST_SSH_KEY`, and `VPS_OFFICE_TEST_HOST_KEY` (verified full known_hosts entry; never acquire by blindly trusting a first connection).
3. Configure repository variable `VPS_OFFICE_TEST_DEPLOY_ENABLED=true` only when the account and secrets are ready. Before that, the job is intentionally skipped.
4. Keep DB credentials and PHP-FPM pool settings on the VPS, outside Git. A separate privileged one-time provisioning operation is required for PHP-FPM configuration; this deployment job does not edit system configuration or activate the router.
5. Check that the isolated test hostname and local TLS are working. The deployment health check accepts HTTP 503 while the router is deliberately fail-closed; this is a deployment health check, **not login acceptance**.

## Behavior

On a develop commit, after the central source gate passes, the VPS job fetches that exact commit, builds an immutable Office-test release, atomically switches `current`, and checks HTTPS locally. An unexpected HTTP result triggers a symlink rollback. It never touches the production domain, website, Zoho, or production DB.

Do not interpret a green VPS deployment as proof of session/login functionality. Add separate end-to-end login acceptance before enabling the router for users. Never paste passwords into logs.

## Dashboard activation on the existing VPS

The dashboard suite is already included in develop. Deploying its source does not activate the PHP-FPM feature flags or install the presentation preferences table. As root, the bounded helper in the active release can inspect and activate only this component:

```sh
php /srv/brebo/office-test/current/deployment/vps/activate-dashboard-suite.php --plan
php /srv/brebo/office-test/current/deployment/vps/activate-dashboard-suite.php --apply
```

It requires the already-active VPS test router, the exact `brebo_office_test` database/user, the existing root-private database environment and dedicated PHP 8.3 test pool. It creates only the existing preference table if absent, preserves business data, makes a private pool backup, validates PHP-FPM before reload and restores the old pool if validation/reload fails. Credentials are never printed. The unprivileged GitHub deploy account cannot run this activation.

After activation, verify `/office-test/mijn-dashboard?view=projects`, `finance`, `quality`, `builder`, and `wallboard` at `https://office-test.brebobv.nl`, including authenticated saving and monitor privacy. A release health check or anonymous login redirect is not functional acceptance.


## CompanyControl Sandbox — ontwikkelopdrachten (#2485)

De ontwikkelopdrachtfunctie gebruikt de bestaande Office-test-router, de echte Office-sessie, de sitebeheerder-ACL, de exacte testdatabase en de actuele immutable VPS-release. De POST vereist een exacte HTTPS-Origin, sessiegebonden CSRF, release-identiteit en een unieke aanvraagreferentie. De webapp heeft geen GitHub-token, productiecredential, shell- of deploymentbevoegdheid.

De provider-neutrale lokale broker (`companycontrol-development-broker.py`) registreert aanvragen duurzaam in een private SQLite-transportwachtrij. Dit is geen tweede ontwikkeladministratie: na externe ontvangst blijft de ontwikkeltracker leidend. Het overzicht toont eigen registratie- en overdrachtsbewijzen en, indien afzonderlijk geactiveerd, de actuele externe issuestatus; geen geschatte ontwikkelvoortgang. Een interne registratie wordt niet vanzelf extern gepubliceerd. Een externe aanvraag kan uitsluitend naar de vaste, bevestigde issuebestemming; geen PR, merge, workflow, automatische AI-uitvoering of release starten. De eerste adapter gebruikt GitHub, een toekomstige adapter kan een besloten eigen tracker gebruiken zonder de PHP-bediening te wijzigen.

### Voorwaardelijke eenmalige inrichting (bevoegd VPS-beheer)

Niet automatisch installeren of activeren vanuit GitHub CI. Eerst PR-review, merge en bewezen actieve testrelease. De meegeleverde service- en timerbestanden zijn bronvoorstellen, geen geïnstalleerde units.

- Verifieer de actuele FPM-pool en procesidentiteit. De oude provisioningbron gebruikt `brebo-deploy` als FPM-gebruiker; die gedeelde deploy-identiteit is **niet** toegestaan als brokerpeer. Vereist is een aantoonbaar afzonderlijke sandbox-FPM-account, niet root, www-data, brebo-deploy, de brokeraccount of een productieaccount. Beoordeel eerst bestaande opslagrechten, sessies en test-DB-grants; wijzig het account niet blind.
- Provision een afzonderlijke niet-root systeemaccount/groep `brebo-office-test-development` zonder shell- of productiebevoegdheid. De geverifieerde sandbox-FPM-account krijgt uitsluitend sockettoegang via deze groep; geen toegang tot de private state- of credentialbestanden. De broker verifieert de Linux peer-UID naast de socketpermissies. PHP is de vertrouwde menselijke autorisatiegrens.
- Installeer uitsluitend gereviewde, hash-gecontroleerde kopieën van het brokerscript en de systemd-units, buiten de door deploy beschrijfbare releasemap, root-owned onder `/usr/local/libexec/brebo-office-test-development/` en `/etc/systemd/system/`. De lokale service gebruikt alleen AF_UNIX, de state-directory is 0700, en de socketdirectory 0750 met socket 0660. Geen gedeelde productiestorage.
- Maak root-owned `/etc/brebo-office-test-development/serve.env` met uitsluitend `CC_DEV_FPM_PEER_USER=<geverifieerde afzonderlijke test-FPM-account>`. Verifieer serviceconfiguratie, account, groep, rechten en socket. Zet `OFFICE_TEST_DEVELOPMENT_REQUESTS_ENABLED=enabled` uitsluitend in de testpool na succesvolle lokale serviceproef. Standaard blijft de knop uit.
- Test eerst een fictieve interne opdracht via de echte ingelogde browser: opslaan, herladen, dubbele POST met dezelfde referentie, andere gebruiker, verkeerde Origin/CSRF, onjuiste host, uitgeschakelde flag. De centrale bronpoort oefent het lokale socketprotocol, SQLite en een mock-provider, maar bewijst geen VPS-acceptatie.
- Externe issue-overdracht is apart opt-in. Behoud `CC_DEV_ISSUES_DISPATCH_ENABLED=false`, `CC_DEV_ISSUES_STATUS_ENABLED=false` en `CC_DEV_PUBLIC_ISSUES_ENABLED=false` in root-owned `dispatch.env`. Gebruik pas bij bevoegde activering een afzonderlijke fijnmazige credential voor uitsluitend de vaste repository, metadata lezen en issues schrijven; geen contents-, Actions-, secrets- of deploymentrechten. Bewaar deze root-private als systemd LoadCredential-bron `github-issues-token`, nooit in de database, PHP, browser of Git. De dispatchunit gebruikt TLS, een vaste API-host, vaste repo, geen redirects, en controleert werkelijke zichtbaarheid vóór de create-call. De timer blijft uit tot een fictieve toegestane praktijkproef aantoonbaar is bevestigd. Statuslezing kan afzonderlijk worden ingeschakeld met `CC_DEV_ISSUES_STATUS_ENABLED=true`, zonder nieuwe issues aan te maken zolang dispatch uitstaat. Dezelfde opt-in worker doet maximaal één verzending óf één statuslezing per run; statuslezing wordt bij een continue verzendachterstand uitgesteld. Alleen een eerder bevestigd eigen ontvangstnummer in dezelfde vaste repository mag worden gelezen; de transportreferentie en actuele toegestane zichtbaarheid moeten opnieuw overeenkomen. Geen externe tekst, gebruikersnamen of ruwe responses opslaan in de statusprojectie. Een gesloten issue betekent uitsluitend afgesloten bij het ontwikkelteam, niet functioneel goedgekeurd of live. Ontbrekend of ouder dan 30 minuten bewijs wordt als onbevestigd getoond. Test vóór activering open, gesloten, verkeerde ontvangstref, gewijzigde zichtbaarheid, onbereikbare tracker en verouderde status met fictieve gegevens.
- Privé-only aanvragen mogen nooit naar een openbaar project. Openbare overdracht vereist zowel expliciet akkoord op die specifieke tekst in het formulier als aparte beheeropt-in. Standaard intern/afgeschermd; geen klantgegevens, tokens, documenten, persoonsnamen of dossiercontext overzetten. Externe trackerzichtbaarheid is ook een beheerafspraak: verander deze niet tijdens verzending.
- Bij een onzekere uitkomst of crash tijdens create-call wordt niet automatisch opnieuw verzonden. Controleer het ontvangstbewijs en de unieke transportreferentie in de tracker vóór enig handmatig herstel. Geen automatische requeue van sending/uncertain/blocked; vooralsnog is herstel een bevoegde beheeractie. De lokale service blijft nieuwe interne opdrachten registreren. De huidige UI heeft nog geen overdracht van al opgeslagen interne concepten; dat is een vervolgstap.
- Beheer de private transportopslag met afgescheiden back-up, toegangscontrole, bewaartermijn en gecontroleerde verwijdering; geen automatische export van interne teksten naar Git. Bij terugdraaien: stop eerst de dispatchtimer, zet de testflag uit en stop de lokale service; behoud de transportontvangstbewijzen. Nooit automatisch verwijderen of een externe aanvraag opnieuw aanmaken.

Geen productie-release, DNS/TLS-aanpassing, FPM-accountwijziging, credentialinstallatie, service-start of werkelijke issue-overdracht in deze bronbatch.
