<?php

namespace App\Modules\Crawler\Models;

use App\Modules\Crawler\Services\Fetcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Link extends Model
{
    public $timestamps = false;

    protected $fillable = ['crawl_id', 'from_hash', 'to_url', 'to_hash', 'anchor', 'internal', 'nofollow', 'status_code'];

    /** Links proven broken: same rule as Fetcher::isBroken() (unreachable, 404, 500…, not 403 or 429). */
    public function scopeBroken(Builder $query): void
    {
        $query->where(fn ($q) => $q->where('status_code', 0)->orWhere(fn ($q) => $q->where('status_code', '>=', 400)
            ->whereNotIn('status_code', Fetcher::UNVERIFIED_STATUSES)));
    }

    protected function casts(): array
    {
        return ['internal' => 'boolean', 'nofollow' => 'boolean'];
    }
}
