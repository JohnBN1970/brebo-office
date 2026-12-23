# OnSite local MADLAD runtime

This is the persistent runtime counterpart to the offline 120-case MADLAD benchmark.

## Architecture

- Model: the pinned CTranslate2 MADLAD-400 3B INT8 directory produced by the approved pilot.
- Process: one long-lived systemd service; tokenizer and model load once at startup.
- Transport: private Unix socket only; no TCP listener.
- Authentication: HMAC-SHA256 over timestamp, one-time nonce, target language and source text.
- Replay defense: bounded in-memory nonce cache and a 60-second clock window.
- Limits: 12,000-character input, 32 KiB request/response, two concurrent jobs, bounded inference length and CPU/RAM limits.
- Network: PrivateNetwork=yes, HF_HUB_OFFLINE=1, TRANSFORMERS_OFFLINE=1; model download is a separate administrator installation step.
- Privacy: request/response text and model outputs are never written to logs or persistent storage.
- Quality: numbers, recognized metric measurements and lexical negation markers are checked after inference. These checks do NOT prove semantic equivalence. Until a separately validated semantic validator and human approval workflow exist, every translation candidate is returned as `uncertain` with `semantic_review_required`; the PHP/OnSite path must not publish it as an approved translation. Any mismatch, unavailable socket, queue saturation or invalid response also remains uncertain.

## Installation

The model must first pass the 120-case benchmark and construction-specific human review. Install the Whisper service first so the shared `brebo-office-test-language` group exists; then install MADLAD. The OnSite worker uses `OFFICE_TEST_ONSITE_LOCAL_SPEECH_ENABLED` and `OFFICE_TEST_ONSITE_LOCAL_TRANSLATION_ENABLED`; both remain `disabled` until the local end-to-end acceptance and human review are signed off. Copy the already downloaded model directory to a root-owned, non-writable location on the VPS. Then run the installer from a checked-out Office release:

    sudo bash office-independent/deployment/vps/install_onsite_local_translation_engine.sh /var/tmp/onsite-madlad-pilot/model

The installer validates the pinned repository/revision metadata, model files, ownership and permissions; installs the pinned Python dependencies; creates a private HMAC key readable only by the OnSite language group; and starts the service. It does not enable employee routing or boot activation.

The service socket is:

    /run/brebo-office-test-onsite-translation/engine.sock

The PHP transport is Brebo\Office\Inzet\OnSiteLocalTranslationClient. It reads the shared group-only HMAC key and calls only the local socket.

## Release gates

- Actual model benchmark results accepted per language direction.
- Construction terminology and noisy-site speech fixtures reviewed by a human.
- Exact preservation of every dimension, area, unit, signed value and negation.
- Latency, cold start, warm p95 and queue saturation measured on the target VPS.
- End-to-end Whisper -> MADLAD -> review -> OnSite acceptance.
- No cloud fallback. No employee route until explicit acceptance.
