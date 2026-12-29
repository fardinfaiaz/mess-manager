<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class DutyRotationParticipant extends Model
{
    protected $fillable = [
        'duty_rotation_id',
        'membership_id',
        'position',
    ];

    protected $casts = [
        'position' => 'integer',
    ];

    public function rotation()
    {
        return $this->belongsTo(DutyRotation::class, 'duty_rotation_id');
    }

    public function membership()
    {
        return $this->belongsTo(Membership::class);
    }
}
