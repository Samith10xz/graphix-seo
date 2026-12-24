<?php

namespace App\Modules\Plan\Jobs;

use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Services\AiAnswers;
use App\Modules\Plan\Services\StepRows;
use App\Modules\Plan\Support\StepResult;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Asks one question to every AI tool, then queues the next one. The last one stores all answers. */
class CheckAiQuestion implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1; // answers are paid for: do not ask twice
    public int $timeout = 300;

    /**
     * @param  list<string>  $questions
     * @param  list<array{key:string, data:array}>  $rows  answers collected so far
     */
    public function __construct(public int $stepId, public array $questions, public int $index = 0, public array $rows = []) {}

    public function handle(AiAnswers $answers, StepRows $store): void
    {
        $step = ProjectStep::with('project')->find($this->stepId);
        if (! $step?->project) {
            return;
        }
        $rows = $this->rows;
        $question = $this->questions[$this->index];
        foreach ($answers->ask($step->project, $question) as $a) {
            $rows[] = ['key' => $a['engine'].'|'.$question, 'data' => ['question' => $question] + $a + ['asked_on' => now()->format('j M Y')]];
        }
        $this->next($step, $rows, $store);
    }

    /** @param list<array{key:string, data:array}> $rows */
    private function next(ProjectStep $step, array $rows, StepRows $store): void
    {
        if (isset($this->questions[$this->index + 1])) {
            self::dispatch($this->stepId, $this->questions, $this->index + 1, $rows);

            return;
        }

        // Share of answers that named or linked the business, per run: the number worth watching.
        $given = array_filter($rows, fn ($r) => $r['data']['mentioned'] !== 'No answer');
        $history = $step->fresh()->data['history'] ?? [];
        if ($given) {
            $history[] = ['date' => now()->toDateString(), 'answers' => count($given),
                'named' => count(array_filter($given, fn ($r) => in_array($r['data']['mentioned'], ['Yes', 'Linked only'], true)))];
        }
        $store->store($step, new StepResult($rows,
            notice: $given ? null : 'None of the AI tools answered. The reasons are in the table.',
            extra: ['history' => array_slice($history, -12)]));
    }

    public function failed(Throwable $e): void
    {
        $step = ProjectStep::find($this->stepId);
        if ($step) {
            $this->next($step, $this->rows, app(StepRows::class)); // go on with the other questions
        }
    }
}
