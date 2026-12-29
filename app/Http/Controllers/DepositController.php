<?php

namespace App\Http\Controllers;

use App\Models\LedgerEntry;
use App\Models\Membership;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DepositController extends Controller
{
    public function index(Request $request)
    {
        $membership = $this->requireActiveMembership($request);
        $messId = (int) $membership->mess_id;
        $isManager = $membership->isManager();

        $entriesQuery = LedgerEntry::query()
            ->forMess($messId)
            ->depositFund()
            ->with(['membership.user', 'membership.room', 'recordedBy.user', 'billingPeriod'])
            ->chronological();

        if (! $isManager) {
            $entriesQuery->forMembership((int) $membership->id);
        }

        $allEntries = $entriesQuery->get();

        // Compute per-member totals and exact running balances chronologically.
        $summaries = [];
        $runningByMember = [];
        $annotatedRows = [];

        foreach ($allEntries as $entry) {
            $mId = (int) $entry->membership_id;
            $cents = $entry->amountCents();
            $isDeposit = $entry->type === LedgerEntry::TYPE_DEPOSIT;

            if (! isset($summaries[$mId])) {
                $summaries[$mId] = [
                    'deposited_cents' => 0,
                    'deducted_cents'  => 0,
                    'balance_cents'   => 0,
                    'tx_count'        => 0,
                ];
            }

            if ($isDeposit) {
                $summaries[$mId]['deposited_cents'] += $cents;
                $runningByMember[$mId] = ($runningByMember[$mId] ?? 0) + $cents;
            } else {
                $summaries[$mId]['deducted_cents'] += $cents;
                $runningByMember[$mId] = ($runningByMember[$mId] ?? 0) - $cents;
            }

            $summaries[$mId]['balance_cents'] = $runningByMember[$mId];
            $summaries[$mId]['tx_count']++;

            $annotatedRows[] = [
                'entry'           => $entry,
                'signed_amount'   => ($isDeposit ? '+' : '-') . LedgerEntry::fromCents($cents),
                'running_balance' => LedgerEntry::fromCents($runningByMember[$mId]),
                'is_deposit'      => $isDeposit,
            ];
        }

        if ($isManager) {
            $activeMembers = Membership::where('mess_id', $messId)
                ->where('status', 'active')
                ->with(['user', 'room'])
                ->orderBy('id')
                ->get();

            $memberIdsWithHistory = array_keys($summaries);
            $summaryMembers = Membership::where('mess_id', $messId)
                ->where(function ($q) use ($memberIdsWithHistory) {
                    $q->where('status', 'active');
                    if ($memberIdsWithHistory !== []) {
                        $q->orWhereIn('id', $memberIdsWithHistory);
                    }
                })
                ->with(['user', 'room'])
                ->orderBy('id')
                ->get();

            $validIds = $summaryMembers->pluck('id')->map('intval')->all();
            $requestedId = $request->integer('membership_id') ?: null;
            $selectedMemberId = ($requestedId !== null && in_array($requestedId, $validIds, true))
                ? $requestedId
                : null;

            $transactions = $selectedMemberId !== null
                ? array_values(array_filter(
                    $annotatedRows,
                    fn (array $row) => (int) $row['entry']->membership_id === $selectedMemberId
                ))
                : $annotatedRows;

            $totalDepositedCents = array_sum(array_column($summaries, 'deposited_cents'));
            $totalDeductedCents = array_sum(array_column($summaries, 'deducted_cents'));
            $poolBalanceCents = array_sum(array_column($summaries, 'balance_cents'));
        } else {
            $activeMembers = collect();
            $summaryMembers = collect([$membership]);
            $selectedMemberId = (int) $membership->id;
            $transactions = $annotatedRows;

            $own = $summaries[$selectedMemberId] ?? [
                'deposited_cents' => 0,
                'deducted_cents'  => 0,
                'balance_cents'   => 0,
            ];
            $totalDepositedCents = $own['deposited_cents'];
            $totalDeductedCents = $own['deducted_cents'];
            $poolBalanceCents = $own['balance_cents'];
        }

        return view('deposits.index', [
            'membership'          => $membership,
            'isManager'           => $isManager,
            'activeMembers'       => $activeMembers,
            'summaryMembers'      => $summaryMembers,
            'summaries'           => $summaries,
            'selectedMemberId'    => $selectedMemberId,
            'transactions'        => $transactions,
            'totalDeposited'      => LedgerEntry::fromCents($totalDepositedCents),
            'totalDeducted'       => LedgerEntry::fromCents($totalDeductedCents),
            'currentBalance'      => LedgerEntry::fromCents($poolBalanceCents),
            'depositTypes'        => LedgerEntry::DEPOSIT_TYPES,
        ]);
    }

    public function store(Request $request)
    {
        $actor = $this->requireActiveMembership($request);
        if (! $actor->isManager()) {
            abort(403, 'Only the mess manager can record deposit transactions.');
        }

        $data = $request->validate([
            'membership_id' => ['required', 'integer', 'min:1'],
            'type'          => ['required', 'string', Rule::in(array_keys(LedgerEntry::DEPOSIT_TYPES))],
            'amount'        => ['required', 'string', 'max:20'],
            'entry_date'    => ['required', 'date_format:Y-m-d'],
            'note'          => ['nullable', 'string', 'max:255'],
        ]);

        $result = LedgerEntry::recordDepositTransaction(
            $actor,
            (int) $data['membership_id'],
            $data['type'],
            $data['amount'],
            $data['entry_date'],
            $data['note'] ?? null
        );

        if ($result['error'] !== null) {
            abort($result['status'], $result['error']);
        }

        $entry = $result['entry'];
        $label = $entry->type === LedgerEntry::TYPE_DEPOSIT ? 'deposit' : 'authorized deduction';

        return redirect()
            ->route('deposits.index', ['membership_id' => $entry->membership_id])
            ->with('status', "Recorded {$label} of {$entry->amount} BDT for {$entry->membership->user->name}.");
    }

    private function requireActiveMembership(Request $request): Membership
    {
        $membership = Membership::where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->with(['mess', 'room', 'user'])
            ->first();

        if (! $membership) {
            abort(403, 'An active mess membership is required.');
        }

        return $membership;
    }
}
