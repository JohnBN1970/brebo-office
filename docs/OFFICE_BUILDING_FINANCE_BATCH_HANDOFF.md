# Office — functionele batch gebouwendossier en Finance

Deze tijdelijke PR-overdracht staat afzonderlijk van de centrale status om gelijktijdige saneringswijzigingen niet te overschrijven. Na de functionele merge wordt de centrale status bijgewerkt met test- en uitrolbewijs.

## Functionele batch gebouwendossier en Finance — 9 december 2026

- Bron `41574970ddc67c479dc8f312984beadebfc4b77b` bevat de merges #2314 en #2316. Werkbranch `fix/office-building-finance-workspace`.
- Gebouwdossier: navigatie binnen bestaande dossieronderdelen, externe CSS, geen wijzigingen aan queries of schrijfacties. Finance: uitgaande bankregistratie vanuit de bestaande boeking bij Inkoopfacturen, ontvangsten afzonderlijk bereikbaar, oude betaalroute behouden voor bankcontrole; bestaande Ledger, CSRF, revisie en ACL blijven leidend. Geen migratie, website- of productieaanpassing.
- CI, merge en ingelogde Office-test-acceptatie zijn nog niet bevestigd.

- PR #2319: integreert saneringsbatches #2317 en #2318 (develop `0dcc4c10`). Finance-formulierstijlen gecentraliseerd; bestaande Bank-route behouden en de ontbrekende administratie-route in OfficeMount geregistreerd. Nieuwe bronpoort en acceptatie nog open.

- Saneringsbatch #2320 eveneens geïntegreerd (`ebe49012`). Eerste CI-run 48407894478 geslaagd op de oorspronkelijke commit; geïntegreerde versie vereist een nieuwe bronpoort.

- #2319: alle 23 PR-workflows geslaagd op `f65d4891`; mergeconflict in overdracht door parallel gemergede saneringsbatch #2321. Deze is inhoudelijk behouden en geïntegreerd. Verkoopfacturen en Finance-dashboard gebruiken externe CSS, grafiekwaarden blijven data-attributen/SVG-geometrie, klant- en leverancierslinks gebruiken bestaande rolfilters. Centrale VPS-installer controleert nu de drie nieuwe CSS-assets. Nieuwe bronpoort en ingelogde acceptatie vereist.

- #2322 geïntegreerd vanaf develop `f87ef35f`. Centrale status van develop integraal behouden; geen functionele bronconflicten. PR #2319 blijft op dezelfde werkbranch. Nieuwe CI vereist.
