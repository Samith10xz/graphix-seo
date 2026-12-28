<?php

namespace App\Modules\Keywords\Models;

use App\Modules\Projects\Models\Project;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Keyword extends Model
{
    protected $fillable = [
        'project_id', 'keyword', 'volume', 'volume_range', 'difficulty', 'cpc', 'intent', 'cluster',
        'target_url', 'page_category', 'source', 'track_rank',
        'status', 'stage', 'position', 'position_prev', 'ranking_url', 'ranked_on', 'rank_task_id', 'rank_task_at',
    ];

    /** How far a keyword has got in the SEO plan; each later step moves its keywords on. */
    public const STAGES = ['researched' => 'Researched', 'intent' => 'Intent', 'clustered' => 'Clustered', 'mapped' => 'Mapped', 'optimised' => 'Optimised'];

    protected function casts(): array
    {
        return ['track_rank' => 'boolean', 'cpc' => 'decimal:2', 'ranked_on' => 'date:Y-m-d', 'rank_task_at' => 'datetime'];
    }

    /** The keywords the plan works on: everything in the map except those marked Not targeting. */
    public function scopeTargeting($query)
    {
        return $query->where('status', 'targeting');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function usage(): HasMany
    {
        return $this->hasMany(KeywordPageUsage::class);
    }

    public function rankChecks(): HasMany
    {
        return $this->hasMany(RankCheck::class)->orderByDesc('checked_on');
    }
}
