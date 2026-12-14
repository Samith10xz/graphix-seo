<?php

namespace App\Modules\AI\Providers;

use App\Contracts\AiProvider;
use App\Modules\AI\AiResponse;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Google Gemini generateContent API. */
class GeminiProvider implements AiProvider
{
    public function __construct(private array $config) {}

    public function name(): string
    {
        return 'gemini';
    }

    private function post(string $model, array $body): \Illuminate\Http\Client\Response
    {
        return Http::withHeaders(['x-goog-api-key' => $this->config['api_key']])
            ->timeout(config('ai.timeout', 120))
            ->retry(2, 2000, throw: false, when: fn ($e) => ! ($e instanceof \Illuminate\Http\Client\RequestException && $e->response->status() === 404))
            ->post("{$this->config['base_url']}/models/{$model}:generateContent", $body);
    }

    public function complete(string $system, string $prompt, array $options = []): AiResponse
    {
        if (empty($this->config['api_key'])) {
            throw new RuntimeException('GEMINI_API_KEY is not set');
        }

        $model = $this->config['model'];
        $generation = ['maxOutputTokens' => $options['max_tokens'] ?? config('ai.max_tokens', 4096)];
        if ($options['json'] ?? false) {
            $generation['responseMimeType'] = 'application/json';
        }

        $body = [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
            'generationConfig' => $generation,
        ];
        // Grounding: let Gemini run real Google searches; sources come back in groundingMetadata.
        if ($options['google_search'] ?? false) {
            $model = ($this->config['search_model'] ?? null) ?: $model;
            $body['tools'] = [['google_search' => (object) []]];
            unset($body['generationConfig']['responseMimeType']); // not allowed together with tools
        }

        $response = $this->post($model, $body);
        $tried = [];

        // A retired or unavailable model name (e.g. left in .env): try the current default once.
        $fallback = $this->config['fallback_model'] ?? null;
        if ($response->status() === 404 && $fallback && $fallback !== $model) {
            $model = $fallback;
            $response = $this->post($model, $body);
        }

        // Google Search requested but none run (e.g. not on this key's tier for this model): try the search fallback once.
        $searchFallback = $this->config['search_fallback_model'] ?? null;
        if (($options['google_search'] ?? false) && $response->successful() && $searchFallback && $searchFallback !== $model
            && empty($response->json('candidates.0.groundingMetadata.groundingChunks'))) {
            $retry = $this->post($searchFallback, $body);
            $tried[] = $searchFallback.' ('.$retry->status().', '.count($retry->json('candidates.0.groundingMetadata.groundingChunks') ?? []).' sources)';
            if ($retry->successful() && ! empty($retry->json('candidates.0.groundingMetadata.groundingChunks'))) {
                $model = $searchFallback;
                $response = $retry;
            }
        }

        if ($response->failed()) {
            throw new RuntimeException('Gemini API error '.$response->status().': '.$response->json('error.message', $response->body()));
        }

        $text = collect($response->json('candidates.0.content.parts', []))->pluck('text')->implode('');

        return new AiResponse(
            text: $text,
            model: $model,
            inputTokens: (int) $response->json('usageMetadata.promptTokenCount', 0),
            outputTokens: (int) $response->json('usageMetadata.candidatesTokenCount', 0),
            meta: [
                'grounding' => $response->json('candidates.0.groundingMetadata', []),
                'finish_reason' => $response->json('candidates.0.finishReason'),
                'thinking_tokens' => (int) $response->json('usageMetadata.thoughtsTokenCount', 0),
                'also_tried' => $tried,
            ],
        );
    }
}
