# PR #2271 — mergevoorbereiding en blokkades (7 december 2026)

**Scope:** alleen `fix/office-audit-regressions-20261207` naar `develop`. **Geen merge, databaseactivatie of VPS-uitrol zonder afzonderlijk akkoord.**

## Bevestigd
- PR #2271 is OPEN, DRAFT, base `develop`, head `7b14559e7b935273035e9ecc9804c04bc6a71179`.
- GitHub rapporteert `mergeable=true`, `mergeable_state=clean` (dit is alleen syntactische samenvoegbaarheid).
- Alle 44 Actions-runs voor die head zijn succesvol.
- VPS geïsoleerde restore `brebo_office_restorecheck_20261207`: van 157 naar 162 tabellen, vijf intake-tabellen, zeven foreign keys; migratie PASS.
- Functionele restoretest: intake, attributie, idempotentie, geautoriseerde leadlink, actorregistratie, weigering, conflict en cleanup PASS.
- VPS lokale tests: euroformatter, personeelsvaardigheden en Marketing-authenticated HTTP PASS.
- De lokale wijziging aan `packages/brebo-mail-gateway/src/Infrastructure/MaildirMailboxStore.php` in de VPS-werkmap is niet gecommit of teruggedraaid.

## Nog te verifiëren vóór merge
1. PR #2271 heeft 131 gewijzigde bestanden en 294 commits; overlap met PR #2267 (87 paden) en #2270 (4 paden). Reconcileer semantische wijzigingen en controleer migratievolgorde; de groene CI bewijst geen gezamenlijke runtimeacceptatie.
2. De oorspronkelijke 49-punten-audit is nog niet integraal opnieuw uitgevoerd. De drie genoemde regressies zijn wel afzonderlijk groen.
3. De nieuwe intake-tabellen zijn alleen op de geïsoleerde restore aangebracht; de centrale Office-test-migratieregistratie en featureflag-activatie zijn niet bewezen.
4. De daadwerkelijke ingelogde Office-test gebruikersketen (Deal → Calculatie → Offerte → Uitgifte → Acceptatie → Project → Werkbegroting) is op de huidige head niet integraal geaccepteerd.
5. Een merge op `develop` triggert `.github/workflows/office-test-all-modules-auto.yml` met potentieel Office-test-uitrol. Eerst expliciet uitrolakkoord en rollback-gereedheid vastleggen.
6. Verifieer vlak vóór merge opnieuw de actuele `develop` HEAD, branchbeveiliging, verplichte checks en open overlappende PR's.

## Beslissing
**MERGE=BLOCKED_PENDING_INTEGRATION_ACCEPTANCE.** Geen GO afgeven op basis van uitsluitend 44/44 CI en geïsoleerde databaseproeven.

## Bron
- https://github.com/JohnBN1970/brebo-office/pull/2271
- https://github.com/JohnBN1970/brebo-office/pull/2267
- https://github.com/JohnBN1970/brebo-office/pull/2270
- `AGENTS.md`
- `docs/OFFICE_TEST_DEVELOPMENT_PIPELINE.md`
