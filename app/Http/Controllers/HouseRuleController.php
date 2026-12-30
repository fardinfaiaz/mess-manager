<?php

namespace App\Http\Controllers;

use App\Models\HouseRule;
use App\Models\Membership;
use App\Models\Violation;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HouseRuleController extends Controller
{
    public function index(Request $request)
    {
        $membership = $this->requireManagerMembership($request, ['mess']);
        $mess = $membership->mess;

        $rules = HouseRule::forMess($mess->id)
            ->withCount('violations')
            ->orderByDesc('is_active')
            ->orderBy('title')
            ->get();

        return view('house_rules.index', compact('mess', 'rules'));
    }

    public function store(Request $request)
    {
        $actor = $this->requireManagerMembership($request);

        $data = $request->validate([
            'title'        => ['required', 'string', 'max:120'],
            'description'  => ['nullable', 'string', 'max:1000'],
            'default_fine' => ['required', 'string'],
        ], [
            'title.required'        => 'Please enter a rule title.',
            'default_fine.required' => 'Please enter a default fine (use 0.00 if no fine applies).',
        ]);

        $title = trim($data['title']);
        if ($title === '') {
            throw ValidationException::withMessages([
                'title' => 'Please enter a rule title.',
            ]);
        }

        $defaultFineCents = Violation::toCents($data['default_fine'], 'default_fine', 'Default fine');

        try {
            DB::transaction(function () use ($actor, $title, $data, $defaultFineCents) {
                $freshActor = Membership::whereKey($actor->id)->lockForUpdate()->first();
                if (! $freshActor || $freshActor->status !== 'active' || ! $freshActor->isManager()) {
                    abort(403, 'Only the active mess manager can manage house rules.');
                }

                $messId = (int) $freshActor->mess_id;

                if (HouseRule::titleExistsInMess($messId, $title)) {
                    throw ValidationException::withMessages([
                        'title' => 'This mess already has a house rule with that title.',
                    ]);
                }

                HouseRule::create([
                    'mess_id'      => $messId,
                    'title'        => $title,
                    'description'  => $data['description'] ?? null,
                    'default_fine' => Violation::fromCents($defaultFineCents),
                ]);
            });
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                throw ValidationException::withMessages([
                    'title' => 'This mess already has a house rule with that title.',
                ]);
            }

            throw $e;
        }

        return redirect()->route('house-rules.index')
            ->with('success', "House rule \"{$title}\" added.");
    }

    public function update(Request $request, HouseRule $houseRule)
    {
        $actor = $this->requireManagerMembership($request);
        $this->ensureOwnMessRule($actor, $houseRule);

        $data = $request->validate([
            'title'        => ['required', 'string', 'max:120'],
            'description'  => ['nullable', 'string', 'max:1000'],
            'default_fine' => ['required', 'string'],
        ], [
            'title.required'        => 'Please enter a rule title.',
            'default_fine.required' => 'Please enter a default fine (use 0.00 if no fine applies).',
        ]);

        $title = trim($data['title']);
        if ($title === '') {
            throw ValidationException::withMessages([
                'title' => 'Please enter a rule title.',
            ]);
        }

        $defaultFineCents = Violation::toCents($data['default_fine'], 'default_fine', 'Default fine');

        try {
            DB::transaction(function () use ($actor, $houseRule, $title, $data, $defaultFineCents) {
                $freshActor = Membership::whereKey($actor->id)->lockForUpdate()->first();
                if (! $freshActor || $freshActor->status !== 'active' || ! $freshActor->isManager()) {
                    abort(403, 'Only the active mess manager can manage house rules.');
                }

                $locked = HouseRule::whereKey($houseRule->id)->lockForUpdate()->first();
                if (! $locked || (int) $locked->mess_id !== (int) $freshActor->mess_id) {
                    abort(404);
                }

                if (HouseRule::titleExistsInMess((int) $freshActor->mess_id, $title, (int) $locked->id)) {
                    throw ValidationException::withMessages([
                        'title' => 'This mess already has a house rule with that title.',
                    ]);
                }

                $locked->update([
                    'title'        => $title,
                    'description'  => $data['description'] ?? null,
                    'default_fine' => Violation::fromCents($defaultFineCents),
                ]);
            });
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                throw ValidationException::withMessages([
                    'title' => 'This mess already has a house rule with that title.',
                ]);
            }

            throw $e;
        }

        return redirect()->route('house-rules.index')
            ->with('success', "House rule \"{$title}\" updated.");
    }

    public function toggle(Request $request, HouseRule $houseRule)
    {
        $actor = $this->requireManagerMembership($request);
        $this->ensureOwnMessRule($actor, $houseRule);

        if (! $houseRule->toggleActive($actor)) {
            abort(403, 'Only the active mess manager can manage house rules.');
        }

        $stateLabel = $houseRule->isActive() ? 'activated' : 'deactivated';

        return redirect()->route('house-rules.index')
            ->with('success', "House rule \"{$houseRule->title}\" {$stateLabel}.");
    }

    private function requireManagerMembership(Request $request, array $with = []): Membership
    {
        $query = $request->user()?->activeMembership();

        if ($query && $with !== []) {
            $query->with($with);
        }

        $membership = $query?->first();

        if (! $membership || ! $membership->isManager()) {
            abort(403, 'Only the mess manager can manage house rules.');
        }

        return $membership;
    }

    private function ensureOwnMessRule(Membership $actor, HouseRule $houseRule): void
    {
        if ((int) $houseRule->mess_id !== (int) $actor->mess_id) {
            abort(404);
        }
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $sqlState === '23000' || $sqlState === '23505' || $driverCode === 1062 || $driverCode === 19;
    }
}
