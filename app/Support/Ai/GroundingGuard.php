<?php

namespace App\Support\Ai;

/**
 * Lightweight lexical grounding check for AI answers. It reports the share
 * of answer tokens that also appear in the supplied source passages; callers
 * can require a minimum overlap before presenting an AI answer as grounded.
 * This is a deterministic regression aid, not a substitute for human review.
 */
class GroundingGuard
{
    /** @param array<int, string> $sources */
    public function score(string $answer, array $sources): float
    {
        $answerTokens = $this->tokens($answer);
        if ($answerTokens === []) {
            return 0.0;
        }

        $sourceTokens = [];
        foreach ($sources as $source) {
            foreach ($this->tokens((string) $source) as $token) {
                $sourceTokens[$token] = true;
            }
        }

        $matched = 0;
        foreach ($answerTokens as $token) {
            if (isset($sourceTokens[$token])) {
                $matched++;
            }
        }

        return round($matched / count($answerTokens), 3);
    }

    /** @param array<int, string> $sources */
    public function isGrounded(string $answer, array $sources, float $threshold = 0.5): bool
    {
        return $this->score($answer, $sources) >= $threshold;
    }

    /** @return array<int, string> */
    private function tokens(string $text): array
    {
        preg_match_all('/[a-z0-9]+/', strtolower($text), $matches);

        return array_values(array_unique($matches[0] ?? []));
    }
}
