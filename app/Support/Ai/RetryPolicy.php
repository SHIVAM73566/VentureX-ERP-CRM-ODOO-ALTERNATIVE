<?php

namespace App\Support\Ai;

/**
 * Bounded exponential backoff for transient AI provider failures.
 * All values are configuration-driven so tests can set zero delay.
 */
final class RetryPolicy
{
    public static function attempts(): int
    {
        $attempts = (int) config('ai.retry.attempts', 2);

        return max(1, min(5, $attempts));
    }

    public static function delayMs(int $attempt): int
    {
        $base = max(0, (int) config('ai.retry.base_ms', 250));
        $max = max(0, (int) config('ai.retry.max_ms', 4000));
        $delay = $base * (2 ** max(0, $attempt - 1));

        return (int) min($max, $delay);
    }

    public static function shouldRetry(int $status): bool
    {
        return $status === 429 || $status >= 500;
    }
}
