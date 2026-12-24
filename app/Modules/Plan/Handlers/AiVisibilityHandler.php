<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Plan\Jobs\CheckAiQuestion;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Services\AiAnswers;
use App\Modules\Plan\Support\ClientBrief;
use App\Modules\Plan\Support\StepResult;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;

/**
 * Asks AI search tools what a customer would ask, and records who they name.
 * Each question runs as its own job (CheckAiQuestion): an answer can take a minute.
 */
class AiVisibilityHandler extends TableStepHandler
{
    public const REFRESH_AFTER_CRAWL = false; // every answer costs a little
    public const DECIDE = false;
    public const MAX_QUESTIONS = 5;

    public function __construct(private AiAnswers $answers) {}

    public function intro(): string
    {
        return 'Whether AI answers name this business when customers ask, and which websites they use instead. Answers change from day to day, so watch the trend and not one result.';
    }

    public function columns(): array
    {
        return [
            'question' => ['Question', 'text'],
            'engine' => ['Asked', 'text'],
            'mentioned' => ['Business named?', 'pill', ['map' => ['Yes' => 'ok', 'Linked only' => 'info', 'No' => 'crit', 'No answer' => 'neutral']]],
            'others' => ['Other websites used', 'long'],
            'answer' => ['Start of the answer', 'long'],
            'asked_on' => ['Date', 'text'],
        ];
    }

    public function generate(ProjectStep $step): void
    {
        $questions = $this->questions($step->project, $step);
        $needs = match (true) {
            $this->answers->engines() === [] => 'This step needs a Gemini key or DataForSEO credit on the server.',
            $questions === [] => 'Write the questions to ask below, or fill in the services and areas in the Client Brief, then press Refresh data.',
            default => null,
        };
        $step->update([
            'status' => $step->isApproved() ? $step->status : ($needs ? ProjectStep::READY : ProjectStep::GENERATING),
            'data' => array_merge($step->data ?? [], ['needs' => $needs]),
        ]);
        if (! $needs) {
            CheckAiQuestion::dispatch($step->id, $questions)->afterCommit();
        }
    }

    public function build(Project $project, ProjectStep $step): StepResult
    {
        throw new \LogicException('AI answers are collected by CheckAiQuestion.');
    }

    /** The team's own questions, else ones made from the brief or the tracked keywords. @return list<string> */
    public function questions(Project $project, ProjectStep $step): array
    {
        $own = self::clean($step->data['questions'] ?? []);
        if ($own) {
            return $own;
        }
        $brief = ClientBrief::for($project);
        $area = $brief->lines('areas')[0] ?? ProjectController::COUNTRIES[$project->country] ?? $project->country;
        $topics = $brief->lines('services') ?: $project->keywords()->orderByRaw('volume is null')->orderByDesc('volume')->orderBy('id')->limit(self::MAX_QUESTIONS)->pluck('keyword')->all();

        return self::clean(array_map(fn ($t) => str_contains(mb_strtolower($t), mb_strtolower($area))
            ? "Which companies are best for {$t}?" : "Which companies are best for {$t} in {$area}?", $topics));
    }

    /** @return list<string> */
    public static function clean(array $questions): array
    {
        $questions = array_filter(array_map(fn ($q) => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $q)), 0, 300), $questions));

        return array_slice(array_values(array_unique($questions)), 0, self::MAX_QUESTIONS);
    }
}
