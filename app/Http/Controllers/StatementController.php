<?php

namespace App\Http\Controllers;

use App\Models\BillingPeriod;
use App\Models\GuestMeal;
use App\Models\LedgerEntry;
use App\Models\MealEntry;
use App\Models\Membership;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class StatementController extends Controller
{
    public function index(Request $request)
    {
        $membership = $this->requireActiveMembership($request);
        $messId = (int) $membership->mess_id;
        $isManager = $membership->isManager();

        $periods = BillingPeriod::where('mess_id', $messId)->orderByDesc('year')->orderByDesc('month')->get();
        if ($periods->isEmpty()) {
            BillingPeriod::currentFor($messId);
            $periods = BillingPeriod::where('mess_id', $messId)->orderByDesc('year')->orderByDesc('month')->get();
        }

        $requestedPeriodId = $request->integer('billing_period_id') ?: null;
        $selectedPeriod = $requestedPeriodId !== null ? $periods->firstWhere('id', $requestedPeriodId) : null;
        if (! $selectedPeriod) {
            $selectedPeriod = $periods->first(fn (BillingPeriod $p) => (int) $p->year === now()->year && (int) $p->month === now()->month) ?? $periods->first();
        }

        $start = Carbon::create((int) $selectedPeriod->year, (int) $selectedPeriod->month, 1)->startOfDay();
        $monthEnd = $start->copy()->endOfMonth()->startOfDay();
        $end = ($selectedPeriod->isClosed() || now()->startOfDay()->gt($monthEnd)) ? $monthEnd : now()->startOfDay();

        $periodEntries = LedgerEntry::query()->forMess($messId)->forBillingPeriod((int) $selectedPeriod->id)->with(['recordedBy.user'])->chronological()->get();
        $ledgerByMember = [];
        $postedViolationIds = [];
        foreach ($periodEntries as $entry) {
            $mId = (int) $entry->membership_id;
            $cents = $entry->amountCents();
            $ledgerByMember[$mId] ??= ['deposit_cents' => 0, 'deduction_cents' => 0, 'payment_cents' => 0, 'posted_fine_cents' => 0, 'fine_reversal_cents' => 0, 'reimbursement_cents' => 0, 'entries' => []];
            $ledgerByMember[$mId]['entries'][] = $entry;
            if ($entry->type === LedgerEntry::TYPE_DEPOSIT) { $ledgerByMember[$mId]['deposit_cents'] += $cents; }
            elseif ($entry->type === LedgerEntry::TYPE_DEDUCTION) { $ledgerByMember[$mId]['deduction_cents'] += $cents; }
            elseif ($entry->type === LedgerEntry::TYPE_PAYMENT) { $ledgerByMember[$mId]['payment_cents'] += $cents; }
            elseif ($entry->type === LedgerEntry::TYPE_FINE_REVERSAL) { $ledgerByMember[$mId]['fine_reversal_cents'] += $cents; }
            elseif ($entry->type === LedgerEntry::TYPE_REIMBURSEMENT) { $ledgerByMember[$mId]['reimbursement_cents'] += $cents; }
            elseif ($entry->type === LedgerEntry::TYPE_FINE) {
                $ledgerByMember[$mId]['posted_fine_cents'] += $cents;
                if ($entry->reference_type === 'violation' && $entry->reference_id !== null) {
                    $postedViolationIds[(int) $entry->reference_id] = true;
                }
            }
        }

        $cumulativeDeposits = [];
        foreach (LedgerEntry::query()->forMess($messId)->depositFund()->get(['membership_id', 'type', 'amount']) as $dEntry) {
            $mId = (int) $dEntry->membership_id;
            $cents = LedgerEntry::toCents($dEntry->amount);
            $cumulativeDeposits[$mId] = ($cumulativeDeposits[$mId] ?? 0) + ($dEntry->type === LedgerEntry::TYPE_DEPOSIT ? $cents : -$cents);
        }

        $hasExpenseSharesTable = Schema::hasTable('expense_shares');
        $hasViolationsTable = Schema::hasTable('violations');

        $mealMemberIds = Membership::where('mess_id', $messId)->where(fn ($q) => $q->where('status', 'active')->orWhereNotNull('left_at'))->pluck('id')->map('intval')->all();
        $allMessMemberIds = Membership::where('mess_id', $messId)->pluck('id')->map('intval')->all();

        $sharesByMember = [];
        $pendingSharesCount = 0;
        if ($hasExpenseSharesTable && $allMessMemberIds !== []) {
            $shareRows = DB::table('expense_shares')->where('billing_period_id', $selectedPeriod->id)->whereIn('membership_id', $allMessMemberIds)->orderBy('id')->get(['id', 'expense_id', 'membership_id', 'amount', 'posted']);
            foreach ($shareRows as $row) {
                $mId = (int) $row->membership_id;
                $cents = LedgerEntry::toCents($row->amount);
                $sharesByMember[$mId] ??= ['total_cents' => 0, 'rows' => []];
                $sharesByMember[$mId]['total_cents'] += $cents;
                $sharesByMember[$mId]['rows'][] = ['expense_id' => (int) $row->expense_id, 'amount' => LedgerEntry::fromCents($cents), 'posted' => (bool) $row->posted];
                if (! $row->posted) { $pendingSharesCount++; }
            }
        }

        $pendingFinesByMember = [];
        $pendingFinesCount = 0;
        if ($hasViolationsTable) {
            $fineRows = DB::table('violations')->where('mess_id', $messId)->where('status', 'fine_applied')->where('fine_posted', false)->whereDate('date', '>=', $start->toDateString())->whereDate('date', '<=', $monthEnd->toDateString())->orderBy('id')->get(['id', 'membership_id', 'date', 'note', 'fine_amount']);
            foreach ($fineRows as $fine) {
                if (isset($postedViolationIds[(int) $fine->id])) { continue; }
                $cents = LedgerEntry::toCents($fine->fine_amount);
                if ($cents <= 0) { continue; }
                $mId = (int) $fine->membership_id;
                $pendingFinesByMember[$mId] ??= ['total_cents' => 0, 'rows' => []];
                $pendingFinesByMember[$mId]['total_cents'] += $cents;
                $pendingFinesByMember[$mId]['rows'][] = ['id' => (int) $fine->id, 'date' => Carbon::parse($fine->date)->format('d M Y'), 'note' => $fine->note, 'amount' => LedgerEntry::fromCents($cents)];
                $pendingFinesCount++;
            }
        }

        $displayMemberIds = collect($mealMemberIds)->merge(array_keys($ledgerByMember))->merge(array_keys($sharesByMember))->merge(array_keys($pendingFinesByMember))->unique()->sort()->values()->all();
        $members = $displayMemberIds !== [] ? Membership::where('mess_id', $messId)->whereIn('id', $displayMemberIds)->with(['user', 'room'])->orderBy('id')->get() : collect();

        $mealMemberLookup = array_flip($mealMemberIds);
        $slotsPerDay = count(MealEntry::SLOTS);
        $mealBreakdown = [];
        $totalMealUnits = 0;

        foreach ($members as $m) {
            $mId = (int) $m->id;
            $residentMeals = 0;
            $offCount = 0;
            $guestMeals = 0;
            if (isset($mealMemberLookup[$mId]) && $end->gte($start)) {
                $joined = ($m->joined_at ?? $m->created_at)?->copy()->startOfDay() ?? $start;
                $from = $joined->gt($start) ? $joined : $start;
                $to = ($m->left_at && $m->left_at->copy()->startOfDay()->lt($end)) ? $m->left_at->copy()->startOfDay() : $end;
                if ($from->lte($to)) {
                    $days = (int) $from->diffInDays($to, true) + 1;
                    $offCount = MealEntry::where('membership_id', $mId)->where('is_on', false)->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())->count();
                    $residentMeals = max(0, ($days * $slotsPerDay) - $offCount);
                }
                $guestMeals = (int) GuestMeal::where('membership_id', $mId)->whereDate('date', '>=', $start->toDateString())->whereDate('date', '<=', $end->toDateString())->sum('count');
            }
            $units = $residentMeals + $guestMeals;
            $totalMealUnits += $units;
            $mealBreakdown[$mId] = ['resident_meals' => $residentMeals, 'off_count' => $offCount, 'guest_meals' => $guestMeals, 'total_units' => $units];
        }

        $bazarTotal = $selectedPeriod->totalBazarExpense();
        $mealRate = $totalMealUnits > 0 ? round($bazarTotal / $totalMealUnits, 2) : 0.0;
        $mealRateCents = LedgerEntry::toCents(number_format(max(0.0, $mealRate), 2, '.', ''));

        $statements = [];
        $messTotals = ['meal_charge_cents' => 0, 'allocated_cents' => 0, 'fine_cents' => 0, 'charges_cents' => 0, 'net_deposit_cents' => 0, 'payment_cents' => 0, 'fine_reversal_cents' => 0, 'reimbursement_cents' => 0, 'credits_cents' => 0, 'net_balance_cents' => 0];

        foreach ($members as $m) {
            $mId = (int) $m->id;
            $mb = $mealBreakdown[$mId];
            $lb = $ledgerByMember[$mId] ?? ['deposit_cents' => 0, 'deduction_cents' => 0, 'payment_cents' => 0, 'posted_fine_cents' => 0, 'fine_reversal_cents' => 0, 'reimbursement_cents' => 0, 'entries' => []];
            $sb = $sharesByMember[$mId] ?? ['total_cents' => 0, 'rows' => []];
            $fb = $pendingFinesByMember[$mId] ?? ['total_cents' => 0, 'rows' => []];

            $mealChargeCents = $mb['total_units'] * $mealRateCents;
            $allocatedCents = $sb['total_cents'];
            $fineCents = $lb['posted_fine_cents'] + $fb['total_cents'];
            $totalChargesCents = $mealChargeCents + $allocatedCents + $fineCents;
            $netDepositCents = $lb['deposit_cents'] - $lb['deduction_cents'];
            $paymentCents = $lb['payment_cents'];
            $fineReversalCents = $lb['fine_reversal_cents'];
            $reimbursementCents = $lb['reimbursement_cents'];
            $totalCreditsCents = $netDepositCents + $paymentCents + $fineReversalCents + $reimbursementCents;
            $netBalanceCents = $totalCreditsCents - $totalChargesCents;

            $statements[$mId] = [
                'member' => $m, 'resident_meals' => $mb['resident_meals'], 'off_count' => $mb['off_count'], 'guest_meals' => $mb['guest_meals'], 'total_units' => $mb['total_units'],
                'meal_charge_cents' => $mealChargeCents, 'allocated_cents' => $allocatedCents, 'posted_fine_cents' => $lb['posted_fine_cents'], 'pending_fine_cents' => $fb['total_cents'], 'fine_cents' => $fineCents, 'total_charges_cents' => $totalChargesCents,
                'deposit_cents' => $lb['deposit_cents'], 'deduction_cents' => $lb['deduction_cents'], 'net_deposit_cents' => $netDepositCents, 'payment_cents' => $paymentCents, 'fine_reversal_cents' => $fineReversalCents, 'reimbursement_cents' => $reimbursementCents, 'total_credits_cents' => $totalCreditsCents, 'net_balance_cents' => $netBalanceCents,
                'cumulative_deposit_cents' => $cumulativeDeposits[$mId] ?? 0, 'share_rows' => $sb['rows'], 'pending_fine_rows' => $fb['rows'], 'ledger_entries' => $lb['entries'],
                'status' => $netBalanceCents > 0 ? 'surplus' : ($netBalanceCents < 0 ? 'due' : 'settled'),
            ];

            $messTotals['meal_charge_cents'] += $mealChargeCents;
            $messTotals['allocated_cents'] += $allocatedCents;
            $messTotals['fine_cents'] += $fineCents;
            $messTotals['charges_cents'] += $totalChargesCents;
            $messTotals['net_deposit_cents'] += $netDepositCents;
            $messTotals['payment_cents'] += $paymentCents;
            $messTotals['fine_reversal_cents'] += $fineReversalCents;
            $messTotals['reimbursement_cents'] += $reimbursementCents;
            $messTotals['credits_cents'] += $totalCreditsCents;
            $messTotals['net_balance_cents'] += $netBalanceCents;
        }

        if ($isManager) {
            $requestedMemberId = $request->integer('membership_id') ?: null;
            $selectedMemberId = ($requestedMemberId !== null && isset($statements[$requestedMemberId])) ? $requestedMemberId : (isset($statements[(int) $membership->id]) ? (int) $membership->id : array_key_first($statements));
            $selectedStatement = $selectedMemberId !== null ? $statements[$selectedMemberId] : null;
        } else {
            $selectedMemberId = (int) $membership->id;
            $selectedStatement = $statements[$selectedMemberId] ?? null;
        }

        return view('statements.index', [
            'membership' => $membership, 'isManager' => $isManager, 'periods' => $periods, 'selectedPeriod' => $selectedPeriod,
            'periodRangeLabel' => $start->format('d M Y') . ' – ' . ($end->gte($start) ? $end->format('d M Y') : $start->format('d M Y')),
            'bazarTotal' => number_format($bazarTotal, 2, '.', ''), 'totalMealUnits' => $totalMealUnits, 'mealRate' => LedgerEntry::fromCents($mealRateCents),
            'members' => $members, 'statements' => $statements, 'selectedMemberId' => $selectedMemberId, 'selectedStatement' => $selectedStatement,
            'messTotals' => $messTotals, 'hasExpenseSharesTable' => $hasExpenseSharesTable, 'hasViolationsTable' => $hasViolationsTable,
            'pendingSharesCount' => $pendingSharesCount, 'pendingFinesCount' => $pendingFinesCount,
        ]);
    }

    public function storePayment(Request $request)
    {
        $actor = $this->requireActiveMembership($request);
        if (! $actor->isManager()) { abort(403, 'Only the mess manager can record bill payments.'); }

        $data = $request->validate([
            'billing_period_id' => ['required', 'integer', 'min:1'],
            'membership_id'     => ['required', 'integer', 'min:1'],
            'amount'            => ['required', 'string', 'max:20'],
            'entry_date'        => ['required', 'date_format:Y-m-d'],
            'note'              => ['nullable', 'string', 'max:255'],
        ]);

        $result = LedgerEntry::recordPayment($actor, (int) $data['membership_id'], (int) $data['billing_period_id'], $data['amount'], $data['entry_date'], $data['note'] ?? null);
        if ($result['error'] !== null) { abort($result['status'], $result['error']); }

        $entry = $result['entry'];
        return redirect()->route('statements.index', ['billing_period_id' => $entry->billing_period_id, 'membership_id' => $entry->membership_id])
            ->with('status', "Recorded payment of {$entry->amount} BDT for {$entry->membership->user->name} ({$entry->billingPeriod->label()}).");
    }

    public function postCharges(Request $request)
    {
        $actor = $this->requireActiveMembership($request);
        if (! $actor->isManager()) { abort(403, 'Only the mess manager can post pending charges.'); }

        $data = $request->validate(['billing_period_id' => ['required', 'integer', 'min:1']]);
        $result = LedgerEntry::postPendingCharges($actor, (int) $data['billing_period_id']);
        if ($result['error'] !== null) { abort($result['status'], $result['error']); }

        return redirect()->route('statements.index', ['billing_period_id' => (int) $data['billing_period_id']])
            ->with('status', "Posted {$result['posted_shares']} expense share(s) and {$result['posted_fines']} violation fine(s) to the ledger.");
    }

    private function requireActiveMembership(Request $request): Membership
    {
        $membership = Membership::where('user_id', $request->user()->id)->where('status', 'active')->with(['mess', 'room', 'user'])->first();
        if (! $membership) { abort(403, 'An active mess membership is required.'); }
        return $membership;
    }
}
