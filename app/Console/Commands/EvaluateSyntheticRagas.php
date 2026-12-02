<?php

namespace App\Console\Commands;

use App\Http\Controllers\AiController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class EvaluateSyntheticRagas extends Command
{
    protected $signature = 'ai:ragas-synthetic-test
        {--count=100 : Number of synthetic cases to generate}
        {--seed=20261130 : Deterministic seed for synthetic case generation}
        {--output=storage/app/ragas/synthetic-dataset.jsonl : JSONL dataset output}
        {--report=storage/app/ragas/synthetic-ragas-report.json : RAGAS report output}
        {--generate-only : Only generate dataset; skip RAGAS evaluation}
        {--evaluate-only : Only run RAGAS evaluation on existing dataset}
        {--no-pubmed : Omit PubMed retrieval from the prompt and contexts}
        {--sources= : Comma-separated context sources: emr,pubmed,guidelines}
        {--python= : Python executable (default: auto-detect python3/python/py)}
        {--model= : Evaluator model for RAGAS (OpenAI-compatible)}
        {--base-url= : Evaluator base URL (OpenAI-compatible)}
        {--threshold=0.7 : Faithfulness pass threshold}';

    protected $description = 'Generate synthetic cardiovascular cases, produce AI abstracts, and evaluate faithfulness with RAGAS.';

    public function handle(AiController $ai): int
    {
        $count = max(1, (int) $this->option('count'));
        $datasetPath = base_path($this->option('output'));
        $reportPath = base_path($this->option('report'));
        $sources = $this->resolveSources();
        $usePubmed = in_array('pubmed', $sources, true);
        $useGuidelines = in_array('guidelines', $sources, true);

        if (! $this->option('evaluate-only')) {
            $this->info("Generating {$count} synthetic cardiovascular cases...");
            $this->line('Context sources: '.implode(', ', $sources).'.');
            $generated = $this->generateDataset($ai, $count, (int) $this->option('seed'), $datasetPath, $usePubmed, $useGuidelines);
            $this->info("Dataset written: {$datasetPath} ({$generated} samples)");

            if ($this->option('generate-only')) {
                return self::SUCCESS;
            }
        }

        if (! is_file($datasetPath)) {
            $this->error("Dataset not found: {$datasetPath}");

            return self::FAILURE;
        }

        $python = $this->resolvePython();
        if ($python === null) {
            $this->error('Python not found. Install Python 3 and run: pip install -r scripts/ragas/requirements.txt');

            return self::FAILURE;
        }

        $script = base_path('scripts/ragas/evaluate_faithfulness.py');
        if (! is_file($script)) {
            $this->error("RAGAS evaluator script missing: {$script}");

            return self::FAILURE;
        }

        $cmd = [
            $python,
            $script,
            '--input', $datasetPath,
            '--report', $reportPath,
            '--threshold', (string) $this->option('threshold'),
        ];

        if ($this->option('model')) {
            $cmd[] = '--model';
            $cmd[] = (string) $this->option('model');
        }

        if ($this->option('base-url')) {
            $cmd[] = '--base-url';
            $cmd[] = (string) $this->option('base-url');
        }

        $this->info('Running RAGAS faithfulness evaluation...');
        $this->line('Command: '.$this->formatCommand($cmd));

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($cmd, $descriptors, $pipes, base_path(), $this->processEnv());
        if (! is_resource($process)) {
            $this->error('Failed to start Python RAGAS evaluator.');

            return self::FAILURE;
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';

        while (true) {
            $status = proc_get_status($process);
            $stdout .= stream_get_contents($pipes[1]) ?: '';
            $stderr .= stream_get_contents($pipes[2]) ?: '';

            if (! $status['running']) {
                break;
            }

            usleep(100000);
        }

        $stdout .= stream_get_contents($pipes[1]) ?: '';
        $stderr .= stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($stdout !== '') {
            $this->line(trim($stdout));
        }
        if ($stderr !== '') {
            $this->warn(trim($stderr));
        }

        if ($exitCode !== 0) {
            $this->error("RAGAS evaluation failed with exit code {$exitCode}.");

            return self::FAILURE;
        }

        if (is_file($reportPath)) {
            $report = json_decode((string) file_get_contents($reportPath), true);
            if (is_array($report)) {
                $this->newLine();
                $this->info('RAGAS report summary');
                $this->line('Samples: '.($report['sample_count'] ?? 'n/a'));
                $this->line('Average faithfulness: '.($report['average_faithfulness'] ?? 'n/a'));
                $this->line('Min: '.($report['minimum_faithfulness'] ?? 'n/a'));
                $this->line('Max: '.($report['maximum_faithfulness'] ?? 'n/a'));
                $this->line('Passed: '.(($report['passed'] ?? false) ? 'YES' : 'NO'));
                $this->line('Report: '.$reportPath);
            }
        }

        return self::SUCCESS;
    }

    private function generateDataset(AiController $ai, int $count, int $seed, string $datasetPath, bool $usePubmed = true, bool $useGuidelines = true): int
    {
        File::ensureDirectoryExists(dirname($datasetPath));
        $handle = fopen($datasetPath, 'w');
        if ($handle === false) {
            throw new \RuntimeException("Unable to write dataset: {$datasetPath}");
        }

        $generated = 0;
        $cases = $this->syntheticCases($count, $seed);

        foreach ($cases as $index => $case) {
            $n = $index + 1;
            $this->line("[{$n}/{$count}] Generating abstract for {$case['label']}...");

            $diagnosis = $case['diagnosis'];
            $pubmed = $usePubmed
                ? $this->safeCall(fn () => $ai->fetchPubMedLiterature($diagnosis), '')
                : '';
            $pha = $useGuidelines
                ? $this->safeCall(fn () => $ai->retrieveRelevantGuidelines($diagnosis, 3), '')
                : '';

            $prompt = $this->buildPrompt($case['pseudonym'], $case['emr'], $pubmed, $pha, $usePubmed, $useGuidelines);
            $draft = $ai->callAiApi($prompt);

            if (str_contains($draft, 'error occurred')) {
                // Most failures here are transient (429 / 5xx). One delayed
                // retry keeps a 100-case run from silently losing samples.
                $this->warn("  Transient AI provider error; retrying in 5s...");
                sleep(5);
                $draft = $ai->callAiApi($prompt);
            }

            if (str_contains($draft, 'error occurred')) {
                $this->warn("  Skipping sample {$n}: AI provider error.");
                continue;
            }

            $critic = $ai->runRagCriticPass($draft, $case['emr'], $pubmed, $pha);
            $summary = $critic['corrected_abstract'];

            $contexts = [];
            foreach ($case['emr'] as $row) {
                $contexts[] = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            if ($usePubmed && $pubmed !== '') {
                $contexts[] = "PubMed literature:\n{$pubmed}";
            }
            if ($useGuidelines && $pha !== '') {
                $contexts[] = "PhilHeart guideline sections:\n{$pha}";
            }

            $sourceLabels = ['the retrieved EMR'];
            if ($usePubmed) {
                $sourceLabels[] = 'PubMed';
            }
            if ($useGuidelines) {
                $sourceLabels[] = 'PhilHeart';
            }

            fwrite($handle, json_encode([
                'case_id' => $case['id'],
                'case_label' => $case['label'],
                'diagnosis' => $diagnosis,
                'user_input' => 'Write a concise 3-sentence clinical abstract using '.implode(', ', $sourceLabels).' context.',
                'response' => $summary,
                'draft_response' => $draft,
                'retrieved_contexts' => $contexts,
                'critic' => $critic['report'],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL);

            $generated++;

            // Pace the loop to stay under provider rate limits.
            sleep(1);
        }

        fclose($handle);

        return $generated;
    }

    private function buildPrompt(
        string $pseudonym,
        array $anonymizedData,
        string $pubmedLiterature,
        string $phaContext,
        bool $usePubmed = true,
        bool $useGuidelines = true,
    ): string {
        $prompt = "You are an expert cardiologist practicing in the Philippines. Write a concise, 3-sentence clinical abstract for an anonymized patient identified as {$pseudonym}.\n\n";
        $prompt .= "PATIENT HISTORY (anonymized - PII has been masked):\n".json_encode($anonymizedData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n\n";

        if ($usePubmed) {
            $prompt .= "RELEVANT PubMed LITERATURE:\n".$pubmedLiterature."\n\n";
        }

        if ($useGuidelines) {
            $prompt .= "RELEVANT PHA GUIDELINE SECTIONS (CAD 2014 - top matches for this diagnosis):\n".$phaContext."\n\n";
        }

        $prompt .= 'Instructions: Write exactly three sentences. ';

        if ($useGuidelines) {
            $prompt .= 'Ensure the abstract aligns with the provided Philippine Heart Association guidelines. ';
        }

        if ($usePubmed) {
            $prompt .= 'Ensure the abstract aligns with the provided PubMed literature. ';
        }

        $examples = ['(EMR 2024-05)'];
        if ($useGuidelines) {
            $examples[] = '(PhilHeart CAD 2014)';
        }
        if ($usePubmed) {
            $examples[] = '(PubMed: title/year)';
        }

        $prompt .= 'After every clinical claim, include an inline citation in parentheses, e.g. '.implode(', ', $examples).'. '
            .'Every claim must have a citation. Do not introduce claims from sources that are not provided. Do not use markdown asterisks.';

        return $prompt;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function syntheticCases(int $count, int $seed): array
    {
        mt_srand($seed);
        $templates = $this->templates();
        $cases = [];

        for ($i = 0; $i < $count; $i++) {
            $template = $templates[$i % count($templates)];
            $variant = intdiv($i, count($templates));
            $id = sprintf('SYN-%03d', $i + 1);
            $pseudonym = 'PATIENT-'.strtoupper(substr(hash('sha256', $id.'|'.$seed), 0, 8));

            $encounters = [];
            foreach ($template['encounters'] as $offset => $encounter) {
                $month = now()->subMonths(($variant * 2) + $offset)->format('Y-m');
                $encounters[] = $this->materializeEncounter($encounter, $month, $variant);
            }

            $cases[] = [
                'id' => $id,
                'label' => $template['label'].' variant '.($variant + 1),
                'diagnosis' => $template['diagnosis'],
                'pseudonym' => $pseudonym,
                'emr' => $encounters,
            ];
        }

        return $cases;
    }

    /**
     * @param array<string, mixed> $encounter
     * @return array<string, mixed>
     */
    private function materializeEncounter(array $encounter, string $month, int $variant): array
    {
        $bpSys = (int) $encounter['vitals']['bp_sys'] + ($variant % 3) * 2;
        $bpDia = (int) $encounter['vitals']['bp_dia'] + ($variant % 2);
        $hr = (int) $encounter['vitals']['hr'] + ($variant % 4);

        return [
            'month' => $month,
            'chief_complaint' => $encounter['chief_complaint'],
            'subjective' => $encounter['subjective'],
            'objective' => str_replace(['{BP}', '{HR}'], [$bpSys.'/'.$bpDia, (string) $hr], $encounter['objective']),
            'assessment' => $encounter['assessment'],
            'plan' => $encounter['plan'],
            'diagnoses' => $encounter['diagnoses'],
            'vitals' => [[
                'month' => $month,
                'hr' => $hr,
                'bp' => $bpSys.'/'.$bpDia,
                'spo2' => $encounter['vitals']['spo2'],
                'temp_c' => $encounter['vitals']['temp_c'],
                'rr' => $encounter['vitals']['rr'],
                'bmi' => $encounter['vitals']['bmi'],
            ]],
            'studies' => $encounter['studies'],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function templates(): array
    {
        return [
            [
                'label' => 'Hypertension with LVH',
                'diagnosis' => 'Hypertensive heart disease',
                'encounters' => [
                    $this->encounter('Headache and elevated blood pressure', 'Reports occipital headaches and poor medication adherence for 2 weeks.', 'BP {BP}, HR {HR}, no acute distress, regular rhythm.', 'Hypertensive heart disease, blood pressure uncontrolled.', 'Reinforce adherence, continue antihypertensive regimen, follow-up in 4 weeks.', [['icd' => 'I11.9', 'description' => 'Hypertensive heart disease without heart failure', 'primary' => true]], ['bp_sys' => 156, 'bp_dia' => 96, 'hr' => 84, 'spo2' => 98, 'temp_c' => 36.6, 'rr' => 18, 'bmi' => 27.4], ['echo' => ['lvef' => 62, 'valve_findings' => 'Mild mitral regurgitation', 'wall_motion' => 'Normal', 'notes' => 'Concentric LVH noted']]),
                    $this->encounter('Blood pressure follow-up', 'Headaches improved, taking medications regularly.', 'BP {BP}, HR {HR}, lungs clear.', 'Hypertensive heart disease, improving control.', 'Continue current plan, home BP monitoring, lifestyle counseling.', [['icd' => 'I11.9', 'description' => 'Hypertensive heart disease without heart failure', 'primary' => true]], ['bp_sys' => 142, 'bp_dia' => 88, 'hr' => 78, 'spo2' => 99, 'temp_c' => 36.5, 'rr' => 17, 'bmi' => 27.1], []),
                ],
            ],
            [
                'label' => 'Chronic coronary syndrome',
                'diagnosis' => 'Coronary artery disease',
                'encounters' => [
                    $this->encounter('Exertional chest discomfort', 'Reports exertional chest tightness relieved by rest.', 'BP {BP}, HR {HR}, no murmurs, no edema.', 'Chronic coronary syndrome, stable symptoms.', 'Optimize anti-anginal therapy, risk-factor control, stress testing as indicated.', [['icd' => 'I25.10', 'description' => 'Atherosclerotic heart disease without angina pectoris', 'primary' => true]], ['bp_sys' => 138, 'bp_dia' => 86, 'hr' => 76, 'spo2' => 98, 'temp_c' => 36.7, 'rr' => 16, 'bmi' => 28.0], ['treadmill' => ['protocol' => 'Bruce', 'mets' => 7.2, 'st_changes' => '1 mm horizontal ST depression in V5-V6', 'symptoms' => 'Mild chest tightness', 'notes' => 'Test terminated due to symptoms']]),
                ],
            ],
            [
                'label' => 'Heart failure with reduced EF',
                'diagnosis' => 'Heart failure with reduced ejection fraction',
                'encounters' => [
                    $this->encounter('Dyspnea on exertion', 'Reports dyspnea when climbing stairs and orthopnea.', 'BP {BP}, HR {HR}, bibasilar crackles, mild ankle edema.', 'Heart failure with reduced ejection fraction, volume overload.', 'Diuretic adjustment, guideline-directed medical therapy, monitor weight and symptoms.', [['icd' => 'I50.20', 'description' => 'Unspecified systolic heart failure', 'primary' => true]], ['bp_sys' => 124, 'bp_dia' => 78, 'hr' => 92, 'spo2' => 95, 'temp_c' => 36.6, 'rr' => 22, 'bmi' => 26.8], ['echo' => ['lvef' => 35, 'valve_findings' => 'Functional mitral regurgitation', 'wall_motion' => 'Global hypokinesis', 'notes' => 'Dilated LV']]),
                ],
            ],
            [
                'label' => 'Atrial fibrillation',
                'diagnosis' => 'Atrial fibrillation',
                'encounters' => [
                    $this->encounter('Palpitations', 'Intermittent palpitations and fatigue, no syncope.', 'BP {BP}, HR {HR}, irregularly irregular rhythm.', 'Atrial fibrillation, rate control under evaluation.', 'Rate control strategy, assess stroke risk, continue monitoring.', [['icd' => 'I48.91', 'description' => 'Unspecified atrial fibrillation', 'primary' => true]], ['bp_sys' => 132, 'bp_dia' => 84, 'hr' => 104, 'spo2' => 97, 'temp_c' => 36.5, 'rr' => 18, 'bmi' => 25.9], []),
                ],
            ],
            [
                'label' => 'Aortic stenosis',
                'diagnosis' => 'Aortic stenosis',
                'encounters' => [
                    $this->encounter('Murmur evaluation', 'Reports reduced exercise tolerance and occasional dizziness.', 'BP {BP}, HR {HR}, systolic crescendo-decrescendo murmur.', 'Aortic stenosis, moderate, symptomatic monitoring.', 'Serial echo surveillance, symptom monitoring, cardiology follow-up.', [['icd' => 'I35.0', 'description' => 'Nonrheumatic aortic stenosis', 'primary' => true]], ['bp_sys' => 128, 'bp_dia' => 76, 'hr' => 74, 'spo2' => 98, 'temp_c' => 36.6, 'rr' => 16, 'bmi' => 24.7], ['echo' => ['lvef' => 58, 'valve_findings' => 'Moderate aortic stenosis', 'wall_motion' => 'Normal', 'notes' => 'AV mean gradient elevated']]),
                ],
            ],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $diagnoses
     * @param array<string, mixed> $vitals
     * @param array<string, mixed> $studies
     * @return array<string, mixed>
     */
    private function encounter(string $complaint, string $subjective, string $objective, string $assessment, string $plan, array $diagnoses, array $vitals, array $studies): array
    {
        return [
            'chief_complaint' => $complaint,
            'subjective' => $subjective,
            'objective' => $objective,
            'assessment' => $assessment,
            'plan' => $plan,
            'diagnoses' => $diagnoses,
            'vitals' => $vitals,
            'studies' => $studies,
        ];
    }

    private function safeCall(callable $callback, mixed $default): mixed
    {
        try {
            return $callback();
        } catch (\Throwable $e) {
            $this->warn('  Warning: '.$e->getMessage());

            return $default;
        }
    }

    /**
     * @return array<int, string>
     */
    private function resolveSources(): array
    {
        $valid = ['emr', 'pubmed', 'guidelines'];
        $configured = $this->option('sources') ?: config('services.ragas.context_sources');

        if (is_string($configured) && trim($configured) !== '') {
            $sources = array_values(array_unique(array_filter(
                array_map(fn (string $source) => strtolower(trim($source)), explode(',', $configured)),
                fn (string $source) => in_array($source, $valid, true),
            )));
        } else {
            $sources = ['emr'];
            if ((bool) config('services.ragas.use_pubmed', true)) {
                $sources[] = 'pubmed';
            }
            if ((bool) config('services.ragas.use_guidelines', true)) {
                $sources[] = 'guidelines';
            }
        }

        if ($this->option('no-pubmed')) {
            $sources = array_values(array_filter($sources, fn (string $source) => $source !== 'pubmed'));
        }

        if (! in_array('emr', $sources, true)) {
            array_unshift($sources, 'emr');
        }

        return $sources;
    }

    private function resolvePython(): ?string
    {
        // Prefer an explicit CLI option, then the configured venv interpreter
        // (RAGAS_PYTHON), then a bare python3/python from PATH.
        $preferred = $this->option('python') ?: config('services.ragas.python');

        if (is_string($preferred) && $preferred !== '') {
            if (is_file($preferred) && is_executable($preferred)) {
                return $preferred;
            }

            $cmd = PHP_OS_FAMILY === 'Windows' ? ['where', $preferred] : ['which', $preferred];
            if ($this->runSilent($cmd) === 0) {
                return $preferred;
            }

            $this->warn("Configured Python executable not found: {$preferred}");
        }

        foreach (['python3', 'python', 'py'] as $candidate) {
            $cmd = PHP_OS_FAMILY === 'Windows' ? ['where', $candidate] : ['which', $candidate];
            $result = $this->runSilent($cmd);
            if ($result === 0) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array<int, string> $cmd
     */
    private function runSilent(array $cmd): int
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = @proc_open($cmd, $descriptors, $pipes, base_path());
        if (! is_resource($proc)) {
            return 1;
        }
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($proc);
    }

    /**
     * @param array<int, string> $cmd
     */
    private function formatCommand(array $cmd): string
    {
        return implode(' ', array_map(fn ($p) => str_contains($p, ' ') ? '"'.$p.'"' : $p, $cmd));
    }

    /**
     * @return array<string, string>|null
     */
    private function processEnv(): ?array
    {
        $env = getenv();
        if (! is_array($env) || $env === []) {
            return null;
        }

        foreach (['OPENAI_API_KEY', 'OPENROUTER_API_KEY', 'DEEPSEEK_API_KEY', 'OPENAI_BASE_URL', 'RAGAS_EVALUATOR_MODEL', 'RAGAS_EVALUATOR_MAX_TOKENS'] as $key) {
            $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);
            if (! is_string($value) || $value === '') {
                $value = env($key);
            }
            if (is_string($value) && $value !== '') {
                $env[$key] = $value;
            }
        }

        // Fall back to the cached config values so the evaluator sees the same
        // provider key the app itself uses, even when Dotenv did not export it.
        if (empty($env['OPENROUTER_API_KEY']) && is_string(config('services.openrouter.api_key')) && config('services.openrouter.api_key') !== '') {
            $env['OPENROUTER_API_KEY'] = (string) config('services.openrouter.api_key');
        }
        if (empty($env['DEEPSEEK_API_KEY']) && is_string(config('services.deepseek.api_key')) && config('services.deepseek.api_key') !== '') {
            $env['DEEPSEEK_API_KEY'] = (string) config('services.deepseek.api_key');
        }

        return $env;
    }
}
