<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RiverObservation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['observed_at' => 'datetime', 'level_cm' => 'float', 'flow_cms' => 'float'];
    }
}
