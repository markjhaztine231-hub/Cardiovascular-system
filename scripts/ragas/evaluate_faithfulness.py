#!/usr/bin/env python3
"""Offline RAGAS faithfulness evaluation for generated AI abstracts.

Input: JSONL exported by `php artisan ai:export-ragas-dataset`.
Output: JSON report with a real, reproducible faithfulness score.

No score is hardcoded. The value in the report is produced by the Ragas
metric using an OpenAI-compatible evaluator LLM endpoint (OpenRouter,
DeepSeek, or any compatible gateway).
"""

import argparse
import asyncio
import json
import math
import os
import statistics
from pathlib import Path
from typing import Any, Dict, List

from openai import AsyncOpenAI
from ragas.llms import llm_factory

try:  # Ragas collections API (current)
    from ragas.metrics.collections import Faithfulness
except ImportError:  # Legacy Ragas API
    from ragas.metrics import Faithfulness


def load_samples(path: Path) -> List[Dict[str, Any]]:
    samples = []
    with path.open("r", encoding="utf-8") as handle:
        for line_number, line in enumerate(handle, start=1):
            line = line.strip()
            if not line:
                continue
            try:
                sample = json.loads(line)
            except json.JSONDecodeError as exc:
                raise ValueError(f"Invalid JSON on line {line_number}: {exc}") from exc
            for field in ("user_input", "response", "retrieved_contexts"):
                if field not in sample:
                    raise ValueError(f"Line {line_number} is missing '{field}'")
            samples.append(sample)
    return samples


def score_value(result: Any) -> float:
    value = getattr(result, "value", result)
    if isinstance(value, dict):
        value = value.get("faithfulness", 0.0)
    return float(value)


def resolve_provider(args: argparse.Namespace) -> tuple[str, str, str]:
    """Return (api_key, base_url, model) for the evaluator.

    `openai` is only the client library; the endpoint can be OpenRouter,
    DeepSeek direct, OpenAI, or any OpenAI-compatible gateway. The provider
    is inferred from whichever key is present, unless --base-url overrides it.
    """
    openrouter_key = os.getenv("OPENROUTER_API_KEY")
    openai_key = os.getenv("OPENAI_API_KEY")
    deepseek_key = os.getenv("DEEPSEEK_API_KEY")

    provider = "custom"
    api_key = args.api_key

    if not api_key:
        if openrouter_key:
            provider, api_key = "openrouter", openrouter_key
        elif openai_key:
            provider, api_key = "openai", openai_key
        elif deepseek_key:
            provider, api_key = "deepseek", deepseek_key

    if not api_key:
        raise RuntimeError(
            "Set OPENROUTER_API_KEY (or OPENAI_API_KEY / DEEPSEEK_API_KEY), "
            "or pass --api-key."
        )

    base_url = args.base_url or os.getenv("OPENAI_BASE_URL")
    if not base_url:
        base_url = {
            "openrouter": "https://openrouter.ai/api/v1",
            "openai": "https://api.openai.com/v1",
            "deepseek": "https://api.deepseek.com",
            "custom": "https://openrouter.ai/api/v1",
        }[provider]

    model = args.model or os.getenv("RAGAS_EVALUATOR_MODEL")
    if not model:
        if "api.deepseek.com" in base_url:
            model = "deepseek-v4-flash"
        elif "api.openai.com" in base_url:
            model = "gpt-4o-mini"
        else:
            model = "deepseek/deepseek-v4-flash-0731"

    # DeepSeek's own API takes bare model ids ("deepseek-v4-flash"), not the
    # OpenRouter-style "deepseek/..." names.
    if "api.deepseek.com" in base_url and "/" in model:
        model = model.split("/", 1)[1]

    return api_key, base_url, model


def build_scorer(api_key: str, base_url: str, model: str, max_tokens: int) -> Faithfulness:
    client = AsyncOpenAI(api_key=api_key, base_url=base_url)
    llm = llm_factory(model, client=client, temperature=0, max_tokens=max_tokens)

    return Faithfulness(llm=llm)


def is_truncation_error(exc: Exception) -> bool:
    message = str(exc).lower()

    return "incomplete" in message or "max_tokens" in message or "length limit" in message


