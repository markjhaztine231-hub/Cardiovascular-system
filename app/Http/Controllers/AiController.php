<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Encounter;
use App\Models\MonthlyReport;
use App\Models\User;
use App\Services\MonthlyReportService;
use App\Services\Rag\GuidelineRepository;
use App\Services\Rag\GuidelineRetriever;
use Carbon\Carbon;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

class AiController extends Controller
{
    public function __construct(
        private readonly GuidelineRepository $guidelines,
        private readonly GuidelineRetriever $retriever,
    ) {}

    // ==========================================
    // 1. PATIENT ABSTRACT (WITH PUBMED & PHA GUIDELINES RAG)
    // ==========================================
    public function generateAbstract(User $patient)
    {
        set_time_limit(180);

        $patientRecord = $patient->patient;
        if (! $patientRecord) {
            return back()->withErrors(['ai' => 'No patient record linked to this account.']);
        }

        // Full timeline for the patient, newest first — every encounter.
        // Request forms, prescriptions and medication logs are deliberately
        // never loaded.
        $history = $patientRecord->encounters()
            ->with([
                'soapNote',
                'diagnoses',
                'vitalSigns',
                'echocardiogram',
                'dopplerStudy',
                'treadmillTest',
                'stressEcho',
                'abpm',
            ])
            ->orderByDesc('started_at')
            ->get();
        // Save the abstract on the newest encounter that actually has a SOAP
        // note, so the doctor can later edit and verify it.
        $latestAppt = $history->first(fn (Encounter $encounter) => $encounter->soapNote !== null)
            ?? $history->first();

        if ($history->isEmpty()) {
            return back()->withErrors(['ai' => 'Not enough medical history to generate an abstract.']);
        }

        // ── Anonymize before any data leaves this server (GDPR Article 25) ──
        [$pseudonym, $anonymizedData] = $this->anonymizeForAi($patient, $history);

        // --- 1A. RAG RETRIEVAL: PubMed Literature ---
        $searchQuery = $latestAppt->diagnoses->first()?->description ?? 'Cardiovascular Disease';
        $pubmedLiterature = $this->fetchPubMedLiterature($searchQuery);

        // --- 1B. RAG RETRIEVAL: Philippine Heart Association Guidelines ---
        // Semantic (pgvector) retrieval when it is enabled and indexed;
        // otherwise fall back to local term-frequency scoring. Only the top-3
        // guideline sections are injected, never the entire PDF.
        $phaContext = $this->retriever->retrieve($searchQuery, 3)
            ?? $this->retrieveRelevantGuidelines($searchQuery, 3);

        // --- 1C. GENERATION: Inject ALL knowledge into the Prompt ---
        // NOTE: Real patient name is NEVER sent to the AI. Pseudonym is used instead.
        $prompt = "You are an expert cardiologist practicing in the Philippines. Write a concise, 3-sentence clinical abstract for an anonymized patient identified as {$pseudonym}.\n\n";
        $prompt .= "PATIENT HISTORY (anonymized — PII has been masked):\n".json_encode($anonymizedData)."\n\n";
        $prompt .= "RELEVANT PubMed LITERATURE:\n".$pubmedLiterature."\n\n";
        $prompt .= "RELEVANT PHA GUIDELINE SECTIONS (CAD 2014 — top matches for this diagnosis):\n".$phaContext."\n\n";
        $prompt .= 'Instructions: Write exactly three sentences. Ensure the abstract aligns with the provided Philippine Heart Association guidelines and PubMed literature. '
            .'After every clinical claim, include an inline citation in parentheses, e.g. (EMR 2024-05), (PhilHeart CAD 2014), (PubMed: title/year). '
            .'Every claim must have a citation. Do not use markdown asterisks.';

        $draft = $this->callAiApi($prompt);

        if (str_contains($draft, 'error occurred')) {
            return back()->withErrors(['ai_error' => $draft]);
        }

        // RAG-Critic-inspired automated second pass: flag unsupported claims
        // and produce a corrected draft before the doctor sees anything.
        $critic = $this->runRagCriticPass($draft, $anonymizedData, $pubmedLiterature, $phaContext);
        $summary = $critic['corrected_abstract'];

        // Persist the exact retrieved context + critic report so RAGAS can
        // evaluate the same data the model actually saw.
        $snapshot = [
            'pseudonym' => $pseudonym,
            'emr' => $anonymizedData,
            'pubmed_query' => $searchQuery,
            'pubmed' => $pubmedLiterature,
            'pha' => $phaContext,
            'encounter_count' => $history->count(),
            'generated_at' => now()->toIso8601String(),
        ];

        if ($latestAppt && $latestAppt->soapNote) {
            // A newly generated abstract is a draft — previous verification
            // must not carry over.
            $latestAppt->soapNote->update([
                'ai_summary' => $summary,
                'ai_verified_by_doctor' => false,
                'ai_verified_at' => null,
                'ai_verified_by' => null,
                'ai_context_snapshot' => json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'ai_critic_report' => $critic['report'],
            ]);
        }

        // Verify-RAG step 1: expose exactly what was retrieved so the doctor
        // can confirm the right EMR records and guidelines were used.
        $sources = [
            'emr_months' => $history->pluck('started_at')
                ->filter()
                ->map(fn ($date) => $date->format('Y-m'))
                ->values()
                ->all(),
            'encounter_count' => $history->count(),
            'pubmed_query' => $searchQuery,
            'pubmed_context' => Str::limit($pubmedLiterature, 1200),
            'pha_context' => Str::limit($phaContext, 1200),
        ];

        return back()->with([
            'success' => 'AI Abstract generated, critic-checked, and ready for doctor verification.',
            'ai_sources' => $sources,
            'ai_critic' => [
                'verdict' => $critic['report']['verdict'] ?? 'unknown',
                'unsupported_claims' => $critic['report']['unsupported_claims'] ?? [],
                'was_corrected' => $summary !== $draft,
            ],
        ]);
    }

