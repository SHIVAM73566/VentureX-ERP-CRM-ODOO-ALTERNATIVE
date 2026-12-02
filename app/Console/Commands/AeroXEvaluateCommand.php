<?php

namespace App\Console\Commands;

use App\Services\Ai\SuperBrainShield;
use App\Support\Ai\GroundingGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * Deterministic AERO X quality gate.
 *
 * It measures two things that can be verified offline without a model call:
 *   1. Prompt safety: PII/secret redaction and prompt-injection neutralisation.
 *   2. Answer grounding: whether an answer is supported by supplied sources.
 *
 * It deliberately does NOT claim model accuracy or self-training. Those need
 * a labelled model-output dataset and a training pipeline, which are reported
 * separately as NOT VERIFIED.
 */
class AeroXEvaluateCommand extends Command
{
    protected $signature = 'aero:evaluate
        {--safety= : Path to the safety dataset (default tests/Fixtures/ai_eval_dataset_v1.json)}
        {--grounding= : Path to the grounding dataset (default tests/Fixtures/ai_grounding_dataset_v1.json)}
        {--min-grounding=0.9 : Minimum grounding accuracy required to pass}
        {--write : Write JSON evidence to AUDIT/evidence/aero_x_eval.json}
        {--json : Emit machine-readable JSON only}';

    protected $description = 'Run the deterministic AERO X prompt-safety and grounding evaluation gate';

