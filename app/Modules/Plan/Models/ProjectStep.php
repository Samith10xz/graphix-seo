<?php

namespace App\Modules\Plan\Models;

use App\Models\User;
use App\Modules\Projects\Models\Project;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class ProjectStep extends Model
{
    public const LOCKED = 'locked';
    public const READY = 'ready';
    public const GENERATING = 'generating';
    public const REVIEW = 'review';
    public const APPROVED = 'approved';

    protected $fillable = ['project_id', 'key', 'name', 'position', 'enabled', 'custom', 'status', 'data', 'notes', 'approved_by', 'approved_at'];

    protected function casts(): array
    {
        return ['data' => 'array', 'enabled' => 'boolean', 'custom' => 'boolean', 'approved_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function rows(): HasMany
    {
        return $this->hasMany(StepRow::class)->orderBy('position')->orderBy('id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isApproved(): bool
    {
        return $this->status === self::APPROVED;
    }

    /** Open from the start, whatever the state of the steps before it (brief and trackers). */
    public function isUngated(): bool
    {
        return (bool) ($this->definition()['ungated'] ?? false);
    }

    /**
     * The step to work on now, from a list in plan order. Null when the plan is complete.
     *
     * @param  Collection<int, ProjectStep>  $steps
     */
    public static function current(Collection $steps): ?self
    {
        $left = $steps->reject(fn (self $s) => $s->isApproved());

        return $left->first(fn (self $s) => ! ($s->definition()['tracker'] ?? false)) ?? $left->first();
    }

    /** The config entry for this step (null for custom client-only steps). */
    public function definition(): ?array
    {
        return collect(config('seo_plan.steps'))->firstWhere('key', $this->key);
    }
}