    /**
     * Verify-RAG step 3: doctor-corrected, verified abstract.
     */
    public function updateAbstract(Request $request, User $patient)
    {
        $request->validate([
            'ai_summary' => 'required|string|max:5000',
        ]);

        $patientRecord = $patient->patient;
        abort_unless($patientRecord, 404);

        $encounter = $patientRecord->encounters()
            ->whereHas('soapNote')
            ->latest('started_at')
            ->firstOrFail();

        $soap = $encounter->soapNote;
        abort_unless($soap, 404, 'No SOAP note exists for the latest consultation.');

        $soap->update([
            'ai_summary' => $request->input('ai_summary'),
            'ai_verified_by_doctor' => true,
            'ai_verified_at' => now(),
            'ai_verified_by' => Auth::id(),
        ]);

        // Verify-RAG step 3: permanent accountability record.
        AuditLog::create([
            'user_id' => Auth::id(),
            'patient_id' => $patientRecord->id,
            'action' => 'Doctor verified AI abstract for patient #'.$patientRecord->id.' after source and citation review',
        ]);

        return back()->with('success', 'AI abstract verified and saved by the doctor.');
    }

    // ==========================================
    // 2. MONTHLY REPORT
    // ==========================================
    public function showMonthlyReport(Request $request)
    {
        $doctorId = Auth::id();
        $providerId = Auth::user()->provider?->id;

        // Load a specific report if ?report=X, otherwise the latest report for
        // the requested scope. A doctor may open their own personal reports and
        // any practice-wide report, but never another doctor's personal report.
        if ($request->filled('report')) {
            $report = MonthlyReport::query()
                ->where('id', $request->report)
                ->where(function ($query) use ($providerId) {
                    $query->where(function ($query) use ($providerId) {
                        $query->where('scope', MonthlyReport::SCOPE_PROVIDER)
                            ->where('provider_id', $providerId ?? 0);
                    })->orWhere(function ($query) {
                        $query->where('scope', MonthlyReport::SCOPE_PRACTICE)
                            ->whereNull('provider_id');
                    });
                })
                ->firstOrFail();

            $scope = $report->scope;
        } else {
            $scope = $this->scopeFromRequest($request);

            $report = $scope === MonthlyReport::SCOPE_PRACTICE
                ? MonthlyReport::practice()->latest()->first()
                : MonthlyReport::forDoctor($doctorId)->latest()->first();
        }

        return $this->reportResponse($report, $scope);
    }

