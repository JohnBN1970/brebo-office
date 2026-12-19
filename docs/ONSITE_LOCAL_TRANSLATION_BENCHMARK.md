# OnSite local translation benchmark — MADLAD-400

## Scope

This is a no-paid-API benchmark for a locally hosted MADLAD-400 3B CTranslate2 INT8 model. The first run is a controlled pilot, not an employee-facing service. It does not change Office, OnSite, mobile builds, privacy flags or production.

The fixed evaluation set uses the existing Google FLEURS multilingual manifest at immutable revision 70bb2e84b976b7e960aa89f1c648e09c59f894dd, CC BY 4.0. It selects ten parallel source utterances present in all seven languages (Dutch, Polish, Ukrainian, Czech, Romanian, Turkish and English). It produces 120 translation cases: six worker-to-Dutch and six Dutch-to-worker directions per source utterance. The model receives only source text and an explicit target-language token; reference translations are held back for scoring.

## Quality evidence

The scorer reports WER and chrF by direction, exact numeric preservation and numeric-plus-unit measurement preservation. The scorer recomputes both preservation claims from source and hypothesis; it does not trust a model-supplied boolean.

Number and measurement signatures preserve decimal punctuation, grouped values, explicit plus/minus signs and exact numeric values. Recognized common metric units are normalized across common Dutch/English/Polish/Ukrainian/Czech/Romanian/Turkish spellings, while a changed unit (for example 1200 mm to 1200 cm) is a failure even if the number itself is unchanged. Attached units such as 1200mm and grouped values with regular or nonbreaking spaces such as 1 200 mm are recognized. Any mismatch is a failed preservation check, not an acceptable paraphrase.

The FLEURS set is general-domain. It cannot certify construction terms, spoken dimensions, noisy job sites, microphone quality or M4A conversion. A separate human-reviewed construction fixture set is required before employee rollout. Measurement-bearing fixtures must achieve exact number and unit preservation; no automatic correction or rounding is allowed.

## Pilot command

After the branch is integrated and the Office-test release contains the scripts, run on the VPS with the existing FLEURS fixture directory:

\`\`\`bash
bash scripts/onsite/run_local_translation_pilot.sh \\
  /var/tmp/onsite-whisper.PHtH5t/run/fleurs-70 \\
  /var/tmp/onsite-madlad-pilot
\`\`\`

The script checks CPU, available memory and free disk, creates an isolated venv, downloads a public immutable model revision, converts nothing, and runs local CPU inference under systemd resource limits. It stores the model, package lock, manifest, predictions and score in the new output directory. It does not contact OpenAI, the Office database, employee records or production. The model repo and exact revision, model hash, library versions, compute type, latency and preservation rates are recorded.

The pilot requires at least three logical CPUs, 7 GiB available RAM and 10 GiB free disk. It is expected to take several minutes; model download time depends on network speed.

## Go/no-go

- Do not connect this model to employee messages yet.
- Review WER and chrF for every source/target direction, not only the aggregate.
- Review all numeric and unit mismatches against the original and the reference.
- Run a human-reviewed construction vocabulary/measurement set.
- Measure cold load, warm latency, p95 and concurrent queue behaviour.
- Only after a separate review should a persistent local translation process be built and connected to the existing OnSite message flow. The runtime must load the pinned MADLAD model once, expose only a private authenticated Unix socket, enforce request/response size limits, queue bounds, timeouts, resource caps and replay protection, and write no transcript or translation payload to logs or persistent storage.
- The final employee route is fully local: Whisper, language identification, MADLAD inference, measurement validation and human-review state all execute on the BREBO VPS. No paid transcription/translation provider and no cloud fallback are permitted. Until the local translation runtime and its acceptance gates are complete, the local Whisper path must fail closed into a human-review item rather than forward transcript text to the existing paid translation provider.
- Model downloads are allowed only as controlled administrator installation steps from pinned public model revisions. Runtime inference must be offline, with outbound network disabled. A missing model, socket timeout, unsupported language, uncertain result or number/unit mismatch must not trigger external-provider fallback.

No production activation is included.

The negation metric is a language-specific lexical marker check, not semantic proof. Ambiguous source language with any recognized negation marker is conservatively flagged for review. Correct matching marker categories across known source/target languages are counted separately from number and unit preservation; grammatical scope, inflections and construction meaning still require human acceptance.

Runtime and benchmark import the same pure preservation module from `office-independent/local-services/onsite_translation_preservation.py`; the installer copies it alongside the runtime. The pilot stages this module with its four Python scripts through the same staging helper exercised by CI.
