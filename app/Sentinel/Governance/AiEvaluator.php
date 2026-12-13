<?php

declare(strict_types=1);

namespace App\Sentinel\Governance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records a quality / cost / latency evaluation for every AI completion.
 *
 * This is deliberately heuristic: no prompt or completion text is stored, and
 * the score is advisory. Blocking exists only to create an operational signal,
 * never to silently change application behaviour.
 */
final class AiEvaluator
{
    /**
     * @return array{quality_score:float, latency_ms:int, cost_usd:float, blocked:bool}
     */
    public function record(
        string $task,
        string $provider,
        ?string $model,
        string $content,
        int $latencyMs,
        float $cost,
        ?string $tenantId = null,
        ?string $requestId = null,
    ): array {
        $quality = $this->quality($content);
        $blocked = $quality < (float) config('sentinel.governance.ai_min_quality', 0.55)
            || $latencyMs > (int) config('sentinel.governance.ai_max_latency_ms', 20000)
            || $cost > (float) config('sentinel.governance.ai_max_cost_usd', 0.25);

        DB::table('sentinel_ai_evaluations')->insert([
            'request_id' => $requestId ? Str::limit($requestId, 64, '') : null,
            'task' => Str::limit($task, 80, ''),
            'provider' => Str::limit($provider, 40, ''),
            'model' => $model ? Str::limit($model, 120, '') : null,
            'quality_score' => $quality,
            'latency_ms' => max(0, $latencyMs),
            'cost_usd' => max(0, $cost),
            'blocked' => $blocked,
            'tenant_id' => $tenantId,
            'created_at' => now(),
        ]);

        return [
            'quality_score' => $quality,
            'latency_ms' => $latencyMs,
            'cost_usd' => $cost,
            'blocked' => $blocked,
        ];
    }

    /**
     * @return array{quality:float, latency_ms:float, cost_usd:float, samples:int, blocked:int}
     */
    public function summary(int $hours = 24, ?string $tenantId = null): array
    {
        $row = DB::table('sentinel_ai_evaluations')
            ->when($tenantId !== null, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('created_at', '>=', now()->subHours(max(1, $hours)))
            ->selectRaw('avg(quality_score) as quality, avg(latency_ms) as latency_ms, avg(cost_usd) as cost_usd, count(*) as samples, sum(case when blocked = 1 then 1 else 0 end) as blocked')
            ->first();

        return [
            'quality' => round((float) ($row->quality ?? 0), 4),
            'latency_ms' => round((float) ($row->latency_ms ?? 0), 2),
            'cost_usd' => round((float) ($row->cost_usd ?? 0), 6),
            'samples' => (int) ($row->samples ?? 0),
            'blocked' => (int) ($row->blocked ?? 0),
        ];
    }

    private function quality(string $content): float
    {
        $text = trim($content);
        $length = mb_strlen($text);

        if ($length === 0) {
            return 0.0;
        }

        $score = 0.35 + min(0.45, ($length / 4000) * 0.45);

        if (preg_match('/[.!?。]\s*$/', $text) === 1) {
            $score += 0.10;
        }

        if (preg_match('/\b(stack trace|fatal error|undefined variable|segmentation fault)\b/i', $text) === 1) {
            $score -= 0.30;
        }

        if (preg_match('/\b(I cannot|I can\'t|unable to)\b/i', $text) === 1 && $length < 120) {
            $score -= 0.10;
        }

        return round(max(0.0, min(1.0, $score)), 2);
    }
}