    public function generateMonthlyReport(Request $request)
    {
        set_time_limit(180);

        $request->validate([
            'month' => 'required|date_format:Y-m',
            'scope' => 'nullable|in:personal,practice',
        ]);

        $doctorId = Auth::id();
        $month = $request->month;
        $scope = $this->scopeFromRequest($request);

        // Guard: prevent rapid duplicate generations (within 30 seconds) for
        // the same month AND scope, so a personal and practice report can be
        // generated back-to-back without one blocking the other.
        $latest = $scope === MonthlyReport::SCOPE_PRACTICE
            ? MonthlyReport::practice()->forMonth($month)->latest()->first()
            : MonthlyReport::forDoctor($doctorId)->forMonth($month)->latest()->first();

        if ($latest && $latest->created_at->diffInSeconds(now()) < 30) {
            return back()->withErrors(['month' => 'Please wait before generating another report for this month.']);
        }

        // Guard: make sure at least one appointment exists before generating.
        // Personal reports count only this doctor's assigned appointments;
        // practice reports count every appointment in the month.
        $appointments = Appointment::query()->whereBetween('scheduled_date', [
            Carbon::parse($month.'-01')->startOfMonth()->toDateString(),
            Carbon::parse($month.'-01')->endOfMonth()->toDateString(),
        ]);

        if ($scope === MonthlyReport::SCOPE_PROVIDER) {
            $appointments->whereHas('provider', fn ($q) => $q->where('user_id', $doctorId));
        }

        if (! $appointments->exists()) {
            return back()->withErrors(['month' => 'No appointments found for this month.']);
        }

        // Delegate to the shared service — returns both stats and AI narrative.
        // Always creates a new row (history) for the selected scope.
        $result = MonthlyReportService::generate($doctorId, $month, $scope);

        $report = $scope === MonthlyReport::SCOPE_PRACTICE
            ? MonthlyReport::practice()->forMonth($month)->latest()->first()
            : MonthlyReport::forDoctor($doctorId)->forMonth($month)->latest()->first();

        // Never fail silently: if the statistics were built but the AI
        // narrative came back empty, tell the doctor instead of showing a
        // report with no narrative and no explanation.
        if ($report && blank($report->report_text) && (($report->stats['total'] ?? 0) > 0)) {
            return back()->withErrors([
                'month' => 'Report statistics were generated, but the AI narrative is currently unavailable. Please try again in a moment.',
            ]);
        }

        return $this->reportResponse($report, $scope);
    }

    /**
     * Maps the user-facing scope selector to the stored scope value. Only the
     * explicit "practice" option widens the report; everything else is treated
     * as the doctor's personal report.
     */
    private function scopeFromRequest(Request $request): string
    {
        return $request->input('scope') === MonthlyReport::SCOPE_PRACTICE
            ? MonthlyReport::SCOPE_PRACTICE
            : MonthlyReport::SCOPE_PROVIDER;
    }

    /**
     * Build the Inertia response with the given report and history.
     */
    private function reportResponse(?MonthlyReport $report, string $scope = MonthlyReport::SCOPE_PROVIDER): Response
    {
        $doctorId = Auth::id();

        $history = $scope === MonthlyReport::SCOPE_PRACTICE
            ? MonthlyReport::practice()
                ->latest()
                ->get(['id', 'month', 'scope', 'stats', 'report_text', 'created_at'])
            : MonthlyReport::forDoctor($doctorId)
                ->latest()
                ->get(['id', 'month', 'scope', 'stats', 'report_text', 'created_at']);

        return Inertia::render('Dashboard/MonthlyReport', [
            'user' => Auth::user(),
            'patients' => User::where('role', 'patient')->orderBy('name')->get(['id', 'name'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->anonymizedName()]),
            'stats' => $report?->stats,
            'reportText' => $report?->report_text,
            'selectedMonth' => $report?->month ?? date('Y-m'),
            'currentReportId' => $report?->id,
            'currentScope' => $scope,
            'scopeLabel' => MonthlyReport::labelForScope($scope),
            'reportHistory' => $history,
        ]);
    }

