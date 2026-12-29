<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class Facility extends Model
{
    // Slot lengths the manager can choose (minutes => label)
    public const SLOT_LENGTHS = [
        30  => '30 minutes',
        60  => '1 hour',
        90  => '1 hour 30 minutes',
        120 => '2 hours',
    ];

    // How many days ahead a slot can be booked
    public const MAX_DAYS_AHEAD = 7;

    protected $fillable = [
        'mess_id', 'name', 'open_time', 'close_time',
        'slot_minutes', 'max_per_day', 'is_open',
    ];

    protected $attributes = ['is_open' => true];

    protected $casts = [
        'slot_minutes' => 'integer',
        'max_per_day'  => 'integer',
        'is_open'      => 'boolean',
    ];

    public function mess()
    {
        return $this->belongsTo(Mess::class);
    }

    public function bookings()
    {
        return $this->hasMany(SlotBooking::class);
    }

    // All slots of one day, e.g. 08:00-09:00, 09:00-10:00. A slot must end before closing time.
    public function slotsFor(CarbonInterface $date): Collection
    {
        $slots = collect();
        $start = $date->copy()->setTimeFromTimeString($this->open_time);
        $close = $date->copy()->setTimeFromTimeString($this->close_time);

        while (($end = $start->copy()->addMinutes($this->slot_minutes))->lte($close)) {
            $slots->push(['start' => $start, 'end' => $end]);
            $start = $end;
        }

        return $slots;
    }

    // The slots of one day together with the booking that holds each one (or null)
    public function scheduleFor(CarbonInterface $date): Collection
    {
        $bookings = $this->bookings()->booked()
            ->whereDate('starts_at', $date->toDateString())
            ->with('membership.user')
            ->get();

        return $this->slotsFor($date)->map(fn ($slot) => $slot + [
            'booking' => $bookings->first(fn ($b) => $b->starts_at->lt($slot['end']) && $b->ends_at->gt($slot['start'])),
        ]);
    }

    // Book a slot. Returns null on success, or the reason why it was refused.
    // The facility row is locked, so two members cannot take the same slot at the same moment.
    public function book(Membership $membership, CarbonInterface $start): ?string
    {
        return DB::transaction(function () use ($membership, $start) {
            $facility = self::whereKey($this->id)->lockForUpdate()->first();
            $slot = $facility->slotsFor($start)->first(fn ($s) => $s['start']->eq($start));

            if ($problem = $facility->bookingProblem($membership, $slot)) {
                return $problem;
            }

            $facility->bookings()->create([
                'membership_id' => $membership->id,
                'starts_at'     => $slot['start'],
                'ends_at'       => $slot['end'],
            ]);

            return null;
        });
    }

    // All booking rules in one place
    private function bookingProblem(Membership $membership, ?array $slot): ?string
    {
        return match (true) {
            ! $this->is_open => "{$this->name} is closed for booking right now.",
            $slot === null => 'Choose one of the listed time slots.',
            ! $slot['start']->isFuture() => 'This time slot has already started.',
            $slot['start']->gt(today()->addDays(self::MAX_DAYS_AHEAD)->endOfDay())
                => 'You can book at most ' . self::MAX_DAYS_AHEAD . ' days ahead.',
            $this->bookings()->booked()->overlapping($slot['start'], $slot['end'])->exists()
                => 'This time slot is already booked.',
            $this->bookedCount($membership, $slot['start']) >= $this->max_per_day
                => "You can book at most {$this->max_per_day} slot(s) per day here.",
            default => null,
        };
    }

    // How many slots a member holds here on one day
    private function bookedCount(Membership $membership, CarbonInterface $date): int
    {
        return $this->bookings()->booked()
            ->where('membership_id', $membership->id)
            ->whereDate('starts_at', $date->toDateString())
            ->count();
    }

    public function hoursLabel(): string
    {
        return substr($this->open_time, 0, 5) . ' to ' . substr($this->close_time, 0, 5);
    }
}
