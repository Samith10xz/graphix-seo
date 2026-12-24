<?php

namespace App\Modules\Plan\Models;

use App\Models\User;
use App\Modules\Projects\Models\Project;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An approved fix with an owner and a date. Later crawls confirm it (see FixTasks). */
class FixTask extends Model
{
    public const OPEN = 'open';
    public const DONE = 'done';           // someone says it is done
    public const VERIFIED = 'verified';   // a crawl confirmed it
    public const REOPENED = 'reopened';   // marked done or confirmed before, but a crawl still finds the problem

    protected $fillable = ['project_id', 'step_row_id', 'step_key', 'title', 'detail', 'url', 'check', 'status', 'owner_id', 'due_on', 'done_at', 'checked_at'];

    protected $attributes = ['status' => self::OPEN];

    protected function casts(): array
    {
        return ['check' => 'array', 'due_on' => 'date', 'done_at' => 'datetime', 'checked_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function row(): BelongsTo
    {
        return $this->belongsTo(StepRow::class, 'step_row_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** Still needs work? */
    public function isPending(): bool
    {
        return in_array($this->status, [self::OPEN, self::REOPENED], true);
    }

    public function isOverdue(): bool
    {
        return $this->isPending() && $this->due_on?->lt(today());
    }
}