    // ==========================================
    // 3. LEARNING & FEEDBACK LOOP  (stubs — not yet implemented)
    // ==========================================
    // TODO: persist doctor corrections in a `ai_feedback` table and use them
    // as few-shot examples in the next generation call for this patient.
    public function verifyAndLearnReport(Request $request)
    {
        // ⚠ Not implemented — placeholder only.
        return back()->with('info', 'Feedback noted. (Full learning loop is not yet implemented.)');
    }

    /**
     * Persist a doctor-edited version of the narrative report.
     * Only the report_text column is updated — stats remain untouched.
     */
    public function updateNarrative(Request $request)
    {
        $request->validate([
            'report_id' => 'required|integer|exists:monthly_reports,id',
            'report_text' => 'required|string|max:20000',
        ]);

        $providerId = Auth::user()->provider?->id;

        $report = MonthlyReport::query()
            ->where('id', $request->report_id)
            ->where(function ($query) use ($providerId) {
                $query->where(function ($query) use ($providerId) {
                    $query->where('scope', MonthlyReport::SCOPE_PROVIDER)
                        ->where('provider_id', $providerId ?? 0);
                })->orWhere(function ($query) {
                    $query->where('scope', MonthlyReport::SCOPE_PRACTICE)
                        ->whereNull('provider_id');
                });
            })
            ->firstOrFail();

        // Prevent overwriting with identical text.
        if ($report->report_text === $request->report_text) {
            return back()->with('info', 'No changes detected.');
        }

        $report->update(['report_text' => $request->report_text]);

        return back()->with('success', 'Narrative saved successfully.');
    }

    public function submitFeedback(Request $request, User $patient)
    {
        // ⚠ Not implemented — placeholder only.
        return back()->with('info', 'Feedback noted. (Full learning loop is not yet implemented.)');
    }

    // ==========================================
    // 4. LLAMAPARSE DOCUMENT ANALYSIS + OPENROUTER
    // ==========================================
    public function analyzeDocument(Request $request)
    {
        set_time_limit(300);

        $request->validate([
            'document' => 'required|file|mimes:pdf|max:10240',
            'prompt' => 'required|string',
        ]);

        try {
            $file = $request->file('document');
            $apiKey = config('services.llama.api_key');

            if (! $apiKey) {
                return back()->withErrors(['ai_error' => 'LlamaCloud API key is missing from .env']);
            }

            $uploadResponse = Http::withHeaders(['Authorization' => "Bearer {$apiKey}"])
                ->attach('file', file_get_contents($file->getPathname()), $file->getClientOriginalName())
                ->post('https://api.cloud.llamaindex.ai/api/parsing/upload');

            if (! $uploadResponse->successful()) {
                return back()->withErrors(['ai_error' => 'Failed to upload document to LlamaParse.']);
            }

            $jobId = $uploadResponse->json('id');
            $parsedMarkdown = '';
            $attempts = 0;

            while ($attempts < 15) {
                sleep(2);
                $statusResponse = Http::withHeaders(['Authorization' => "Bearer {$apiKey}"])->get("https://api.cloud.llamaindex.ai/api/parsing/job/{$jobId}");

                if ($statusResponse->json('status') === 'SUCCESS') {
                    $resultResponse = Http::withHeaders(['Authorization' => "Bearer {$apiKey}"])->get("https://api.cloud.llamaindex.ai/api/parsing/job/{$jobId}/result/markdown");
                    $parsedMarkdown = $resultResponse->json('markdown');
                    break;
                }

                if ($statusResponse->json('status') === 'ERROR') {
                    return back()->withErrors(['ai_error' => 'LlamaParse encountered an error.']);
                }
                $attempts++;
            }

            if (empty($parsedMarkdown)) {
                return back()->withErrors(['ai_error' => 'LlamaParse timed out.']);
            }

            $finalPrompt = "You are a medical assistant. Based on the following medical record, answer the query.\n\nQuery: {$request->prompt}\n\nMedical Record Data:\n{$parsedMarkdown}";
            $summary = $this->callAiApi($finalPrompt);

            if (str_contains($summary, 'error occurred')) {
                return back()->withErrors(['ai_error' => $summary]);
            }

            return back()->with([
                'success' => 'Document parsed and analyzed successfully!',
                'analysis_result' => $summary,
            ]);

        } catch (\Exception $e) {
            return back()->withErrors(['ai_error' => 'An unexpected error occurred: '.$e->getMessage()]);
        }
    }

