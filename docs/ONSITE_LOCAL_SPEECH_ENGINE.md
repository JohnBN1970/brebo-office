# OnSite local Whisper engine — Office-test pilot (fully-local target)

## Decision and measured baseline

The local CPU benchmark used the existing synthetic set (14 recordings) and 70 human FLEURS recordings in seven languages. It is a general-language benchmark, not construction-site acceptance.

| Model/configuration | Human FLEURS WER | Language detection | Wall time | Median | Peak RSS |
|---|---:|---:|---:|---:|---:|
| Turbo, beam 5, 2 CPU threads, 100% CPU quota, earlier pilot | 8.63% | 70/70 | 1,447.71 s | 20.60 s | 1.68 GB |
| Turbo, beam 1, 3 CPU threads | 8.85% | 70/70 | 517.64 s | 7.29 s | 1.68 GB |
| Large V3, beam 5, 2 CPU threads, 100% CPU quota | 7.68% | 70/70 | 1,685.99 s | 24.04 s | 3.11 GB |

The 3-thread/beam-1 Turbo run was about 64% faster than the earlier full-set Turbo baseline, with three additional word edits across 1,368 reference words (+0.22 percentage points WER). This is promising for a local first pass, not a production SLA. FLEURS does not validate construction terminology, spoken dimensions, site noise, mobile M4A conversion, or concurrent employee load.

## Runtime design

- A persistent Python faster-whisper 1.2.1 process loads Large V3 Turbo once at startup.
- It listens only on a private Unix-domain socket; no TCP listener or public port.
- The PHP Office-test language worker can call it only when the separate local-speech flag is explicitly enabled and the existing organizational privacy/automatic-processing gates are already satisfied.
- Each request is HMAC-authenticated with a dedicated 32-byte key, UUID replay protection, strict PCM WAV validation, body limits and a bounded queue.
- Turbo runs first with beam 1. Large V3 is loaded lazily for low language probability, unsupported language, or construction/measurement content.
- Numeric content, empty results, unsupported language, unavailable second model or model disagreement remain uncertain for human review. Construction terms trigger a second read; only an agreeing, non-numeric result may proceed as a translation proposal under the existing human-review workflow. The second model never silently edits a number.
- The daemon runs as a dedicated no-login UID, separate from the PHP/DB worker; only the Unix-socket group is shared. No audio or transcript is written to disk or logged. The service has no DB, document-root, provider-key or external-network access.
- The local service is capped at 3 CPU cores, 6 GiB memory, low CPU weight and one inference at a time. Large V3 is lazy-loaded; both model weights are read-only.
- The installer validates the exact tested model.bin SHA-256 values and reuses the benchmark venv's exact package lock.

## Cost boundary

Local transcription has no per-request API charge once the model is hosted. Final operating policy is fully local: audio, transcript, translation and inference remain on the BREBO VPS. No paid transcription or translation API and no cloud fallback are permitted in the employee route. Until the local MADLAD runtime is installed and accepted, a Whisper transcript is retained only as an uncertain human-review item; the worker must not forward it to an external translation provider. Model downloads may occur only during an explicitly approved administrator installation. Server, storage, operations and capacity costs remain.

## Install and smoke test

After this PR is integrated and the matching Office-test release is deployed, a VPS administrator can run the installer as root:

\`\`\`bash
sudo bash office-independent/deployment/vps/install_onsite_local_speech_engine.sh \\
  /var/tmp/onsite-whisper.PHtH5t/run/models/turbo \\
  /var/tmp/onsite-whisper.PHtH5t/run/models/large-v3 \\
  /var/tmp/onsite-whisper.PHtH5t/run/venv \\
  /var/tmp/onsite-speech.vdpONS/results
\`\`\`

The installer copies the already-tested model artifacts into a durable read-only model directory, creates a separate venv from the benchmark's exact package lock, provisions a dedicated no-login service UID, writes a new root-only HMAC env file, installs and starts the private service, waits for the Unix socket, and submits only the manifest-listed synthetic uk-clean.wav smoke recording. If that first smoke needs repeating, the install script has a --smoke-only mode that reuses the existing key and installation. It does not enable the service at boot, change the existing worker environment, enable local employee routing, change privacy flags, or activate production.

After the local socket smoke passes, the separate provision_onsite_local_speech_worker_secret.sh can copy the HMAC key into the existing worker env atomically while explicitly leaving OFFICE_TEST_ONSITE_LOCAL_SPEECH_ENABLED=disabled; it does not restart the worker. The existing non-root language worker keeps its three-job batch and has a 660-second systemd timeout. The local Whisper route remains disabled until construction-specific human acceptance and privacy/policy review. If a local Whisper test route is explicitly enabled before MADLAD is ready, it returns an uncertain transcript for human review and never calls the external text-translation provider. The final employee route requires both accepted local models and fails closed on either model's unavailability; it has no paid API or cloud fallback.

## Release gates still open

1. PR/source checks and central integration slot.
2. Office-test VPS release and synthetic Unix-socket smoke.
3. Human construction recordings with known language and independently checked dimensions, units, terminology and background noise.
4. Native M4A conversion and end-to-end OnSite acceptance.
5. Burst/concurrency tests for realistic employee peaks and queue latency.
6. Independent privacy/policy approval before any employee audio is processed.
7. Local translation benchmark (#2666), permanent MADLAD runtime, private local transport and end-to-end no-network acceptance before enabling the employee route.

No production activation is included.
