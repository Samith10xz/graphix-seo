<?php

namespace App\Modules\AI;

final class AiResponse
{
    public function __construct(
        public readonly string $text,
        public readonly string $model,
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
        /** Provider extras, e.g. Gemini's groundingMetadata when Google Search was used. */
        public readonly array $meta = [],
    ) {}

    /** Decode a JSON answer, tolerating ```json fences. */
    public function json(): ?array
    {
        $raw = trim(preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($this->text)));
        $data = json_decode($raw, true);
        if (! is_array($data)) {
            // Text around the JSON (common with search grounding): take the outermost {...} block.
            $start = strpos($raw, '{');
            $end = strrpos($raw, '}');
            if ($start !== false && $end > $start) {
                $data = json_decode(substr($raw, $start, $end - $start + 1), true);
            }
        }

        return is_array($data) ? $data : null;
    }
}