    // ==========================================
    // 5. HELPER: FETCH PUBMED (EUROPE PMC API)
    // ==========================================

    /**
     * Fetches up to 5 recent PubMed abstracts for a given clinical query.
     * Results are cached per-query for 24 hours to avoid redundant API calls.
     */
    public function fetchPubMedLiterature(string $query): string
    {
        $cacheKey = 'pubmed_'.md5(strtolower(trim($query)));

        return Cache::remember($cacheKey, now()->addHours(24), function () use ($query) {
            try {
                $encodedQuery = urlencode($query.' AND (SRC:MED)');
                // Sort by publication date descending; fetch 5 papers instead of 2
                $url = 'https://www.ebi.ac.uk/europepmc/webservices/rest/search'
                     ."?query={$encodedQuery}&format=json&resultType=core"
                     .'&pageSize=5&sort=P_PDATE_D%20desc';

                $response = Http::timeout(15)->get($url);

                if (! $response->successful()) {
                    return 'Could not retrieve literature at this time.';
                }

                $results = $response->json('resultList.result') ?? [];
                if (empty($results)) {
                    return 'No recent literature found.';
                }

                $context = '';
                $count = 0;
                foreach ($results as $paper) {
                    $abstract = trim(strip_tags($paper['abstractText'] ?? ''));
                    if (empty($abstract)) {
                        continue;
                    } // skip papers with no abstract
                    $title = $paper['title'] ?? 'Unknown Title';
                    $year = $paper['pubYear'] ?? '';
                    $context .= 'Paper '.(++$count)." ({$year}): {$title}\nAbstract: {$abstract}\n\n";
                }

                return $context ?: 'No abstracts available for this query.';
            } catch (\Exception $e) {
                Log::warning('PubMed retrieval failed: '.$e->getMessage());

                return 'Literature retrieval timed out.';
            }
        });
    }

    // ==========================================
    // 6. HELPERS: PHILHEART GUIDELINES — KEYWORD FALLBACK
    // ==========================================

    /**
     * Keyword fallback: scores every guideline chunk against the query using
     * term-frequency (TF) matching, then returns the top-N chunks.
     *
     * Used when the pgvector index is disabled, empty, or unreachable. No
     * external service is called.
     *
     * @param  string  $query  Clinical query (e.g. patient diagnosis).
     * @param  int  $topN  Number of chunks to return.
     * @return string Newline-separated relevant sections, or a fallback message.
     */
    public function retrieveRelevantGuidelines(string $query, int $topN = 3): string
    {
        $sections = array_map(
            fn (array $chunk) => $chunk['title'] !== null
                ? '## '.$chunk['title']."\n".$chunk['content']
                : $chunk['content'],
            $this->guidelines->chunks(),
        );

        if ($sections === []) {
            return 'PHA guideline sections are currently unavailable.';
        }

        // Tokenise the query: lowercase, remove punctuation, drop stop-words < 4 chars
        $terms = array_unique(array_filter(
            preg_split('/\s+/', strtolower(preg_replace('/[^a-z0-9\s]/i', ' ', $query))),
            fn ($t) => strlen($t) >= 4
        ));

        if (empty($terms)) {
            // No meaningful terms — fall back to the first $topN sections
            return implode("\n\n---\n\n", array_slice($sections, 0, $topN));
        }

        // Score each chunk by how many query terms it contains
        $scored = array_map(function (string $section) use ($terms) {
            $lower = strtolower($section);
            $score = array_sum(array_map(fn ($t) => substr_count($lower, $t), $terms));

            return ['score' => $score, 'section' => $section];
        }, $sections);

        usort($scored, fn ($a, $b) => $b['score'] - $a['score']);

        $top = array_slice($scored, 0, $topN);

        return implode("\n\n---\n\n", array_column($top, 'section'));
    }

