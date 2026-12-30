<?php

namespace App\Http\Controllers;

use App\Models\BillingPeriod;
use App\Models\GuestMeal;
use App\Models\MealEntry;
use App\Models\Membership;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MealController extends Controller
{
    public function index(Request $request)
    {
        $membership = Membership::where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->firstOrFail();

        $rawDate = $request->query('date');
        if ($rawDate === null || (is_string($rawDate) && trim($rawDate) === '')) {
            $parsedDate = now()->startOfDay();
        } else {
            $parsedDate = $this->parseStrictDate($rawDate);
            if (! $parsedDate) {
                return redirect()->route('meals.index')
                    ->with('error', "Invalid date provided. Showing today's meals.");
            }
        }

        $selectedDate = $parsedDate->toDateString();
        $isPastDate = $parsedDate->lt(now()->startOfDay());

        $myEntries = MealEntry::where('membership_id', $membership->id)
            ->whereDate('date', $selectedDate)
            ->get()
            ->keyBy('slot');

        $myGuestMeals = GuestMeal::where('membership_id', $membership->id)
            ->whereDate('date', $selectedDate)
            ->latest()
            ->get();

        // Daily mess-wide meal counts (active members default to ON unless turned OFF)
        $activeMemberIds = Membership::where('mess_id', $membership->mess_id)
            ->where('status', 'active')
            ->pluck('id');

        $totalActiveMembers = $activeMemberIds->count();

        $offCounts = MealEntry::whereIn('membership_id', $activeMemberIds)
            ->whereDate('date', $selectedDate)
            ->where('is_on', false)
            ->selectRaw('slot, count(*) as total')
            ->groupBy('slot')
            ->pluck('total', 'slot');

        $guestCounts = GuestMeal::whereIn('membership_id', $activeMemberIds)
            ->whereDate('date', $selectedDate)
            ->selectRaw('slot, sum(count) as total')
            ->groupBy('slot')
            ->pluck('total', 'slot');

        $slotSummary = [];
        foreach (MealEntry::SLOTS as $slot) {
            $residentsOn = $totalActiveMembers - ($offCounts[$slot] ?? 0);
            $guests = (int) ($guestCounts[$slot] ?? 0);
            $slotSummary[$slot] = [
                'residents_on' => $residentsOn,
                'guests' => $guests,
                'total' => $residentsOn + $guests,
            ];
        }

        return view('meals.index', [
            'membership' => $membership,
            'selectedDate' => $selectedDate,
            'isPastDate' => $isPastDate,
            'slots' => MealEntry::SLOTS,
            'myEntries' => $myEntries,
            'myGuestMeals' => $myGuestMeals,
            'slotSummary' => $slotSummary,
        ]);
    }

    public function toggle(Request $request)
    {
        $membership = Membership::where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->firstOrFail();

        $validated = $request->validate([
            'date' => 'required|date_format:Y-m-d',
            'slot' => 'required|in:' . implode(',', MealEntry::SLOTS),
        ]);

        $date = $this->parseStrictDate($validated['date']);
        if (! $date) {
            return back()->with('error', 'Enter a valid date in YYYY-MM-DD format.');
        }

        if ($date->lt(now()->startOfDay())) {
            return back()->with('error', 'Past meals are locked and cannot be changed.');
        }

        $dateStr = $date->toDateString();

        try {
            $error = DB::transaction(function () use ($membership, $date, $dateStr, $validated) {
                $freshActor = Membership::whereKey($membership->id)->lockForUpdate()->first();
                if (! $freshActor || $freshActor->status !== 'active') {
                    abort(403, 'An active mess membership is required.');
                }

                if ($this->isDateInClosedPeriod((int) $freshActor->mess_id, $date, true)) {
                    return 'This billing period is closed.';
                }

                $entry = MealEntry::where('membership_id', $freshActor->id)
                    ->whereDate('date', $dateStr)
                    ->where('slot', $validated['slot'])
                    ->lockForUpdate()
                    ->first();

                if ($entry) {
                    if ($entry->isLocked()) {
                        return 'This meal is locked and cannot be changed.';
                    }
                    $entry->toggle();
                } else {
                    // Meals are ON by default, so the first toggle turns it OFF
                    MealEntry::create([
                        'membership_id' => $freshActor->id,
                        'date' => $dateStr,
                        'slot' => $validated['slot'],
                        'is_on' => false,
                    ]);
                }

                return null;
            });
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                return redirect()->route('meals.index', ['date' => $dateStr])
                    ->with('error', 'Meal status was updated concurrently. Please try again.');
            }

            throw $e;
        }

        if ($error !== null) {
            return back()->with('error', $error);
        }

        return redirect()->route('meals.index', ['date' => $dateStr])
            ->with('success', ucfirst($validated['slot']) . ' meal status updated.');
    }

    public function storeGuest(Request $request)
    {
        $membership = Membership::where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->firstOrFail();

        $validated = $request->validate([
            'date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'slot' => 'required|in:' . implode(',', MealEntry::SLOTS),
            'count' => 'required|integer|min:1|max:20',
        ]);

        $date = $this->parseStrictDate($validated['date']);
        if (! $date) {
            return back()->with('error', 'Enter a valid date in YYYY-MM-DD format.');
        }

        $dateStr = $date->toDateString();

        $error = DB::transaction(function () use ($membership, $date, $dateStr, $validated) {
            $freshActor = Membership::whereKey($membership->id)->lockForUpdate()->first();
            if (! $freshActor || $freshActor->status !== 'active') {
                abort(403, 'An active mess membership is required.');
            }

            if ($this->isDateInClosedPeriod((int) $freshActor->mess_id, $date, true)) {
                return 'This billing period is closed.';
            }

            GuestMeal::create([
                'membership_id' => $freshActor->id,
                'date' => $dateStr,
                'slot' => $validated['slot'],
                'count' => $validated['count'],
            ]);

            return null;
        });

        if ($error !== null) {
            return back()->with('error', $error);
        }

        return redirect()->route('meals.index', ['date' => $dateStr])
            ->with('success', 'Guest meal booked successfully.');
    }

    public function cancelGuest(Request $request, GuestMeal $guestMeal)
    {
        $membership = Membership::where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->firstOrFail();

        $result = DB::transaction(function () use ($membership, $guestMeal) {
            $freshActor = Membership::whereKey($membership->id)->lockForUpdate()->first();
            if (! $freshActor || $freshActor->status !== 'active') {
                abort(403, 'An active mess membership is required.');
            }

            $locked = GuestMeal::whereKey($guestMeal->id)->lockForUpdate()->first();
            if (! $locked) {
                return ['error' => 'This guest meal was already canceled.', 'date' => null];
            }

            if ((int) $locked->membership_id !== (int) $freshActor->id) {
                abort(403);
            }

            if ($locked->isLocked()) {
                return ['error' => 'Past guest meals cannot be canceled.', 'date' => null];
            }

            if ($this->isDateInClosedPeriod((int) $freshActor->mess_id, $locked->date->copy()->startOfDay(), true)) {
                return ['error' => 'This billing period is closed.', 'date' => null];
            }

            $date = $locked->date->toDateString();
            $locked->cancel();

            return ['error' => null, 'date' => $date];
        });

        if ($result['error'] !== null) {
            return back()->with('error', $result['error']);
        }

        return redirect()->route('meals.index', ['date' => $result['date']])
            ->with('success', 'Guest meal canceled.');
    }

    private function parseStrictDate(mixed $raw): ?Carbon
    {
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        try {
            $parsed = Carbon::createFromFormat('!Y-m-d', $trimmed);
        } catch (\Throwable) {
            return null;
        }

        if (! $parsed || $parsed->toDateString() !== $trimmed) {
            return null;
        }

        return $parsed;
    }

    private function isDateInClosedPeriod(int $messId, Carbon $date, bool $lock = false): bool
    {
        $query = BillingPeriod::where('mess_id', $messId)
            ->where('month', $date->month)
            ->where('year', $date->year);

        if ($lock) {
            $query->lockForUpdate();
        }

        $period = $query->first();

        return $period !== null && $period->isClosed();
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        $detail = strtolower((string) ($e->errorInfo[2] ?? $e->getMessage()));

        if ($sqlState === '23505') {
            return true;
        }

        if ($driverCode === 1062) {
            return true;
        }

        if ($driverCode === 19 && str_contains($detail, 'unique constraint failed')) {
            return true;
        }

        return false;
    }
}