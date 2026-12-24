<?php

namespace App\Modules\Plan\Services;

use App\Modules\AI\AiManager;
use App\Modules\Competitors\Services\GeminiCompetitorFinder;
use App\Modules\Data\DataForSeoClient;
use App\Modules\Plan\Support\ClientBrief;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Asks one question to each AI search tool that is set up, and reads who the answer names. */
class AiAnswers
{
    public const GEMINI = 'Gemini';
    public const GOOGLE = 'Google AI Mode';
    public const CHATGPT = 'ChatGPT';

    public function __construct(private AiManager $ai, private DataForSeoClient $data, private GeminiCompetitorFinder $finder) {}

    /** @return list<string> */
    public function engines(): array
    {
        return array_values(array_filter([
            filled(config('ai.providers.gemini.api_key')) ? self::GEMINI : null,
            filled(config('services.dataforseo.login')) ? self::GOOGLE : null,
            filled(config('services.dataforseo.login')) ? self::CHATGPT : null,
        ]));
    }

    /** @return list<array{engine:string, mentioned:string, others:string, answer:string}> */
    public function ask(Project $project, string $question): array
    {
        $names = $this->names($project);
        $out = [];
        foreach ($this->engines() as $engine) {
            try {
                [$text, $sites] = $this->answer($engine, $project, $question);
                $out[] = ['engine' => $engine] + self::read($text, $sites, $project->domain, $names);
            } catch (Throwable $e) {
                Log::warning('AI answer failed', ['project' => $project->id, 'engine' => $engine, 'error' => $e->getMessage()]);
                $out[] = ['engine' => $engine, 'mentioned' => 'No answer', 'others' => '', 'answer' => self::reason($engine, $e)];
            }
        }

        return $out;
    }

    /** @return array{0:string, 1:list<string>} answer text, domains it used */
    private function answer(string $engine, Project $project, string $question): array
    {
        if ($engine === self::GOOGLE) {
            return $this->data->aiMode($question, $project->country, $project->language);
        }
        if ($engine === self::CHATGPT) {
            return $this->data->chatGpt($question, $project->country);
        }

        // The client is not named in the prompt: that would lead the answer.
        $country = ProjectController::COUNTRIES[$project->country] ?? $project->country;
        $r = $this->ai->run('search', 'ai_visibility', $project,
            system: "You help a customer in {$country}. Search Google first, then answer in under 200 words and name specific businesses.",
            prompt: $question, options: ['google_search' => true, 'max_tokens' => 8192]);

        return [$r->text, $this->finder->sourceDomains($r->meta['grounding'] ?? [])];
    }

    /** Names that count as this business. A name of under 4 letters matches too much by chance. @return list<string> */
    private function names(Project $project): array
    {
        return array_values(array_filter(array_unique([$project->domain, ClientBrief::for($project)->businessName($project)]), fn ($n) => mb_strlen($n) >= 4));
    }

    /**
     * @param  list<string>  $sites
     * @param  list<string>  $names
     * @return array{mentioned:string, others:string, answer:string}
     */
    public static function read(string $text, array $sites, string $domain, array $names): array
    {
        $plain = trim(preg_replace('/\s+/u', ' ', str_replace(['**', '##', '`'], '', preg_replace('/\[?\[([^\]]*)\]\]?\([^)]*\)/u', '$1', $text))));
        $sites = array_values(array_unique(array_filter(array_map(GeminiCompetitorFinder::clean(...), $sites))));
        $isOwn = fn ($s) => $s === $domain || str_ends_with($s, '.'.$domain);
        $named = array_filter($names, fn ($n) => preg_match('/(?<![\p{L}\p{N}])'.preg_quote($n, '/').'(?![\p{L}\p{N}])/iu', $plain));

        return [
            'mentioned' => match (true) {
                $plain === '' => 'No answer',
                $named !== [] => 'Yes',
                array_filter($sites, $isOwn) !== [] => 'Linked only',
                default => 'No',
            },
            'others' => implode("\n", array_slice(array_values(array_filter($sites, fn ($s) => ! $isOwn($s))), 0, 10)),
            'answer' => mb_strlen($plain) > 400 ? mb_substr($plain, 0, 400).'…' : $plain,
        ];
    }

    private static function reason(string $engine, Throwable $e): string
    {
        $status = $e instanceof \Illuminate\Http\Client\RequestException ? $e->response->status() : 0;

        return match (true) {
            $status === 402 => 'The DataForSEO account has no credit left.',
            str_contains($e->getMessage(), 'not mapped to a DataForSEO location') => 'Not available for this country yet.',
            (bool) preg_match('/API error (400|401|403)/', $e->getMessage()), in_array($status, [401, 403], true) => 'The key for this service was not accepted.',
            str_contains($e->getMessage(), '429') => 'The limit of the key was reached. Try again later.',
            default => "{$engine} did not answer this time.",
        };
    }
}
