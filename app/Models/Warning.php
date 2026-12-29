<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Warning extends Model
{
    // A resident with this many strikes has reached the limit
    public const STRIKE_LIMIT = 3;

    protected $fillable = ['membership_id', 'issued_by', 'reason', 'date', 'counted_in_strike'];

    protected $casts = [
        'date'              => 'date',
        'counted_in_strike' => 'boolean',
    ];

    public function membership()
    {
        return $this->belongsTo(Membership::class);
    }

    public function issuer()
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    // Only the warnings that count as a strike
    public function scopeStrikes(Builder $query): Builder
    {
        return $query->where('counted_in_strike', true);
    }

    // Manager removes the strike or counts it again. The warning itself stays in the history.
    public function toggleStrike(): void
    {
        $this->update(['counted_in_strike' => ! $this->counted_in_strike]);
    }
}
