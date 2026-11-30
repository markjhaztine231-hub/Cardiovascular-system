# AI Abstract — Verify-RAG, RAG-Critic and RAGAS

## What is implemented

The patient abstract uses a four-layer safety design:

1. **Verify-RAG human-in-the-loop UI** (deployed)
2. **RAG-Critic-inspired automated second pass** (deployed, using the existing LLM)
3. **RAGAS offline faithfulness evaluation** (script provided, run to produce a real report)
4. **Hard finalize gate + audit log** (deployed)

### 1. Retrieval validation

`AiController::generateAbstract()` returns `ai_sources` in the Inertia flash props:

- every EMR month used and the total encounter count
- PubMed query and truncated abstract context
- truncated PhilHeart CAD 2014 sections

`HandleInertiaRequests` shares `flash.ai_sources` and `flash.ai_critic`.
`PatientHistory.vue` renders both in collapsible **Retrieved sources** and
**Automated critic review** panels.

### 2. Claim-level groundedness

The generation prompt requires inline citations after every clinical claim:

- `(EMR 2024-05)`
- `(PhilHeart CAD 2014)`
- `(PubMed: title/year)`

Medication, prescriptions and request forms are excluded, so `(Rx: #402)` is
not a valid citation in this application.

### 3. RAG-Critic-inspired correction

After the first draft, `AiController::runRagCriticPass()` performs a second,
stricter LLM call that compares the draft against the exact same EMR, PubMed
and guideline context. It returns JSON:

```json
{
  "verdict": "revise",
  "unsupported_claims": ["..."],
  "corrected_abstract": "..."
}
```

The corrected abstract is what the doctor sees. The verdict and flagged
claims are stored in `soap_notes.ai_critic_report`. If the critic call fails,
the original draft is preserved — generation never fails silently.

This is the **critic-guided self-correction pattern** from
[RAG-Critic](https://github.com/RUC-NLPIR/RAG-Critic). The official fine-tuned
`RAG-Critic-3B` model is not deployed; see `scripts/rag-critic/USAGE.md`.

### 4. Citation alignment / doctor sign-off

A doctor-only endpoint saves a corrected abstract:

```text
POST /api/ai/abstract/{patient}/update
```

The UI requires the doctor to check *"I have verified the AI output against
the source data and citations"* before **Save & Verify Abstract** is enabled.

It updates:

- `soap_notes.ai_summary`
- `soap_notes.ai_verified_by_doctor`
- `soap_notes.ai_verified_at`
- `soap_notes.ai_verified_by`

and writes an `audit_logs` row with the verifying user and patient.

`AppointmentController::assertAiAbstractVerified()` blocks consultation
finalization while an unverified AI abstract exists, so an AI draft cannot be
silently finalized.

## Context changes

The abstract now uses the patient's **entire** consultation history (no
`limit(20)`), newest first, including:

- `chief_complaint`
- SOAP `subjective`, `objective`, `assessment`, `plan`
- ICD-10 diagnoses
- structured vital signs
- echocardiogram, Doppler, treadmill, stress echo and ABPM data

Deliberately excluded from the AI context:

- request forms (`clinicalRequests`, `manualDraft`)
- prescriptions and medication logs

All free-text fields pass through `maskPii()` before leaving the server.
The generation temperature defaults to `0.0` (`AI_TEMPERATURE`), i.e. greedy
decoding for reproducibility; it can be raised through environment config.

The exact context snapshot is stored in `soap_notes.ai_context_snapshot`.

## RAGAS evaluation

RAGAS is a backend evaluation tool (not a doctor-facing UI feature). It can be
run as a batch command on the deployment server.

For 100 synthetic anonymized cardiovascular test cases (no real patient data):

```bash
php artisan ai:ragas-synthetic-test --count=100 --threshold=0.7
```

This writes `storage/app/ragas/synthetic-dataset.jsonl` and a real
`storage/app/ragas/synthetic-ragas-report.json`.

For abstracts already generated from real patient records:

```bash
php artisan ai:export-ragas-dataset --output=storage/app/ragas/dataset.jsonl
```

Then run the script in `scripts/ragas/` with an OpenAI-compatible evaluator
endpoint. See `scripts/ragas/USAGE.md` for commands.

Do not quote a score until the script has actually been run. RAGAS repository:
<https://github.com/vibrantlabsai/ragas>.

## Deployment

Run on the server:

```bash
cd /var/www/html/laravel-app/Cardiovascular-system

php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache

npm ci
npm run build
```

## Accurate defense wording

> "Our deployed safety layer is a Verify-RAG-style human-in-the-loop workflow:
> the doctor sees the retrieved EMR months, PubMed context and PhilHeart
> sections, checks inline citations, edits, and explicitly signs off; the
> database records who verified it and when, and finalize is blocked until
> then. Before that, a RAG-Critic-inspired second pass flags and corrects
> unsupported claims. For backend evidence we run RAGAS offline against the
> exact stored context snapshot to compute a reproducible Faithfulness score."
