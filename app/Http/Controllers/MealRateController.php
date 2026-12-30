<?php

namespace App\Http\Controllers;

use App\Models\BillingPeriod;
use App\Models\MealRateRecord;
use App\Models\Membership;
use Illuminate\Http\Request;

class MealRateController extends Controller
{
    public function index(Request $request)
    {
        $membership = Membership::where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->firstOrFail();

        BillingPeriod::currentFor($membership->mess_id);

        $periods = BillingPeriod::where('mess_id', $membership->mess_id)
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->get();

        if ($request->has('period_id')) {
            $rawPeriodId = $request->query('period_id');

            if ($rawPeriodId === null || $rawPeriodId === '') {
                $period = $periods->first();
            } else {
                if (! is_string($rawPeriodId) && ! is_int($rawPeriodId)) {
                    abort(404);
                }

                $periodIdStr = trim((string) $rawPeriodId);
                if ($periodIdStr === '' || ! ctype_digit($periodIdStr) || (int) $periodIdStr < 1) {
                    abort(404);
                }

                $period = BillingPeriod::findOrFail((int) $periodIdStr);
            }
        } else {
            $period = $periods->first();
        }

        if ($period->mess_id !== $membership->mess_id) {
            abort(403);
        }

        $bazarTotal = $period->totalBazarExpense();
        $mealUnits = $period->totalMealUnits();
        $rate = $mealUnits > 0 ? round($bazarTotal / $mealUnits, 2) : 0.0;

        $records = $period->mealRateRecords()
            ->orderByDesc('date')
            ->get();

        return view('meal_rate.index', [
            'membership' => $membership,
            'periods' => $periods,
            'period' => $period,
            'bazarTotal' => $bazarTotal,
            'mealUnits' => $mealUnits,
            'rate' => $rate,
            'records' => $records,
        ]);
    }

    public function recalculate(Request $request)
    {
        $membership = Membership::where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->firstOrFail();

        $validated = $request->validate([
            'billing_period_id' => 'required|integer|exists:billing_periods,id',
        ]);

        $period = BillingPeriod::findOrFail($validated['billing_period_id']);

        if ($period->mess_id !== $membership->mess_id) {
            abort(403);
        }

        if ($period->isClosed()) {
            return back()->with('error', 'Closed billing periods are read-only.');
        }

        $record = MealRateRecord::recalculateFor($period);

        return redirect()->route('meal-rate.index', ['period_id' => $period->id])
            ->with('success', 'Meal rate snapshot saved: ' . number_format((float) $record->rate, 2) . ' BDT per meal.');
    }
}
