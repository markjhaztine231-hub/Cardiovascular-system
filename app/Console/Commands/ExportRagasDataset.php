<?php

namespace App\Console\Commands;

use App\Http\Controllers\AiController;
use App\Models\SoapNote;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class ExportRagasDataset extends Command
{
    protected $signature = 'ai:export-ragas-dataset
        {--output=storage/app/ragas/dataset.jsonl : Destination JSONL file}
        {--limit=200 : Maximum number of abstracts to export}';

    protected $description = 'Export anonymized abstracts and their exact retrieved context for RAGAS faithfulness evaluation.';

    public function handle(AiController $ai): int
    {
        $path = base_path($this->option('output'));
        File::ensureDirectoryExists(dirname($path));

        $notes = SoapNote::query()
            ->whereNotNull('ai_summary')
            ->where('ai_summary', '<>', '')
            ->with(['encounter.patient.user'])
            ->latest('id')
            ->limit((int) $this->option('limit'))
            ->get();

        $handle = fopen($path, 'w');
        if ($handle === false) {
            $this->error("Could not open {$path} for writing.");

            return self::FAILURE;
        }

        $count = 0;

        foreach ($notes as $note) {
            $encounter = $note->encounter;
            $patient = $encounter?->patient;
            $user = $patient?->user;

            if (! $user) {
                continue;
            }

            $snapshot = is_string($note->ai_context_snapshot)
                ? json_decode($note->ai_context_snapshot, true)
                : null;

            if (is_array($snapshot) && ! empty($snapshot['emr'])) {
                $emr = $snapshot['emr'];
                $pubmed = (string) ($snapshot['pubmed'] ?? '');
                $pha = (string) ($snapshot['pha'] ?? '');
                $query = 'Write a concise 3-sentence clinical abstract using the retrieved EMR, PubMed and PhilHeart context.';
            } else {
                // Backward compatibility for abstracts generated before the
                // context snapshot column existed.
                $history = $patient->encounters()
                    ->with([
                        'soapNote', 'diagnoses', 'vitalSigns', 'echocardiogram',
                        'dopplerStudy', 'treadmillTest', 'stressEcho', 'abpm',
                    ])
                    ->orderByDesc('started_at')
                    ->get();

                [, $emr] = $ai->anonymizeForAi($user, $history);

                $diagnosis = $history->first()?->diagnoses->first()?->description
                    ?? 'Cardiovascular Disease';

                try {
                    $pubmed = $ai->fetchPubMedLiterature($diagnosis);
                } catch (\Throwable $e) {
                    $pubmed = '';
                }

                try {
                    $pha = $ai->retrieveRelevantGuidelines($diagnosis, 3);
                } catch (\Throwable $e) {
                    $pha = '';
                }

                $query = 'Write a concise 3-sentence clinical abstract using the retrieved EMR, PubMed and PhilHeart context.';
            }

            $contexts = [];

            foreach ((array) $emr as $row) {
                $contexts[] = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }

            if ($pubmed !== '') {
                $contexts[] = "PubMed literature:\n{$pubmed}";
            }

            if ($pha !== '') {
                $contexts[] = "PhilHeart guideline sections:\n{$pha}";
            }

            if ($contexts === []) {
                continue;
            }

            fwrite($handle, json_encode([
                'soap_note_id' => $note->id,
                'user_input' => $query,
                'response' => $note->ai_summary,
                'retrieved_contexts' => $contexts,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL);

            $count++;
        }

        fclose($handle);

        $this->info("Exported {$count} RAGAS samples to ".$this->option('output'));

        return self::SUCCESS;
    }
}
