# RAG-Critic reference and deployed critic pass

Official repository: <https://github.com/RUC-NLPIR/RAG-Critic> (ACL 2025).

The official project fine-tunes a dedicated `RAG-Critic-3B` model and runs it
with Python 3.10, PyTorch, Transformers, vLLM and FlashRAG. It is a research
model, not a Laravel/PHP package, so we did **not** drop it into `app/` or
claim the 3B weights are running on the EC2 server.

## What is actually deployed

`AiController::runRagCriticPass()` implements the **critic-guided
self-correction pattern** described by RAG-Critic:

1. DeepSeek generates the first abstract draft.
2. A second, stricter LLM call compares that draft against the same EMR,
   PubMed and PhilHeart context.
3. Unsupported claims are removed or softened; the corrected abstract is what
   the doctor sees.
4. The critic verdict and flagged claims are persisted in
   `soap_notes.ai_critic_report` and shown in the UI.
5. If the critic call fails, the original draft is preserved so generation
   never silently loses output.

This is intentionally labelled **RAG-Critic-inspired**, not the official
model. The doctor verification step remains the final authority.

## Defense wording

> "We applied the critic-guided correction pattern from RAG-Critic as a
> second-pass backend check before the doctor sees the abstract. The official
> 3B research model was reviewed as the basis, but the deployed check uses our
> existing clinical LLM so it runs inside the Laravel application."