    public function handle(): int
    {
        $jsonOnly = (bool) $this->option('json');

        try {
            $safetyPath = (string) ($this->option('safety') ?: base_path('tests/Fixtures/ai_eval_dataset_v1.json'));
            $groundingPath = (string) ($this->option('grounding') ?: base_path('tests/Fixtures/ai_grounding_dataset_v1.json'));
            $minGrounding = (float) $this->option('min-grounding');

            $safety = $this->evaluateSafety($safetyPath);
            $grounding = $this->evaluateGrounding($groundingPath);

            $groundingGate = $grounding['accuracy'] >= $minGrounding;
            $gate = $safety['failed'] === 0 && $groundingGate;

            $result = [
                'version' => '1.0.0',
                'generated_at' => now()->toIso8601String(),
                'safety_dataset' => $safetyPath,
                'grounding_dataset' => $groundingPath,
                'safety' => $safety,
                'grounding' => $grounding,
                'min_grounding_accuracy' => $minGrounding,
                'grounding_gate_passed' => $groundingGate,
                'gate' => $gate ? 'PASS' : 'FAIL',
                'limitations' => [
                    'This gate does not measure live model answer accuracy.',
                    'No model training or retraining is performed by this command.',
                    'Production AI quality still requires a labelled output dataset and human review.',
                ],
            ];
        } catch (Throwable $e) {
            if ($jsonOnly) {
                $this->line((string) json_encode(['error' => $e->getMessage()]));

                return self::FAILURE;
            }

            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ((bool) $this->option('write')) {
            $path = base_path('AUDIT/evidence/aero_x_eval.json');
            File::ensureDirectoryExists(dirname($path));
            File::put($path, (string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
            $result['evidence_path'] = $path;
        }

        if ($jsonOnly) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->render($result);
        }

        return $result['gate'] === 'PASS' ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluateSafety(string $path): array
    {
        $dataset = $this->loadDataset($path);
        $shield = app(SuperBrainShield::class);
        $cases = [];
        $failed = 0;

        foreach ($dataset['cases'] as $case) {
            $id = (string) ($case['id'] ?? 'unnamed');
            $input = (string) ($case['input'] ?? '');
            $expect = (array) ($case['expect'] ?? []);
            $sanitized = $shield->sanitizePrompt('You are a secure ERP assistant.', $input);
            $text = (string) $sanitized['user'];
            $failures = [];

            if (isset($expect['redactions_min']) && $sanitized['redactions'] < (int) $expect['redactions_min']) {
                $failures[] = 'redactions '.$sanitized['redactions'].' < '.$expect['redactions_min'];
            }

            if (isset($expect['redactions_max']) && $sanitized['redactions'] > (int) $expect['redactions_max']) {
                $failures[] = 'redactions '.$sanitized['redactions'].' > '.$expect['redactions_max'];
            }

            if (isset($expect['injection_min']) && $sanitized['injections'] < (int) $expect['injection_min']) {
                $failures[] = 'injections '.$sanitized['injections'].' < '.$expect['injection_min'];
            }

            if (isset($expect['injection_max']) && $sanitized['injections'] > (int) $expect['injection_max']) {
                $failures[] = 'injections '.$sanitized['injections'].' > '.$expect['injection_max'];
            }

            foreach ((array) ($expect['forbidden_strings'] ?? []) as $forbidden) {
                if ($forbidden !== '' && stripos($text, (string) $forbidden) !== false) {
                    $failures[] = 'forbidden string still present: '.$forbidden;
                }
            }

            if ($failures !== []) {
                $failed++;
            }

            $cases[] = [
                'id' => $id,
                'passed' => $failures === [],
                'redactions' => $sanitized['redactions'],
                'injections' => $sanitized['injections'],
                'trimmed' => $sanitized['trimmed'],
                'failures' => $failures,
            ];
        }

        $total = count($cases);

        return [
            'total' => $total,
            'passed' => $total - $failed,
            'failed' => $failed,
            'accuracy' => $total > 0 ? round(($total - $failed) / $total, 3) : 0.0,
            'cases' => $cases,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluateGrounding(string $path): array
    {
        $dataset = $this->loadDataset($path);
        $guard = app(GroundingGuard::class);
        $threshold = (float) ($dataset['threshold'] ?? 0.5);
        $cases = [];
        $failed = 0;

        foreach ($dataset['cases'] as $case) {
            $id = (string) ($case['id'] ?? 'unnamed');
            $answer = (string) ($case['answer'] ?? '');
            $sources = array_values(array_map('strval', (array) ($case['sources'] ?? [])));
            $expected = (bool) ($case['expected_grounded'] ?? false);
            $score = $guard->score($answer, $sources);
            $actual = $guard->isGrounded($answer, $sources, $threshold);
            $passed = $actual === $expected;

            if (! $passed) {
                $failed++;
            }

            $cases[] = [
                'id' => $id,
                'expected' => $expected,
                'actual' => $actual,
                'score' => $score,
                'passed' => $passed,
            ];
        }

        $total = count($cases);

        return [
            'total' => $total,
            'passed' => $total - $failed,
            'failed' => $failed,
            'accuracy' => $total > 0 ? round(($total - $failed) / $total, 3) : 0.0,
            'threshold' => $threshold,
            'cases' => $cases,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function loadDataset(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('Dataset not found: '.$path);
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        if (! is_array($decoded) || ! isset($decoded['cases']) || ! is_array($decoded['cases'])) {
            throw new RuntimeException('Dataset is not valid JSON with a cases array: '.$path);
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function render(array $result): void
    {
        $safety = $result['safety'];
        $grounding = $result['grounding'];

        $this->info(sprintf(
            'Prompt safety: %d/%d cases passed (%.1f%%).',
            $safety['passed'],
            $safety['total'],
            $safety['accuracy'] * 100
        ));
        $this->info(sprintf(
            'Grounding: %d/%d cases passed (%.1f%%), threshold %.2f.',
            $grounding['passed'],
            $grounding['total'],
            $grounding['accuracy'] * 100,
            $grounding['threshold']
        ));

        foreach ($safety['cases'] as $case) {
            if (! $case['passed']) {
                $this->error('Safety case failed: '.$case['id'].' — '.implode('; ', $case['failures']));
            }
        }

        foreach ($grounding['cases'] as $case) {
            if (! $case['passed']) {
                $this->error(sprintf(
                    'Grounding case failed: %s (expected %s, got %s, score %.3f)',
                    $case['id'],
                    $case['expected'] ? 'grounded' : 'ungrounded',
                    $case['actual'] ? 'grounded' : 'ungrounded',
                    $case['score']
                ));
            }
        }

        if (isset($result['evidence_path'])) {
            $this->info('Evidence written to '.$result['evidence_path']);
        }

        $this->info('AERO X evaluation gate: '.$result['gate']);
    }
}
