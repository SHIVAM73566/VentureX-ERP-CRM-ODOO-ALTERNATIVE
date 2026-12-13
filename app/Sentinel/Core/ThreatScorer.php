<?php

declare(strict_types=1);

namespace App\Sentinel\Core;

/**
 * Deterministic 0-100 request scoring.
 *
 * Content patterns alone are capped at 50 so a suspicious string on its own
 * can never reach the block threshold. Blocking requires corroborating
 * behaviour (credential stuffing, honeypot hits, dangerous uploads, ...).
 */
final class ThreatScorer
{
    public const PATTERN_CAP = 50;

    private const PATTERNS = [
        'sqli' => [35, '/(\bunion\b[\s\/*()]+(all[\s\/*]+)?select\b|[\'"]\s*\b(or|and)\b\s*[\'"]?\d+[\'"]?\s*=\s*[\'"]?\d+|\bsleep\s*\(\s*\d+\s*\)|\binformation_schema\b|;\s*drop\s+table\b)/i'],
        'xss' => [30, '/(<\s*script\b|javascript\s*:|<[^>]+\bon(error|load|click|mouseover)\s*=)/i'],
        'traversal' => [35, '/(\.\.[\/\\\\]){2,}|\/etc\/passwd|php:\/\/(filter|input)/i'],
        'cmdi' => [35, '/([;&|`]\s*(cat|curl|wget|bash|sh|nc|whoami)\b|\$\((cat|curl|wget|id|whoami)\b)/i'],
        'nosqli' => [20, '/\$(where|ne|gt|regex)\b/'],
        'prompt_injection' => [20, '/(ignore (all |any )?(previous|prior|above) instructions|reveal (your )?system prompt|you are now (in )?developer mode)/i'],
    ];

    private const SIGNALS = [
        'rate_exceeded' => 30,
        'auth_failures' => 35,
        'credential_stuffing' => 45,
        'enumeration' => 40,
        'forbidden_burst' => 35,
        'dangerous_upload' => 50,
        'honeypot' => 90,
    ];

    /**
     * @param  string[]  $inputs
     * @param  string[]  $signals
     * @return array{score:int, rules:string[]}
     */
    public function score(array $inputs, array $signals = []): array
    {
        $rules = [];
        $pattern = 0;
        $text = '';

        foreach ($inputs as $value) {
            $text .= "\n".rawurldecode(substr((string) $value, 0, 4096));
            if (strlen($text) > 32768) {
                break;
            }
        }

        foreach (self::PATTERNS as $name => [$weight, $regex]) {
            if (preg_match($regex, $text) === 1) {
                $pattern += $weight;
                $rules[] = $name;
            }
        }

        $score = min($pattern, self::PATTERN_CAP);

        foreach (array_unique($signals) as $signal) {
            if (isset(self::SIGNALS[$signal])) {
                $score += self::SIGNALS[$signal];
                $rules[] = $signal;
            }
        }

        return ['score' => min(100, $score), 'rules' => array_values(array_unique($rules))];
    }

    public function action(int $score, int $monitor = 30, int $throttle = 60, int $block = 80): string
    {
        return match (true) {
            $score >= $block => 'block',
            $score >= $throttle => 'throttle',
            $score >= $monitor => 'monitor',
            default => 'allow',
        };
    }

    /** @return array<string, array{0:int, 1:string}> */
    public static function patterns(): array
    {
        return self::PATTERNS;
    }

    /** @return array<string, int> */
    public static function signals(): array
    {
        return self::SIGNALS;
    }
}