    /**
     * RAG-Critic-inspired automated critic pass.
     *
     * The official RAG-Critic project (RUC-NLPIR/RAG-Critic, ACL 2025) trains a
     * dedicated 3B critic model. This Laravel implementation applies the same
     * critic-guided self-correction pattern with the existing clinical LLM:
     * the draft is checked against the retrieved context and unsupported
     * claims are removed or softened before the doctor reviews it.
     *
     * @param array<int, array<string, mixed>> $anonymizedData
     * @return array{corrected_abstract: string, report: array<string, mixed>}
     */
    public function runRagCriticPass(string $draft, array $anonymizedData, string $pubmedLiterature, string $phaContext): array
    {
        $prompt = "You are a clinical fact-checker using the critic-guided correction pattern from RAG-Critic.\n\n"
            ."DRAFT ABSTRACT:\n{$draft}\n\n"
            ."PATIENT EMR CONTEXT (anonymized):\n".json_encode($anonymizedData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n\n"
            .($phaContext !== '' ? "PHILHEART GUIDELINE CONTEXT:\n{$phaContext}\n\n" : '')
            .($pubmedLiterature !== '' ? "PUBMED CONTEXT:\n{$pubmedLiterature}\n\n" : '')
            .'Task: Identify claims in the draft that are not supported by the context. Remove or soften those claims. '
            .'Never introduce a fact that is absent from the context. Keep the same three-sentence style and inline citations. '
            .'Return ONLY valid JSON with this exact shape: '
            .'{"verdict":"pass|revise","unsupported_claims":["claim 1","claim 2"],"corrected_abstract":"..."}';

        try {
            $raw = $this->callAiApi(
                $prompt,
                'You are a strict clinical fact-checker. Output only JSON, with no markdown fences and no commentary.'
            );

            $cleaned = trim(preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $raw) ?? '');
            $decoded = json_decode($cleaned, true);

            if (is_array($decoded)
                && isset($decoded['corrected_abstract'])
                && is_string($decoded['corrected_abstract'])
                && trim($decoded['corrected_abstract']) !== ''
                && ! str_contains($decoded['corrected_abstract'], 'error occurred')
            ) {
                return [
                    'corrected_abstract' => trim($decoded['corrected_abstract']),
                    'report' => [
                        'verdict' => in_array($decoded['verdict'] ?? null, ['pass', 'revise'], true)
                            ? $decoded['verdict']
                            : 'revise',
                        'unsupported_claims' => array_values(array_filter(
                            (array) ($decoded['unsupported_claims'] ?? []),
                            fn ($claim) => is_string($claim) && $claim !== ''
                        )),
                        'critic' => 'RAG-Critic-inspired second pass',
                    ],
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('RAG critic pass failed: '.$e->getMessage());
        }

        // Fail safe: never lose the original draft because the critic failed.
        return [
            'corrected_abstract' => $draft,
            'report' => [
                'verdict' => 'unavailable',
                'unsupported_claims' => [],
                'note' => 'Critic did not return valid JSON; the original draft was preserved for doctor review.',
                'critic' => 'RAG-Critic-inspired second pass',
            ],
        ];
    }

    // ==========================================
    // 7. HELPER: AI API CALL (Triple Provider Chain)
    // ==========================================

    /**
     * Tries providers in order: OpenRouter (DeepSeek) → DeepSeek Direct → HuggingFace.
     */
    public function callAiApi(string $prompt, ?string $systemPrompt = null): string
    {
        $temperature = (float) config('services.ai.temperature', 0.0);

        $payload = [
            'model' => config('services.deepseek.model'),
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt ?? 'You are a highly skilled clinical cardiologist assistant.'],
                ['role' => 'user', 'content' => $prompt],
            ],
            'temperature' => $temperature,
            'max_tokens' => 600,
        ];

        // --- 1. OPENROUTER (primary) ---
        $orKey = config('services.openrouter.api_key');
        if ($orKey) {
            try {
                $orPayload = $payload;
                $orPayload['model'] = config('services.openrouter.model');

                $response = Http::retry(3, 2000, function ($exception, $request) {
                    return $exception instanceof RequestException &&
                        $exception->response->serverError();
                })
                    ->withHeaders([
                        'Authorization' => 'Bearer '.$orKey,
                        'Content-Type' => 'application/json',
                        'HTTP-Referer' => url('/'),
                        'X-Title' => 'CardioCare EMR',
                    ])
                    ->timeout(100)
                    ->post('https://openrouter.ai/api/v1/chat/completions', $orPayload);

                if ($response->successful()) {
                    $data = $response->json();
                    $text = $data['choices'][0]['message']['content'] ?? null;
                    if ($text) {
                        return $text;
                    }
                }

                Log::warning('OpenRouter API error: '.$response->status().' '.$response->body());
            } catch (\Exception $e) {
                Log::warning('OpenRouter API exception: '.$e->getMessage());
            }
        }

        // --- 2. DEEPSEEK DIRECT ---
        $apiKey = config('services.deepseek.api_key');
        if ($apiKey) {
            try {
                $response = Http::retry(2, 1000)
                    ->withHeaders([
                        'Authorization' => 'Bearer '.$apiKey,
                        'Content-Type' => 'application/json',
                    ])
                    ->timeout(100)
                    ->post('https://api.deepseek.com/chat/completions', $payload);

                if ($response->successful()) {
                    $text = $response->json('choices.0.message.content');
                    if ($text) {
                        return $text;
                    }
                }

                Log::warning('DeepSeek API error: '.$response->status().' '.$response->body());
            } catch (\Exception $e) {
                Log::warning('DeepSeek API exception: '.$e->getMessage());
            }
        }

        // --- 3. HUGGING FACE INFERENCE ---
        $hfToken = config('services.hf.token');
        if ($hfToken) {
            try {
                $hfPayload = [
                    'model' => config('services.hf.model'),
                    'messages' => $payload['messages'],
                    'temperature' => $temperature,
                    'max_tokens' => 600,
                ];

                $response = Http::retry(3, 5000, function ($exception, $request) {
                    return $exception instanceof RequestException
                        && $exception->response->status() === 503;
                })
                    ->withHeaders([
                        'Authorization' => 'Bearer '.$hfToken,
                        'Content-Type' => 'application/json',
                    ])
                    ->timeout(120)
                    ->post('https://api-inference.huggingface.co/models/'.config('services.hf.model').'/v1/chat/completions', $hfPayload);

                if ($response->successful()) {
                    $data = $response->json();
                    $text = $data['choices'][0]['message']['content'] ?? null;
                    if ($text) {
                        return $text;
                    }
                }

                Log::warning('HuggingFace API error: '.$response->status().' '.$response->body());
            } catch (\Exception $e) {
                Log::warning('HuggingFace API exception: '.$e->getMessage());
            }
        }

        return 'An error occurred: No AI provider responded successfully.';
    }

