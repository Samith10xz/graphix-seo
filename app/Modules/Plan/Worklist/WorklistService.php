<?php

namespace App\Modules\Plan\Worklist;

use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Services\PlanService;
use App\Modules\Plan\Support\SitePath;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Changes to a worklist step, shared by the screen and the connector's tools. */
class WorklistService
{
    public function __construct(private PlanService $plan) {}

    public function handler(ProjectStep $step): ?Worklist
    {
        $handler = $this->plan->handlerFor($step);

        return $handler instanceof Worklist ? $handler : null;
    }

    /**
     * @param  list<array{id:string, values?:array<string,?string>, status?:?string, reset?:bool}>  $changes
     *
     * @throws ValidationException when a change does not fit its row; nothing is saved then
     */
    public function change(ProjectStep $step, array $changes, ?string $by = null): ProjectStep
    {
        $this->mustBeOpen($step);
        $rows = collect($this->handler($step)->rows($step))->keyBy('id');
        $clean = [];
        foreach ($changes as $c) {
            $row = $rows->get($c['id']) ?? throw ValidationException::withMessages(['id' => 'That row is no longer on the list. Reload the page.']);
            $clean[] = ['id' => $c['id'], 'reset' => ! empty($c['reset']), 'values' => $this->values($step, $row, $c['values'] ?? []), 'status' => $this->status($c)];
        }

        return $this->store($step, function (array $data) use ($clean, $by) {
            foreach ($clean as $c) {
                $item = $c['reset'] || ! empty($data['items'][$c['id']]['auto']) ? [] : ($data['items'][$c['id']] ?? []);
                if ($c['values']) {
                    $item['values'] = array_merge($item['values'] ?? [], $c['values']);
                    $item['by'] = $by;
                }
                if ($c['status'] !== null) {
                    $item['status'] = $c['status'];
                }
                if (($item['status'] ?? null) === 'todo') {
                    unset($item['status']); // back to what the app works out
                }
                unset($data['items'][$c['id']]);
                if (array_filter($item)) {
                    $data['items'][$c['id']] = array_filter($item, fn ($v) => $v !== null) + ['at' => ''];
                    $data['items'][$c['id']]['at'] = now()->toIso8601String();
                }
            }

            return $data;
        });
    }

    /** Look at rows on the live site and keep what was seen. Fine on an approved step: it changes no decisions. */
    public function look(ProjectStep $step, array $ids): ProjectStep
    {
        abort_if($step->status === ProjectStep::LOCKED, 422, 'This step is locked.');
        $handler = $this->handler($step);
        $found = $handler->look($step->project, $this->pick($step, $ids, Worklist::LIVE_BATCH));
        $live = $handler->live($step);

        return $this->store($step, fn (array $data) => ['live' => array_merge($live, (array) ($data['live'] ?? []), $found)] + $data);
    }

    /** @throws RuntimeException when the AI is not available */
    public function write(ProjectStep $step, array $ids): ProjectStep
    {
        $this->mustBeOpen($step);
        $rows = $this->pick($step, $ids, Worklist::AI_BATCH);
        $written = array_intersect_key($this->handler($step)->write($step->project, $rows), array_column($rows, null, 'id'));
        if ($written === []) {
            throw new RuntimeException('The AI gave nothing usable for these. Try again, or type your own.');
        }

        return $this->change($step, array_map(fn ($id, $values) => ['id' => (string) $id, 'values' => $values], array_keys($written), $written), 'ai');
    }

    private function pick(ProjectStep $step, array $ids, int $max): array
    {
        return array_slice(array_values(array_filter($this->handler($step)->rows($step), fn ($r) => in_array($r['id'], $ids, true))), 0, $max);
    }

    private function values(ProjectStep $step, array $row, array $values): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            $field = collect($row['fields'])->firstWhere('key', $key) ?? throw ValidationException::withMessages(['values' => "This row has no field “{$key}”."]);
            $value = trim((string) $value);
            if ($field['type'] === 'select' && ! array_key_exists($value, $field['options'])) {
                throw ValidationException::withMessages(['values' => "“{$value}” is not one of the choices for {$field['label']}."]);
            }
            if ($field['type'] === 'line') {
                $value = trim(preg_replace('/\s+/u', ' ', $value));
            }
            $out[$key] = $field['type'] === 'page' && $value !== '' ? SitePath::clean($step->project, $value) : $value;
        }

        return $out;
    }

    private function status(array $change): ?string
    {
        $status = $change['status'] ?? null;
        if ($status !== null && ! in_array($status, ['todo', 'done', 'skip'], true)) {
            throw ValidationException::withMessages(['status' => 'Use todo, done or skip.']);
        }

        return $status;
    }

    private function mustBeOpen(ProjectStep $step): void
    {
        abort_if(in_array($step->status, [ProjectStep::LOCKED, ProjectStep::APPROVED], true), 422, 'This step is not open for changes.');
    }

    /** Change the step's data as it is at that moment, so two people (or a check still running) do not undo each other. */
    private function store(ProjectStep $step, callable $change): ProjectStep
    {
        return DB::transaction(function () use ($step, $change) {
            $fresh = ProjectStep::whereKey($step->id)->lockForUpdate()->firstOrFail();
            $fresh->update(['data' => $change($fresh->data ?? [])]);

            return $fresh;
        });
    }
}
