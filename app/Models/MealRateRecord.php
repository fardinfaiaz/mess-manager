<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class MealRateRecord extends Model
{
    protected $fillable = [
        'billing_period_id',
        'date',
        'bazar_total',
        'meal_units',
        'rate',
    ];

    protected $casts = [
        'date' => 'date',
        'bazar_total' => 'decimal:2',
        'meal_units' => 'integer',
        'rate' => 'decimal:2',
    ];

    public function billingPeriod()
    {
        return $this->belongsTo(BillingPeriod::class);
    }

    public function recalculate(): self
    {
        return self::recalculateFor($this->billingPeriod);
    }

    public static function recalculateFor(BillingPeriod $period): self
    {
        $start = Carbon::create((int) $period->year, (int) $period->month, 1)->startOfDay();
        $monthEnd = $start->copy()->endOfMonth()->startOfDay();
        $today = now()->startOfDay();

        if ($today->lt($start)) {
            $snapshotDate = $start;
        } elseif ($today->gt($monthEnd)) {
            $snapshotDate = $monthEnd;
        } else {
            $snapshotDate = $today;
        }

        $dateStr = $snapshotDate->toDateString();
        $bazarTotal = $period->totalBazarExpense();
        $mealUnits = $period->totalMealUnits();
        $rate = $mealUnits > 0 ? round($bazarTotal / $mealUnits, 2) : 0.0;

        $record = self::where('billing_period_id', $period->id)
            ->whereDate('date', $dateStr)
            ->first() ?? new self([
                'billing_period_id' => $period->id,
                'date' => $dateStr,
            ]);

        $record->fill([
            'bazar_total' => $bazarTotal,
            'meal_units' => $mealUnits,
            'rate' => $rate,
        ])->save();

        return $record;
    }
}
