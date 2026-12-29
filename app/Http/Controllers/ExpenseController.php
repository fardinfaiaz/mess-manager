<?php

namespace App\Http\Controllers;

use App\Models\BillingPeriod;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\Membership;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ExpenseController extends Controller
{
    private const MIN_AMOUNT_CENTS = 100;        // 1.00 BDT
    private const MAX_AMOUNT_CENTS = 9999999999; // 99999999.99 BDT (decimal(10, 2))

    public function index(Request $request)
    {
        $membership = Membership::where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->firstOrFail();

        $periods = BillingPeriod::where('mess_id', $membership->mess_id)
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->get();

        $period = null;

        if ($request->has('period_id')) {
            $rawPeriodId = $request->query('period_id');

            if ($rawPeriodId !== null && $rawPeriodId !== '') {
                if (! is_string($rawPeriodId) && ! is_int($rawPeriodId)) {
                    abort(404);
                }

                $periodIdStr = trim((string) $rawPeriodId);
                if ($periodIdStr === '' || ! ctype_digit($periodIdStr)) {
                    abort(404);
                }

                $requested = BillingPeriod::find((int) $periodIdStr);
                if (! $requested) {
                    abort(404);
                }

                if ((int) $requested->mess_id !== (int) $membership->mess_id) {
                    abort(403);
                }

                $period = $requested;
            }
        }

        if ($period === null && ! $request->filled('period_id')) {
            $period = $periods->first(
                fn (BillingPeriod $p) => (int) $p->year === now()->year && (int) $p->month === now()->month
            );
        }

        if ($period !== null) {
            $expenses = Expense::with('membership.user')
                ->where('billing_period_id', $period->id)
                ->latest('date')
                ->get();

            $approvedBazarTotal = $expenses
                ->where('status', 'approved')
                ->where('category', 'BAZAR')
                ->sum('amount');

            $approvedUtilityTotal = $expenses
                ->where('status', 'approved')
                ->where('category', '!=', 'BAZAR')
                ->sum('amount');
        } else {
            $expenses = collect();
            $approvedBazarTotal = 0;
            $approvedUtilityTotal = 0;
        }

        $reimbursedExpenseIds = [];
        if ($expenses->isNotEmpty() && Schema::hasTable('ledger_entries')) {
            $reimbursedExpenseIds = LedgerEntry::where('mess_id', $membership->mess_id)
                ->where('reference_type', 'expense_reimbursement')
                ->where('type', LedgerEntry::TYPE_REIMBURSEMENT)
                ->whereIn('reference_id', $expenses->pluck('id')->all())
                ->pluck('reference_id')
                ->map('intval')
                ->all();
        }

        return view('expenses.index', [
            'membership' => $membership,
            'periods' => $periods,
            'period' => $period,
            'expenses' => $expenses,
            'categories' => Expense::CATEGORIES,
            'approvedBazarTotal' => $approvedBazarTotal,
            'approvedUtilityTotal' => $approvedUtilityTotal,
            'reimbursedExpenseIds' => $reimbursedExpenseIds,
        ]);
    }

    public function store(Request $request)
    {
        $membership = Membership::where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->firstOrFail();

        $validated = $request->validate([
            'category' => 'required|in:' . implode(',', Expense::CATEGORIES),
            'amount' => ['required', 'string', 'max:20'],
            'date' => 'required|date_format:Y-m-d',
            'note' => 'nullable|string|max:500',
            'receipt_url' => 'nullable|url|max:255',
            'paid_out_of_pocket' => 'nullable|boolean',
        ]);

        $date = $this->parseStrictDate($validated['date']);
        if (! $date) {
            throw ValidationException::withMessages([
                'date' => 'Enter a valid date in YYYY-MM-DD format.',
            ]);
        }

        $amountCents = $this->parseAmountCents($validated['amount']);
        $formattedAmount = sprintf('%d.%02d', intdiv($amountCents, 100), $amountCents % 100);
        $paidOutOfPocket = $request->boolean('paid_out_of_pocket');

        $period = DB::transaction(function () use ($membership, $date, $validated, $formattedAmount, $paidOutOfPocket) {
            $freshActor = Membership::whereKey($membership->id)->lockForUpdate()->first();
            if (! $freshActor || $freshActor->status !== 'active') {
                abort(403, 'An active mess membership is required.');
            }

            $period = BillingPeriod::where('mess_id', $freshActor->mess_id)
                ->where('month', $date->month)
                ->where('year', $date->year)
                ->lockForUpdate()
                ->first();

            if (! $period) {
                throw ValidationException::withMessages([
                    'date' => "No billing period exists for {$date->format('F Y')}.",
                ]);
            }

            if ($period->isClosed()) {
                throw ValidationException::withMessages([
                    'date' => "Billing period {$period->label()} is closed. Expenses cannot be submitted for a closed period.",
                ]);
            }

            Expense::create([
                'billing_period_id' => $period->id,
                'membership_id' => $freshActor->id,
                'category' => $validated['category'],
                'amount' => $formattedAmount,
                'date' => $date->toDateString(),
                'note' => $validated['note'] ?? null,
                'receipt_url' => $validated['receipt_url'] ?? null,
                'paid_out_of_pocket' => $paidOutOfPocket,
                'status' => 'pending',
            ]);

            return $period;
        });

        return redirect()->route('expenses.index', ['period_id' => $period->id])
            ->with('success', 'Expense request submitted for manager review.');
    }

    public function approve(Request $request, Expense $expense)
    {
        $membership = Membership::where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->firstOrFail();

        $error = DB::transaction(function () use ($membership, $expense) {
            // Match ExpenseAllocation::confirm() lock order: Membership -> Expense -> BillingPeriod.
            $freshActor = Membership::whereKey($membership->id)->lockForUpdate()->first();
            if (! $freshActor || $freshActor->status !== 'active' || ! $freshActor->isManager()) {
                abort(403, 'Only the mess manager can approve expenses.');
            }

            $lockedExpense = Expense::whereKey($expense->id)->lockForUpdate()->first();
            if (! $lockedExpense) {
                abort(404);
            }

            $lockedPeriod = BillingPeriod::whereKey($lockedExpense->billing_period_id)
                ->lockForUpdate()
                ->first();

            if (! $lockedPeriod || (int) $lockedPeriod->mess_id !== (int) $freshActor->mess_id) {
                abort(403);
            }

            if ($lockedPeriod->isClosed()) {
                return 'This billing period is closed.';
            }

            if ($lockedExpense->status !== 'pending') {
                return 'Only pending expenses can be approved.';
            }

            $lockedExpense->approve();

            return null;
        });

        if ($error !== null) {
            return back()->with('error', $error);
        }

        return back()->with('success', 'Expense approved.');
    }

    public function reject(Request $request, Expense $expense)
    {
        $membership = Membership::where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->firstOrFail();

        $validated = $request->validate([
            'rejection_reason' => 'required|string|max:255',
        ]);

        $error = DB::transaction(function () use ($membership, $expense, $validated) {
            // Match ExpenseAllocation::confirm() lock order: Membership -> Expense -> BillingPeriod.
            $freshActor = Membership::whereKey($membership->id)->lockForUpdate()->first();
            if (! $freshActor || $freshActor->status !== 'active' || ! $freshActor->isManager()) {
                abort(403, 'Only the mess manager can reject expenses.');
            }

            $lockedExpense = Expense::whereKey($expense->id)->lockForUpdate()->first();
            if (! $lockedExpense) {
                abort(404);
            }

            $lockedPeriod = BillingPeriod::whereKey($lockedExpense->billing_period_id)
                ->lockForUpdate()
                ->first();

            if (! $lockedPeriod || (int) $lockedPeriod->mess_id !== (int) $freshActor->mess_id) {
                abort(403);
            }

            if ($lockedPeriod->isClosed()) {
                return 'This billing period is closed.';
            }

            if ($lockedExpense->status !== 'pending') {
                return 'Only pending expenses can be rejected.';
            }

            $lockedExpense->reject($validated['rejection_reason']);

            return null;
        });

        if ($error !== null) {
            return back()->with('error', $error);
        }

        return back()->with('success', 'Expense rejected.');
    }

    public function reimburse(Request $request, Expense $expense)
    {
        $membership = Membership::where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->firstOrFail();

        $result = LedgerEntry::recordExpenseReimbursement($membership, (int) $expense->id);

        if ($result['error'] !== null) {
            if (in_array($result['status'], [403, 404], true)) {
                abort($result['status'], $result['error']);
            }

            return back()->with('error', $result['error']);
        }

        $entry = $result['entry'];

        return back()->with(
            'success',
            "Recorded reimbursement credit of {$entry->amount} BDT for expense #{$expense->id} ({$entry->billingPeriod->label()})."
        );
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

    private function parseAmountCents(mixed $raw): int
    {
        if (! is_string($raw)) {
            throw ValidationException::withMessages([
                'amount' => 'Amount must be a valid non-negative number with at most 2 decimal places.',
            ]);
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || ! preg_match('/^\d+(?:\.(\d{1,2}))?$/', $trimmed)) {
            throw ValidationException::withMessages([
                'amount' => 'Amount must be a valid non-negative number with at most 2 decimal places.',
            ]);
        }

        $parts = explode('.', $trimmed, 2);
        $whole = ltrim($parts[0], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = str_pad($parts[1] ?? '', 2, '0', STR_PAD_RIGHT);

        if (strlen($whole) > 8) {
            throw ValidationException::withMessages([
                'amount' => 'Amount exceeds the maximum supported value of 99999999.99 BDT.',
            ]);
        }

        $cents = ((int) $whole * 100) + (int) $fraction;

        if ($cents > self::MAX_AMOUNT_CENTS) {
            throw ValidationException::withMessages([
                'amount' => 'Amount exceeds the maximum supported value of 99999999.99 BDT.',
            ]);
        }

        if ($cents < self::MIN_AMOUNT_CENTS) {
            throw ValidationException::withMessages([
                'amount' => 'Amount must be at least 1.00 BDT.',
            ]);
        }

        return $cents;
    }
}