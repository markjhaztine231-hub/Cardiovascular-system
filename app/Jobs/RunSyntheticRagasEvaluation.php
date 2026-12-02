<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

class RunSyntheticRagasEvaluation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 7200;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(public array $options = []) {}

    public function handle(): void
    {
        $count = max(1, (int) ($this->options['count'] ?? 100));
        $seed = (int) ($this->options['seed'] ?? 20261130);
        $threshold = (float) ($this->options['threshold'] ?? 0.7);
        $dataset = (string) ($this->options['output'] ?? 'storage/app/ragas/synthetic-dataset.jsonl');
        $report = (string) ($this->options['report'] ?? 'storage/app/ragas/synthetic-ragas-report.json');
        $sources = (string) ($this->options['sources'] ?? '');
        $statusPath = base_path('storage/app/ragas/synthetic-status.json');

        $this->writeStatus($statusPath, [
            'status' => 'running',
            'count' => $count,
            'seed' => $seed,
            'threshold' => $threshold,
            'sources' => $sources,
            'output' => $dataset,
            'report' => $report,
            'started_at' => now()->toIso8601String(),
            'finished_at' => null,
            'exit_code' => null,
            'error' => null,
        ]);

        $php = PHP_BINARY ?: 'php';
        $cmd = [
            $php,
            base_path('artisan'),
            'ai:ragas-synthetic-test',
            '--count='.$count,
            '--seed='.$seed,
            '--threshold='.$threshold,
            '--output='.$dataset,
            '--report='.$report,
        ];

        if (! empty($this->options['python'])) {
            $cmd[] = '--python='.$this->options['python'];
        }
        if (! empty($this->options['model'])) {
            $cmd[] = '--model='.$this->options['model'];
        }
        if (! empty($this->options['base_url'])) {
            $cmd[] = '--base-url='.$this->options['base_url'];
        }
        if ($sources !== '') {
            $cmd[] = '--sources='.$sources;
        }

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($cmd, $descriptors, $pipes, base_path(), $this->processEnv());

        if (! is_resource($process)) {
            $this->writeStatus($statusPath, ['status' => 'failed', 'error' => 'Failed to start RAGAS process.', 'finished_at' => now()->toIso8601String()]);

            return;
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $reportData = null;
        $reportFile = base_path($report);
        if (is_file($reportFile)) {
            $decoded = json_decode((string) file_get_contents($reportFile), true);
            if (is_array($decoded)) {
                $reportData = $decoded;
            }
        }

        $ok = $exitCode === 0;
        $this->writeStatus($statusPath, [
            'status' => $ok ? 'completed' : 'failed',
            'finished_at' => now()->toIso8601String(),
            'exit_code' => $exitCode,
            'error' => $ok ? null : trim($stderr ?: $stdout),
            'summary' => $reportData ? [
                'sample_count' => $reportData['sample_count'] ?? null,
                'average_faithfulness' => $reportData['average_faithfulness'] ?? null,
                'minimum_faithfulness' => $reportData['minimum_faithfulness'] ?? null,
                'maximum_faithfulness' => $reportData['maximum_faithfulness'] ?? null,
                'passed' => $reportData['passed'] ?? null,
            ] : null,
        ]);

        Log::info('Synthetic RAGAS evaluation finished', [
            'exit_code' => $exitCode,
            'report' => $reportFile,
        ]);
    }

    public function failed(?Throwable $e): void
    {
        $statusPath = base_path('storage/app/ragas/synthetic-status.json');
        $this->writeStatus($statusPath, [
            'status' => 'failed',
            'finished_at' => now()->toIso8601String(),
            'error' => $e?->getMessage() ?? 'Unknown failure',
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeStatus(string $path, array $data): void
    {
        File::ensureDirectoryExists(dirname($path));
        $existing = [];
        if (is_file($path)) {
            $decoded = json_decode((string) file_get_contents($path), true);
            if (is_array($decoded)) {
                $existing = $decoded;
            }
        }
        file_put_contents($path, json_encode(array_merge($existing, $data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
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

        foreach (['OPENAI_API_KEY', 'OPENROUTER_API_KEY', 'OPENAI_BASE_URL', 'RAGAS_EVALUATOR_MODEL'] as $key) {
            $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);
            if (is_string($value) && $value !== '') {
                $env[$key] = $value;
            }
        }

        return $env;
    }
}
