# RAGAS faithfulness evaluation

This folder contains the RAGAS evaluation tooling for the AI abstract feature.
RAGAS is a **backend assurance/evaluation** tool, not a doctor-facing UI
feature. It can be run offline on a dev machine or on the deployment server
(e.g. EC2) as a batch command.

## 1. Install

```powershell
python -m venv .venv
.\.venv\Scripts\Activate.ps1
pip install -r scripts\ragas\requirements.txt
```

RAGAS repository: <https://github.com/vibrantlabsai/ragas>

## 2A. Deployment / 100 synthetic-case test (recommended for your use case)

This creates **synthetic anonymized cardiovascular cases** (no real patient
data), generates an abstract for each case through the same prompt + RAG-Critic
pass, exports the exact retrieved context, and runs RAGAS.

On the Laravel app root (local or EC2):

```bash
# 1) Make sure Python deps are installed on the server
python3 -m venv .venv-ragas
source .venv-ragas/bin/activate
pip install -r scripts/ragas/requirements.txt

# 2) Set evaluator key (OpenRouter-compatible endpoint)
export OPENROUTER_API_KEY="your-key-here"
# optional:
# export OPENAI_BASE_URL="https://openrouter.ai/api/v1"
# export RAGAS_EVALUATOR_MODEL="deepseek/deepseek-v4-flash-0731"

# 3) Run 100 synthetic cases + RAGAS
php artisan ai:ragas-synthetic-test \
  --count=100 \
  --seed=20261130 \
  --output=storage/app/ragas/synthetic-dataset.jsonl \
  --report=storage/app/ragas/synthetic-ragas-report.json \
  --threshold=0.7
```

Useful modes:

```bash
# Generate dataset only (no RAGAS score yet)
php artisan ai:ragas-synthetic-test --count=100 --generate-only

# Evaluate an existing dataset only
php artisan ai:ragas-synthetic-test --evaluate-only --output=storage/app/ragas/synthetic-dataset.jsonl
```

Outputs:

- `storage/app/ragas/synthetic-dataset.jsonl` — synthetic cases, generated
  abstracts, critic result, retrieved contexts
- `storage/app/ragas/synthetic-ragas-report.json` — real RAGAS Faithfulness
  scores (no hardcoded values)

**Important:** this command calls your configured AI provider for generation and
the evaluator endpoint for RAGAS scoring. 100 cases = ~200+ model calls
(generation + critic + evaluation), so confirm API quota/cost first.

## 2B. Export real generated abstracts (existing behavior)

On the Laravel server/application root:

```bash
php artisan ai:export-ragas-dataset --output=storage/app/ragas/dataset.jsonl
```

Each JSONL row contains:

- `user_input` — the abstract-generation instruction
- `response` — the AI abstract (post critic pass)
- `retrieved_contexts` — the exact EMR months, PubMed text and PhilHeart
  sections that were injected into the prompt

For abstracts generated before `ai_context_snapshot` existed, the command
rebuilds the same anonymized context from the patient history.

## 3. Run RAGAS

Using OpenRouter as the evaluator endpoint:

```powershell
$env:OPENROUTER_API_KEY = "your-key-here"
python scripts\ragas\evaluate_faithfulness.py `
  --input storage\app\ragas\dataset.jsonl `
  --report storage\app\ragas\ragas-report.json `
  --base-url https://openrouter.ai/api/v1 `
  --model deepseek/deepseek-v4-flash-0731 `
  --threshold 0.7
```

The script writes a real report containing:

- `average_faithfulness`
- per-sample scores keyed by `soap_note_id`
- `passed` / `failed` against the threshold

No score is hardcoded. If the script has not been run, do not quote a number.

## Defense wording

> "We used RAGAS during testing. We exported the exact retrieved EMR, PubMed
> and guideline context with each abstract and computed the Faithfulness
> metric. The generated report is our evidence, not an assumed score."
