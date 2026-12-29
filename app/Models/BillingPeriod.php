<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class BillingPeriod extends Model
{
    protected $fillable = [
        'mess_id',
        'month',
        'year',
        'status',
        'closed_at',
    ];

    protected $casts = [
        'closed_at' => 'datetime',
    ];

    public function mess()
    {
        return $this->belongsTo(Mess::class);
    }

    public function expenses()
    {
        return $this->hasMany(Expense::class);
    }

    public function mealRateRecords()
    {
        return $this->hasMany(MealRateRecord::class);
    }

    public static function currentFor(int $messId): self
    {
        return self::firstOrCreate(
            ['mess_id' => $messId, 'month' => now()->month, 'year' => now()->year],
            ['status' => 'open'],
        );
    }

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }

    public function label(): string
    {
        return Carbon::create((int) $this->year, (int) $this->month, 1)->format('F Y');
    }

    // Only approved BAZAR expenses feed the meal rate (F2 -> F7)
    public function totalBazarExpense(): float
    {
        return round((float) $this->expenses()
            ->where('status', 'approved')
            ->where('category', 'BAZAR')
            ->sum('amount'), 2);
    }

    // Chargeable units = resident default-ON meals - OFF toggles + guest meals
    public function totalMealUnits(): int
    {
        $start = Carbon::create((int) $this->year, (int) $this->month, 1)->startOfDay();
        $monthEnd = $start->copy()->endOfMonth()->startOfDay();
        $end = ($this->isClosed() || now()->startOfDay()->gt($monthEnd))
            ? $monthEnd
            : now()->startOfDay();

        if ($end->lt($start)) {
            return 0;
        }

        $members = Membership::where('mess_id', $this->mess_id)
            ->where(function ($q) {
                $q->where('status', 'active')
                    ->orWhereNotNull('left_at');
            })
            ->get();

        $totalUnits = 0;
        $slotsPerDay = count(MealEntry::SLOTS);

        foreach ($members as $member) {
            $joined = ($member->joined_at ?? $member->created_at)?->copy()->startOfDay() ?? $start;
            $from = $joined->gt($start) ? $joined : $start;
            $to = ($member->left_at && $member->left_at->copy()->startOfDay()->lt($end))
                ? $member->left_at->copy()->startOfDay()
                : $end;

            if ($from->lte($to)) {
                $days = (int) $from->diffInDays($to, true) + 1;
                $offCount = MealEntry::where('membership_id', $member->id)
                    ->where('is_on', false)
                    ->whereDate('date', '>=', $from->toDateString())
                    ->whereDate('date', '<=', $to->toDateString())
                    ->count();

                $totalUnits += max(0, ($days * $slotsPerDay) - $offCount);
            }

            $totalUnits += (int) GuestMeal::where('membership_id', $member->id)
                ->whereDate('date', '>=', $start->toDateString())
                ->whereDate('date', '<=', $end->toDateString())
                ->sum('count');
        }

        return $totalUnits;
    }
}
