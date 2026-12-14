<?php

namespace App\Modules\SearchConsole\Models;

use Illuminate\Database\Eloquent\Model;

/** One search term + page over the last synced 28 days. */
class GscQuery extends Model
{
    protected $table = 'gsc_queries';

    public $timestamps = false;

    protected $fillable = ['project_id', 'query', 'page', 'clicks', 'impressions', 'ctr', 'position'];

    protected function casts(): array
    {
        return ['ctr' => 'float', 'position' => 'float'];
    }
}
