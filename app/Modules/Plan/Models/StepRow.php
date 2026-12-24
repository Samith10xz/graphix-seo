<?php

namespace App\Modules\Plan\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** One line of a plan step: collected data plus the team's edits and decision. */
class StepRow extends Model
{
    public const OPEN = 'open';
    public const APPROVED = 'approved';
    public const DISMISSED = 'dismissed';

    protected $fillable = ['project_step_id', 'row_key', 'position', 'state', 'data', 'edits'];

    protected $attributes = ['state' => self::OPEN];

    protected function casts(): array
    {
        return ['data' => 'array', 'edits' => 'array'];
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(ProjectStep::class, 'project_step_id');
    }

    public function task(): HasOne
    {
        return $this->hasOne(FixTask::class);
    }

    /** The value to show: the team's edit when there is one. */
    public function value(string $key): mixed
    {
        return array_key_exists($key, $this->edits ?? []) ? $this->edits[$key] : ($this->data[$key] ?? null);
    }
}
