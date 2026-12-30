<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExpenseAllocation extends Model
{
    public const SCOPE_ALL_RESIDENTS = 'all_residents';
    public const SCOPE_SELECTED_ROOMS = 'selected_rooms';
    public const SCOPE_SELECTED_RESIDENTS = 'selected_residents';

    public const SCOPES = [
        self::SCOPE_ALL_RESIDENTS      => 'All residents',
        self::SCOPE_SELECTED_ROOMS     => 'Selected rooms',
        self::SCOPE_SELECTED_RESIDENTS => 'Selected residents',
    ];

    public const METHOD_EQUAL = 'equal';
    public const METHOD_BY_ROOM_EQUAL = 'by_room_equal';
    public const METHOD_CUSTOM = 'custom';

    public const METHODS = [
        self::METHOD_EQUAL         => 'Equal split',
        self::METHOD_BY_ROOM_EQUAL => 'Equal split by room',
        self::METHOD_CUSTOM        => 'Custom amounts',
    ];

    // Maximum amount representable by decimal(10, 2) in integer paisa.
    private const MAX_CENTS = 9999999999;

    // Creator identity and computed financial total are intentionally excluded
    // from mass assignment and must only be set server-side inside confirm().
    protected $fillable = [
        'mess_id',
        'expense_id',
        'billing_period_id',
        'scope',
        'method',
        'include_manager',
        'notes',
    ];

    protected $attributes = [
        'include_manager' => false,
    ];

    protected $casts = [
        'include_manager' => 'boolean',
        'total_amount'    => 'decimal:2',
    ];

    public function mess()
    {
        return $this->belongsTo(Mess::class);
    }

    public function expense()
    {
        return $this->belongsTo(Expense::class);
    }

    public function billingPeriod()
    {
        return $this->belongsTo(BillingPeriod::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(Membership::class, 'created_by_membership_id');
    }

    public function shares()
    {
        return $this->hasMany(ExpenseShare::class)->orderBy('membership_id');
    }

    public function scopeForMess(Builder $query, int $messId): Builder
    {
        return $query->where('mess_id', $messId);
    }

    public function scopeLabel(): string
    {
        return self::SCOPES[$this->scope] ?? ucfirst(str_replace('_', ' ', $this->scope));
    }

    public function methodLabel(): string
    {
        return self::METHODS[$this->method] ?? ucfirst(str_replace('_', ' ', $this->method));
    }

    /**
     * Strictly parse a decimal string into integer paisa (cents) without floats.
     * Allows at most two decimal places and rejects negatives, signs, or junk.
     *
     * @throws ValidationException
     */
    public static function toCents(mixed $raw, string $errorKey = 'amount', string $label = 'Amount'): int
    {
        if (is_bool($raw) || is_array($raw) || is_object($raw) || $raw === null) {
            throw ValidationException::withMessages([
                $errorKey => "{$label} must be a valid number with at most 2 decimal places.",
            ]);
        }

        $value = trim((string) $raw);

        if ($value === '' || ! preg_match('/^\d+(?:\.(\d{1,2}))?$/', $value, $matches)) {
            throw ValidationException::withMessages([
                $errorKey => "{$label} must be a non-negative number with at most 2 decimal places.",
            ]);
        }

        $parts = explode('.', $value, 2);
        $whole = ltrim($parts[0], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = str_pad($parts[1] ?? '', 2, '0', STR_PAD_RIGHT);

        if (strlen($whole) > 8) {
            throw ValidationException::withMessages([
                $errorKey => "{$label} exceeds the maximum supported amount.",
            ]);
        }

        $cents = ((int) $whole * 100) + (int) $fraction;

        if ($cents > self::MAX_CENTS) {
            throw ValidationException::withMessages([
                $errorKey => "{$label} exceeds the maximum supported amount.",
            ]);
        }

        return $cents;
    }

    /**
     * Format integer paisa as an exact decimal string (e.g., 3334 -> "33.34").
     */
    public static function fromCents(int $cents): string
    {
        if ($cents < 0) {
            throw new \InvalidArgumentException('Share amounts cannot be negative.');
        }

        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    /**
     * Deterministic integer division distributing any remainder paisa (+1)
     * to the earliest entries.
     *
     * @return array<int, int>
     */
    public static function splitEqually(int $totalCents, int $count): array
    {
        if ($count <= 0) {
            throw new \InvalidArgumentException('At least one recipient is required to split an expense.');
        }

        $base = intdiv($totalCents, $count);
        $remainder = $totalCents % $count;

        $parts = [];
        for ($i = 0; $i < $count; $i++) {
            $parts[] = $base + ($i < $remainder ? 1 : 0);
        }

        return $parts;
    }

    /**
     * Read-only preview calculation (zero database writes).
     *
     * @param  array<int, int|string>  $roomIds
     * @param  array<int, int|string>  $membershipIds
     * @param  array<int|string, mixed>  $customAmounts
     * @return array{expense: Expense, period: BillingPeriod, total_cents: int, total_amount: string, shares: array<int, array{membership: Membership, amount_cents: int, amount: string}>}
     */
    public static function preview(
        int $messId,
        Expense $expense,
        string $scope,
        string $method,
        bool $includeManager,
        array $roomIds = [],
        array $membershipIds = [],
        array $customAmounts = []
    ): array {
        $period = $expense->billingPeriod;
        self::assertExpenseEligible($messId, $expense, $period);

        $normalizedRoomIds = self::normalizeIdList($roomIds);
        $normalizedMemberIds = self::normalizeIdList($membershipIds);

        $allActiveMembers = Membership::where('mess_id', $messId)
            ->where('status', 'active')
            ->with(['user', 'room'])
            ->orderBy('id')
            ->get();

        $validRooms = Room::where('mess_id', $messId)
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        $shares = self::calculateSharesFromRecords(
            $expense,
            $allActiveMembers,
            $validRooms,
            $scope,
            $method,
            $includeManager,
            $normalizedRoomIds,
            $normalizedMemberIds,
            $customAmounts
        );

        $totalCents = self::toCents($expense->amount, 'expense_id', 'Expense amount');

        return [
            'expense'      => $expense,
            'period'       => $period,
            'total_cents'  => $totalCents,
            'total_amount' => self::fromCents($totalCents),
            'shares'       => $shares,
        ];
    }

    /**
     * Transactionally confirm and persist an immutable ExpenseAllocation and its ExpenseShare rows.
     * Re-locks and re-validates the actor, expense, billing period, and participating memberships,
     * and recalculates every share server-side in integer paisa.
     *
     * @param  array<int, int|string>  $roomIds
     * @param  array<int, int|string>  $membershipIds
     * @param  array<int|string, mixed>  $customAmounts
     * @return array{allocation: ?self, error: ?string, status: int}
     */
    public static function confirm(
        Membership $actor,
        int $expenseId,
        string $scope,
        string $method,
        bool $includeManager,
        array $roomIds = [],
        array $membershipIds = [],
        array $customAmounts = [],
        ?string $notes = null
    ): array {
        $normalizedRoomIds = self::normalizeIdList($roomIds);
        $normalizedMemberIds = self::normalizeIdList($membershipIds);

        try {
            return DB::transaction(function () use (
                $actor,
                $expenseId,
                $scope,
                $method,
                $includeManager,
                $normalizedRoomIds,
                $normalizedMemberIds,
                $customAmounts,
                $notes
            ) {
                $freshActor = Membership::whereKey($actor->id)->lockForUpdate()->first();
                if (! $freshActor || $freshActor->status !== 'active' || ! $freshActor->isManager()) {
                    return [
                        'allocation' => null,
                        'error'      => 'Only the active mess manager can allocate expenses.',
                        'status'     => 403,
                    ];
                }

                $messId = (int) $freshActor->mess_id;

                $lockedExpense = Expense::whereKey($expenseId)->lockForUpdate()->first();
                if (! $lockedExpense) {
                    return [
                        'allocation' => null,
                        'error'      => 'Expense not found.',
                        'status'     => 404,
                    ];
                }

                $lockedPeriod = BillingPeriod::whereKey($lockedExpense->billing_period_id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedPeriod || (int) $lockedPeriod->mess_id !== $messId) {
                    return [
                        'allocation' => null,
                        'error'      => 'Expense not found.',
                        'status'     => 404,
                    ];
                }

                $lockedExpense->setRelation('billingPeriod', $lockedPeriod);

                self::assertExpenseEligible($messId, $lockedExpense, $lockedPeriod);

                // Lock all active mess memberships plus any explicitly requested IDs
                // in deterministic ascending ID order so concurrent departures/room changes serialize.
                $memberIdsToLock = Membership::where('mess_id', $messId)
                    ->where('status', 'active')
                    ->pluck('id')
                    ->merge($normalizedMemberIds)
                    ->map('intval')
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                $lockedMembers = Membership::whereIn('id', $memberIdsToLock)
                    ->with(['user', 'room'])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $activeMessMembers = $lockedMembers
                    ->filter(fn (Membership $m) => (int) $m->mess_id === $messId && $m->status === 'active')
                    ->values();

                // Verify explicitly submitted IDs are not foreign/inactive.
                $invalidLookup = $lockedMembers->keyBy('id');
                if ($scope === self::SCOPE_SELECTED_RESIDENTS) {
                    foreach ($normalizedMemberIds as $id) {
                        $m = $invalidLookup->get($id);
                        if (! $m || (int) $m->mess_id !== $messId) {
                            throw ValidationException::withMessages([
                                'membership_ids' => 'All selected members must belong to your mess.',
                            ]);
                        }
                        if ($m->status !== 'active') {
                            throw ValidationException::withMessages([
                                'membership_ids' => 'Inactive or departed members cannot be included in an allocation.',
                            ]);
                        }
                    }
                }

                $validRooms = Room::where('mess_id', $messId)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $shares = self::calculateSharesFromRecords(
                    $lockedExpense,
                    $activeMessMembers,
                    $validRooms,
                    $scope,
                    $method,
                    $includeManager,
                    $normalizedRoomIds,
                    $normalizedMemberIds,
                    $customAmounts
                );

                $totalCents = self::toCents($lockedExpense->amount, 'expense_id', 'Expense amount');

                $allocation = new self([
                    'mess_id'           => $messId,
                    'expense_id'        => $lockedExpense->id,
                    'billing_period_id' => $lockedPeriod->id,
                    'scope'             => $scope,
                    'method'            => $method,
                    'include_manager'   => $includeManager,
                    'notes'             => $notes,
                ]);
                $allocation->created_by_membership_id = $freshActor->id;
                $allocation->total_amount = self::fromCents($totalCents);
                $allocation->save();

                foreach ($shares as $entry) {
                    $share = new ExpenseShare();
                    $share->expense_allocation_id = $allocation->id;
                    $share->expense_id = $lockedExpense->id;
                    $share->billing_period_id = $lockedPeriod->id;
                    $share->membership_id = $entry['membership']->id;
                    $share->amount = $entry['amount'];
                    $share->posted = false;
                    $share->save();
                }

                $allocation->load(['expense', 'billingPeriod', 'shares.membership.user', 'shares.membership.room']);

                return [
                    'allocation' => $allocation,
                    'error'      => null,
                    'status'     => 200,
                ];
            });
        } catch (QueryException $e) {
            if (self::isUniqueConstraintViolation($e)) {
                return [
                    'allocation' => null,
                    'error'      => 'This expense has already been allocated.',
                    'status'     => 409,
                ];
            }

            throw $e;
        }
    }

    /**
     * @throws ValidationException
     */
    private static function assertExpenseEligible(int $messId, Expense $expense, ?BillingPeriod $period): void
    {
        if (! $period || (int) $period->mess_id !== $messId) {
            abort(404);
        }

        if ($period->isClosed()) {
            throw ValidationException::withMessages([
                'expense_id' => 'Expenses from a closed billing period cannot be allocated.',
            ]);
        }

        if ($expense->status !== 'approved') {
            throw ValidationException::withMessages([
                'expense_id' => 'Only approved expenses can be allocated.',
            ]);
        }

        if ($expense->isBazar()) {
            throw ValidationException::withMessages([
                'expense_id' => 'Bazar expenses feed the meal rate (F7) and cannot be allocated as shared expenses.',
            ]);
        }

        if (self::where('expense_id', $expense->id)->exists()) {
            throw ValidationException::withMessages([
                'expense_id' => 'This expense has already been allocated.',
            ]);
        }
    }

    /**
     * Core pure integer-paisa calculator shared by both preview() and confirm().
     *
     * @param  Collection<int, Membership>  $activeMessMembers
     * @param  Collection<int, Room>  $validRooms
     * @param  array<int, int>  $selectedRoomIds
     * @param  array<int, int>  $selectedMemberIds
     * @param  array<int|string, mixed>  $customAmounts
     * @return array<int, array{membership: Membership, amount_cents: int, amount: string}>
     *
     * @throws ValidationException
     */
    private static function calculateSharesFromRecords(
        Expense $expense,
        Collection $activeMessMembers,
        Collection $validRooms,
        string $scope,
        string $method,
        bool $includeManager,
        array $selectedRoomIds,
        array $selectedMemberIds,
        array $customAmounts
    ): array {
        if (! array_key_exists($scope, self::SCOPES)) {
            throw ValidationException::withMessages([
                'scope' => 'Choose a valid allocation scope.',
            ]);
        }

        if (! array_key_exists($method, self::METHODS)) {
            throw ValidationException::withMessages([
                'method' => 'Choose a valid allocation method.',
            ]);
        }

        if ($method === self::METHOD_BY_ROOM_EQUAL && $scope !== self::SCOPE_SELECTED_ROOMS) {
            throw ValidationException::withMessages([
                'method' => 'Equal split by room is only available when allocating to selected rooms.',
            ]);
        }

        $totalCents = self::toCents($expense->amount, 'expense_id', 'Expense amount');

        if ($totalCents <= 0) {
            throw ValidationException::withMessages([
                'expense_id' => 'Expense amount must be greater than zero to allocate.',
            ]);
        }

        $membersById = $activeMessMembers->keyBy('id');
        $activeManagers = $activeMessMembers->filter(fn (Membership $m) => $m->isManager())->values();

        // Resolve participating members based on scope + include_manager rules.
        $participants = new Collection();
        $roomGroups = [];

        if ($scope === self::SCOPE_ALL_RESIDENTS) {
            $participants = $activeMessMembers
                ->filter(fn (Membership $m) => $includeManager || ! $m->isManager())
                ->sortBy('id')
                ->values();

            if ($participants->isEmpty()) {
                throw ValidationException::withMessages([
                    'scope' => 'There are no eligible active members to allocate this expense to.',
                ]);
            }
        } elseif ($scope === self::SCOPE_SELECTED_ROOMS) {
            if ($selectedRoomIds === []) {
                throw ValidationException::withMessages([
                    'room_ids' => 'Select at least one room for a room-based allocation.',
                ]);
            }

            foreach ($selectedRoomIds as $roomId) {
                if (! $validRooms->has($roomId)) {
                    throw ValidationException::withMessages([
                        'room_ids' => 'All selected rooms must belong to your mess.',
                    ]);
                }
            }

            sort($selectedRoomIds);

            if ($includeManager) {
                $managerInSelectedRoom = $activeManagers->contains(
                    fn (Membership $m) => $m->room_id !== null && in_array((int) $m->room_id, $selectedRoomIds, true)
                );

                if (! $managerInSelectedRoom) {
                    throw ValidationException::withMessages([
                        'include_manager' => 'Manager cannot be included in selected rooms because they are not assigned to one of the selected rooms. Use All residents or Selected residents instead.',
                    ]);
                }
            }

            foreach ($selectedRoomIds as $roomId) {
                $roomMembers = $activeMessMembers
                    ->filter(fn (Membership $m) => $m->room_id !== null
                        && (int) $m->room_id === $roomId
                        && ($includeManager || ! $m->isManager()))
                    ->sortBy('id')
                    ->values();

                if ($roomMembers->isEmpty()) {
                    $roomName = $validRooms->get($roomId)->name;
                    throw ValidationException::withMessages([
                        'room_ids' => "Room {$roomName} has no eligible active members for this allocation.",
                    ]);
                }

                $roomGroups[$roomId] = $roomMembers;
                foreach ($roomMembers as $rm) {
                    $participants->push($rm);
                }
            }

            $participants = $participants->unique('id')->sortBy('id')->values();
        } else {
            // selected_residents
            if ($selectedMemberIds === [] && ! $includeManager) {
                throw ValidationException::withMessages([
                    'membership_ids' => 'Select at least one eligible resident (or include the manager).',
                ]);
            }

            $chosenIds = [];
            foreach ($selectedMemberIds as $id) {
                $member = $membersById->get($id);
                if (! $member) {
                    throw ValidationException::withMessages([
                        'membership_ids' => 'All selected members must be active residents of your mess.',
                    ]);
                }

                if ($member->isManager() && ! $includeManager) {
                    throw ValidationException::withMessages([
                        'membership_ids' => 'Check "Include manager" to include the manager in this allocation.',
                    ]);
                }

                $chosenIds[] = (int) $member->id;
            }

            if ($includeManager) {
                foreach ($activeManagers as $mgr) {
                    $chosenIds[] = (int) $mgr->id;
                }
            }

            $chosenIds = array_values(array_unique($chosenIds));
            sort($chosenIds);

            $participants = collect($chosenIds)
                ->map(fn (int $id) => $membersById->get($id))
                ->filter()
                ->values();

            if ($participants->isEmpty()) {
                throw ValidationException::withMessages([
                    'membership_ids' => 'Select at least one eligible resident for this allocation.',
                ]);
            }
        }

        // Compute integer paisa shares according to method.
        $centsByMemberId = [];

        if ($method === self::METHOD_EQUAL) {
            $memberCount = $participants->count();
            if ($totalCents < $memberCount) {
                throw ValidationException::withMessages([
                    'method' => 'Expense amount is too small to split into positive shares for all selected members.',
                ]);
            }

            $split = self::splitEqually($totalCents, $memberCount);
            foreach ($participants->values() as $idx => $member) {
                $centsByMemberId[(int) $member->id] = $split[$idx];
            }
        } elseif ($method === self::METHOD_BY_ROOM_EQUAL) {
            $roomIdsOrdered = array_keys($roomGroups);
            sort($roomIdsOrdered);
            $roomSplit = self::splitEqually($totalCents, count($roomIdsOrdered));

            foreach ($roomIdsOrdered as $roomIdx => $roomId) {
                $roomCents = $roomSplit[$roomIdx];
                $roomMembers = $roomGroups[$roomId]->sortBy('id')->values();
                $memberCount = $roomMembers->count();

                if ($roomCents < $memberCount) {
                    $roomName = $validRooms->get($roomId)->name;
                    throw ValidationException::withMessages([
                        'method' => "Room {$roomName}'s share is too small to split into positive amounts for all its eligible members.",
                    ]);
                }

                $memberSplit = self::splitEqually($roomCents, $memberCount);
                foreach ($roomMembers as $mIdx => $member) {
                    $centsByMemberId[(int) $member->id] = $memberSplit[$mIdx];
                }
            }
        } else {
            // custom
            $runningSum = 0;

            foreach ($participants as $member) {
                $key = (int) $member->id;
                $rawAmount = $customAmounts[$key] ?? $customAmounts[(string) $key] ?? null;

                if ($rawAmount === null || trim((string) $rawAmount) === '') {
                    throw ValidationException::withMessages([
                        'custom_amounts' => "Enter a custom amount greater than 0.00 for {$member->user->name}.",
                    ]);
                }

                $cents = self::toCents(
                    $rawAmount,
                    "custom_amounts.{$key}",
                    "Custom amount for {$member->user->name}"
                );

                if ($cents <= 0) {
                    throw ValidationException::withMessages([
                        "custom_amounts.{$key}" => "Custom amount for {$member->user->name} must be greater than 0.00.",
                    ]);
                }

                $centsByMemberId[$key] = $cents;
                $runningSum += $cents;
            }

            if ($runningSum !== $totalCents) {
                $expected = self::fromCents($totalCents);
                $actual = self::fromCents($runningSum);
                throw ValidationException::withMessages([
                    'custom_amounts' => "Custom amounts must equal {$expected} BDT exactly (currently {$actual} BDT).",
                ]);
            }
        }

        // Final hard invariant check before returning or persisting.
        if ($centsByMemberId === [] || array_sum($centsByMemberId) !== $totalCents) {
            throw ValidationException::withMessages([
                'expense_id' => 'Calculated shares do not sum exactly to the expense amount.',
            ]);
        }

        ksort($centsByMemberId);

        $shares = [];
        foreach ($centsByMemberId as $memberId => $cents) {
            if ($cents <= 0) {
                throw ValidationException::withMessages([
                    'method' => 'Every allocated share must be greater than 0.00 BDT.',
                ]);
            }

            $shares[] = [
                'membership'   => $membersById->get($memberId),
                'amount_cents' => $cents,
                'amount'       => self::fromCents($cents),
            ];
        }

        return $shares;
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return array<int, int>
     */
    private static function normalizeIdList(array $ids): array
    {
        return array_values(array_unique(array_map('intval', $ids)));
    }

    private static function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $sqlState === '23000' || $sqlState === '23505' || $driverCode === 1062 || $driverCode === 19;
    }
}