async def evaluate(args: argparse.Namespace) -> Dict[str, Any]:
    api_key, base_url, model = resolve_provider(args)

    # Ragas defaults to max_tokens=1024, which truncates the structured
    # statement/verdict output for long abstracts (IncompleteOutputException).
    base_max_tokens = int(os.getenv("RAGAS_EVALUATOR_MAX_TOKENS", "4096"))

    samples = load_samples(Path(args.input))
    if not samples:
        raise RuntimeError(f"No samples found in {args.input}")

    results: List[Dict[str, Any]] = []
    scores: List[float] = []
    failed = 0

    for index, sample in enumerate(samples, start=1):
        score = None
        error = None
        max_tokens = base_max_tokens

        for attempt in range(3):
            scorer = build_scorer(api_key, base_url, model, max_tokens)
            try:
                result = await scorer.ascore(
                    user_input=sample["user_input"],
                    response=sample["response"],
                    retrieved_contexts=sample["retrieved_contexts"],
                )
                value = score_value(result)
                if math.isnan(value):
                    error = "Ragas returned NaN (no statements generated)"
                    break
                score = value
                break
            except Exception as exc:  # noqa: BLE001 - one bad sample must not kill the run
                error = str(exc)
                if is_truncation_error(exc) and attempt < 2:
                    max_tokens *= 2
                    print(
                        f"[{index}/{len(samples)}] output truncated; "
                        f"retrying with max_tokens={max_tokens}"
                    )
                    continue
                break

        if score is None:
            failed += 1
            results.append(
                {
                    "soap_note_id": sample.get("soap_note_id"),
                    "case_id": sample.get("case_id"),
                    "case_label": sample.get("case_label"),
                    "sample": index,
                    "faithfulness": None,
                    "error": (error or "unknown error")[:300],
                }
            )
            print(f"[{index}/{len(samples)}] skipped ({error})")
            continue

        scores.append(score)
        results.append(
            {
                "soap_note_id": sample.get("soap_note_id"),
                "case_id": sample.get("case_id"),
                "case_label": sample.get("case_label"),
                "sample": index,
                "faithfulness": round(score, 4),
            }
        )
        print(f"[{index}/{len(samples)}] faithfulness={score:.4f}")

    average = statistics.fmean(scores) if scores else None

    report = {
        "metric": "faithfulness",
        "framework": "ragas",
        "evaluator_model": model,
        "base_url": base_url,
        "dataset": args.input,
        "requested_count": len(samples),
        "sample_count": len(scores),
        "failed_count": failed,
        "average_faithfulness": round(average, 4) if average is not None else None,
        "minimum_faithfulness": round(min(scores), 4) if scores else None,
        "maximum_faithfulness": round(max(scores), 4) if scores else None,
        "pass_threshold": args.threshold,
        "passed": average is not None and average >= args.threshold,
        "samples": results,
    }

    report_path = Path(args.report)
    report_path.parent.mkdir(parents=True, exist_ok=True)
    report_path.write_text(json.dumps(report, indent=2), encoding="utf-8")

    if average is None:
        raise RuntimeError(
            f"No samples could be scored ({failed} failed). "
            f"Per-sample errors are in {args.report}."
        )

    return report


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument(
        "--input",
        default="storage/app/ragas/dataset.jsonl",
        help="JSONL dataset exported by the Laravel Artisan command",
    )
    parser.add_argument(
        "--report",
        default="storage/app/ragas/ragas-report.json",
        help="Where to write the JSON report",
    )
    parser.add_argument("--api-key", help="Evaluator API key (env fallback available)")
    parser.add_argument(
        "--base-url",
        help="OpenAI-compatible base URL, e.g. https://openrouter.ai/api/v1",
    )
    parser.add_argument("--model", help="Evaluator model name")
    parser.add_argument(
        "--threshold",
        type=float,
        default=0.7,
        help="Pass threshold for the average score (default: 0.7)",
    )

    args = parser.parse_args()
    report = asyncio.run(evaluate(args))

    if report["average_faithfulness"] is None:
        print("\nNo samples could be scored.")
    else:
        failed = report.get("failed_count", 0)
        suffix = f", {failed} failed" if failed else ""
        print(
            f"\nAverage faithfulness: {report['average_faithfulness']:.4f} "
            f"over {report['sample_count']} samples{suffix} "
            f"(threshold {report['pass_threshold']}: {'PASS' if report['passed'] else 'FAIL'})"
        )
    print(f"Report written to {args.report}")


if __name__ == "__main__":
    main()
