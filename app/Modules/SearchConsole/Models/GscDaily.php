<?php

namespace App\Modules\SearchConsole\Models;

use Illuminate\Database\Eloquent\Model;

class GscDaily extends Model
{
    protected $table = 'gsc_daily';

    public $timestamps = false;

    protected $fillable = ['project_id', 'date', 'clicks', 'impressions', 'ctr', 'position'];

    protected function casts(): array
    {
        // date stays a plain 'Y-m-d' string so updateOrCreate matches existing rows
        return ['ctr' => 'float', 'position' => 'float'];
    }
}