    // ==========================================
    // 8. PRIVACY: PII Masking for AI Prompts
    // ==========================================

    /**
     * Masks personally-identifiable information in free-text fields
     * before they are sent to any third-party AI service.
     * Technique: Data Masking (GDPR Article 25 — Privacy by Design).
     */
    private function maskPii(?string $text): string
    {
        if (empty($text)) {
            return '';
        }

        // Philippine mobile numbers: 09XX-XXX-XXXX or +639XX-XXX-XXXX
        $text = preg_replace('/(\+?63|0)9\d{2}[\s\-]?\d{3}[\s\-]?\d{4}/', '[PHONE REDACTED]', $text);

        // Landline (Manila): 8-XXXX-XXXX or 02-XXXX-XXXX
        $text = preg_replace('/\b(02|8)\-?\d{3,4}\-?\d{4}\b/', '[PHONE REDACTED]', $text);

        // Email addresses
        $text = preg_replace('/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/', '[EMAIL REDACTED]', $text);

        // Street/barangay addresses (common Filipino pattern)
        $text = preg_replace('/\b\d+\s+[A-Za-z\s]+(St\.|Street|Ave\.|Avenue|Blvd\.|Road|Rd\.|Brgy\.|Barangay)\b/i', '[ADDRESS REDACTED]', $text);

        return $text;
    }

