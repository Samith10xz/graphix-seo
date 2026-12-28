<?php

namespace App\Modules\Analytics\Models;

use Illuminate\Database\Eloquent\Model;

class Ga4Page extends Model
{
    protected $table = 'ga4_pages';

    public $timestamps = false;

    protected $fillable = ['project_id', 'page', 'sessions', 'engaged_sessions', 'key_events', 'revenue'];

    protected function casts(): array
    {
        return ['revenue' => 'float'];
    }
}
