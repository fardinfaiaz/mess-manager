<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SlotBooking extends Model
{
    protected $fillable = ['facility_id', 'membership_id', 'starts_at', 'ends_at', 'status'];

    protected $attributes = ['status' => 'booked'];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at'   => 'datetime',
    ];

    public function facility()
    {
        return $this->belongsTo(Facility::class);
    }

    public function membership()
    {
        return $this->belongsTo(Membership::class);
    }

    // Bookings that really hold a slot. Someone who left the mess no longer blocks one.
    public function scopeBooked(Builder $query): Builder
    {
        return $query->where('status', 'booked')
            ->whereHas('membership', fn ($q) => $q->where('status', 'active'));
    }

    // Two times overlap when each one starts before the other ends
    public function scopeOverlapping(Builder $query, CarbonInterface $start, CarbonInterface $end): Builder
    {
        return $query->where('starts_at', '<', $end)->where('ends_at', '>', $start);
    }

    public function canBeCancelled(): bool
    {
        return $this->status === 'booked' && $this->starts_at->isFuture();
    }

    // Returns false when the slot has started or was already cancelled
    public function cancel(): bool
    {
        return $this->canBeCancelled() && $this->update(['status' => 'cancelled']);
    }
}