    /**
     * Returns [$pseudonym, $anonymizedRecords] — the pseudonym replaces the
     * real patient name; all free-text fields are PII-masked before being
     * forwarded to any external AI model.
     *
     * Records are drawn from the normalized encounter/clinical tables:
     * diagnoses (ICD-10), SOAP vitals/symptoms, and study timestamps.
     *
     * @return array{0: string, 1: array}
     */
    public function anonymizeForAi(User $patient, Collection $history): array
    {
        // Deterministic pseudonym — stable per patient, meaningless to the AI
        $pseudonym = 'PATIENT-'.strtoupper(
            substr(hash('sha256', $patient->id.config('app.key', 'fallback')), 0, 8)
        );

        $anonymizedRecords = $history->map(function (Encounter $encounter) {
            $soap = $encounter->soapNote;

            $vitals = $encounter->vitalSigns->map(fn ($v) => [
                'month' => $v->recorded_at?->format('Y-m'),
                'hr' => $v->heart_rate_bpm,
                'bp' => $v->blood_pressure_systolic && $v->blood_pressure_diastolic
                    ? $v->blood_pressure_systolic.'/'.$v->blood_pressure_diastolic
                    : null,
                'spo2' => $v->oxygen_saturation_percent,
                'temp_c' => $v->temperature_celsius,
                'rr' => $v->respiratory_rate,
                'bmi' => $v->bmi,
            ])->filter()->values()->all();

            $diagnoses = $encounter->diagnoses->map(fn ($d) => [
                'icd' => $d->icd_code,
                'description' => $this->maskPii($d->description),
                'primary' => (bool) $d->is_primary,
            ])->all();

            // Request forms, prescriptions and medication logs are intentionally
            // excluded from the AI context.
            $studies = array_filter([
                'echo' => $encounter->echocardiogram ? [
                    'lvef' => $encounter->echocardiogram->lvef_percent,
                    'valve_findings' => $this->maskPii($encounter->echocardiogram->valve_findings),
                    'wall_motion' => $this->maskPii($encounter->echocardiogram->wall_motion),
                    'notes' => $this->maskPii($encounter->echocardiogram->notes),
                ] : null,
                'doppler' => $encounter->dopplerStudy ? [
                    'valve_findings' => $this->maskPii($encounter->dopplerStudy->valve_findings),
                    'notes' => $this->maskPii($encounter->dopplerStudy->notes),
                ] : null,
                'treadmill' => $encounter->treadmillTest ? [
                    'protocol' => $encounter->treadmillTest->protocol,
                    'mets' => $encounter->treadmillTest->mets_achieved,
                    'st_changes' => $this->maskPii($encounter->treadmillTest->st_segment_changes),
                    'symptoms' => $this->maskPii($encounter->treadmillTest->symptoms_during_test),
                    'notes' => $this->maskPii($encounter->treadmillTest->notes),
                ] : null,
                'stress_echo' => $encounter->stressEcho?->payload,
                'abpm' => $encounter->abpm?->payload,
            ]);

            return [
                'month' => $encounter->started_at?->format('Y-m'),
                'chief_complaint' => $this->maskPii($encounter->chief_complaint),

                'subjective' => Str::limit($this->maskPii($soap?->subjective), 2000),
                'objective' => Str::limit($this->maskPii($soap?->objective), 2000),
                'assessment' => Str::limit($this->maskPii($soap?->assessment), 2000),
                'plan' => Str::limit($this->maskPii($soap?->plan), 2000),

                'diagnoses' => $diagnoses,
                'vitals' => $vitals,
                'studies' => $studies,
            ];
        })->toArray();

        return [$pseudonym, $anonymizedRecords];
    }
}
