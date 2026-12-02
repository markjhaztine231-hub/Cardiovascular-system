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


async def evaluate(args: argparse.Namespace) -> Dict[str, Any]:
    api_key, base_url, model = resolve_provider(args)

    # Ragas defaults to max_tokens=1024, which truncates the structured
    # statement/verdict output for long abstracts (IncompleteOutputException).
    max_tokens = int(os.getenv("RAGAS_EVALUATOR_MAX_TOKENS", "4096"))

    client = AsyncOpenAI(api_key=api_key, base_url=base_url)
    llm = llm_factory(model, client=client, temperature=0, max_tokens=max_tokens)
    scorer = Faithfulness(llm=llm)

    samples = load_samples(Path(args.input))
    if not samples:
        raise RuntimeError(f"No samples found in {args.input}")

    results = []
    for index, sample in enumerate(samples, start=1):
        result = await scorer.ascore(
            user_input=sample["user_input"],
            response=sample["response"],
            retrieved_contexts=sample["retrieved_contexts"],
        )
        score = score_value(result)
        results.append(
            {
                "soap_note_id": sample.get("soap_note_id"),
                "sample": index,
                "faithfulness": round(score, 4),
            }
        )
        print(f"[{index}/{len(samples)}] faithfulness={score:.4f}")

    scores = [row["faithfulness"] for row in results]
    average = statistics.fmean(scores)

    report = {
        "metric": "faithfulness",
        "framework": "ragas",
        "evaluator_model": model,
        "base_url": base_url,
        "dataset": args.input,
        "sample_count": len(scores),
        "average_faithfulness": round(average, 4),
        "minimum_faithfulness": round(min(scores), 4),
        "maximum_faithfulness": round(max(scores), 4),
        "pass_threshold": args.threshold,
        "passed": average >= args.threshold,
        "samples": results,
    }

    report_path = Path(args.report)
    report_path.parent.mkdir(parents=True, exist_ok=True)
    report_path.write_text(json.dumps(report, indent=2), encoding="utf-8")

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

    print(
        f"\nAverage faithfulness: {report['average_faithfulness']:.4f} "
        f"over {report['sample_count']} samples "
        f"(threshold {report['pass_threshold']}: {'PASS' if report['passed'] else 'FAIL'})"
    )
    print(f"Report written to {args.report}")


if __name__ == "__main__":
    main()
