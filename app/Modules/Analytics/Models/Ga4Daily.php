<?php

namespace App\Modules\Analytics\Models;

use Illuminate\Database\Eloquent\Model;

class Ga4Daily extends Model
{
    protected $table = 'ga4_daily';

    public $timestamps = false;

    protected $fillable = ['project_id', 'date', 'sessions', 'users', 'key_events', 'revenue', 'organic_sessions', 'organic_key_events'];

    protected function casts(): array
    {
        return ['revenue' => 'float'];
    }
}
