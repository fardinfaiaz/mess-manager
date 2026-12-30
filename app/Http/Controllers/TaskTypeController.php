<?php

namespace App\Http\Controllers;

use App\Models\Membership;
use App\Models\Mess;
use App\Models\TaskType;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TaskTypeController extends Controller
{
    public function index(Request $request)
    {
        $membership = $this->requireManagerMembership($request);
        $mess = $membership->mess;

        $taskTypes = TaskType::forMess($mess->id)
            ->withCount('assignments')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        return view('tasks.types', compact('mess', 'taskTypes'));
    }

    public function store(Request $request)
    {
        $membership = $this->requireManagerMembership($request);
        $messId = (int) $membership->mess_id;

        $request->merge([
            'name' => trim((string) $request->input('name')),
        ]);

        $data = $request->validate([
            'name'        => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $name = trim($data['name']);
        if ($name === '') {
            throw ValidationException::withMessages([
                'name' => 'The name field is required.',
            ]);
        }

        try {
            DB::transaction(function () use ($membership, $messId, $name, $data) {
                // Consistent lock order: Mess -> Membership -> TaskType.
                $mess = Mess::whereKey($messId)->lockForUpdate()->first();
                if (! $mess) {
                    abort(404);
                }

                $freshActor = Membership::whereKey($membership->id)->lockForUpdate()->first();
                if (! $freshActor || $freshActor->status !== 'active' || ! $freshActor->isManager() || (int) $freshActor->mess_id !== $messId) {
                    abort(403, 'Only the active mess manager can manage task types.');
                }

                if (TaskType::nameExistsInMess($messId, $name)) {
                    throw ValidationException::withMessages([
                        'name' => 'This mess already has a task type with that name.',
                    ]);
                }

                TaskType::create([
                    'mess_id'     => $messId,
                    'name'        => $name,
                    'description' => $data['description'] ?? null,
                    'is_active'   => true,
                ]);
            });
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                throw ValidationException::withMessages([
                    'name' => 'This mess already has a task type with that name.',
                ]);
            }

            throw $e;
        }

        return redirect()->route('task-types.index')
            ->with('success', "Task type \"{$name}\" added.");
    }

    public function update(Request $request, TaskType $taskType)
    {
        $membership = $this->requireManagerMembership($request);
        $this->ensureOwnTaskType($membership, $taskType);
        $messId = (int) $membership->mess_id;

        $request->merge([
            'name' => trim((string) $request->input('name')),
        ]);

        $data = $request->validate([
            'name'        => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $name = trim($data['name']);
        if ($name === '') {
            throw ValidationException::withMessages([
                'name' => 'The name field is required.',
            ]);
        }

        try {
            DB::transaction(function () use ($membership, $messId, $taskType, $name, $data) {
                // Consistent lock order: Mess -> Membership -> TaskType.
                $mess = Mess::whereKey($messId)->lockForUpdate()->first();
                if (! $mess) {
                    abort(404);
                }

                $freshActor = Membership::whereKey($membership->id)->lockForUpdate()->first();
                if (! $freshActor || $freshActor->status !== 'active' || ! $freshActor->isManager() || (int) $freshActor->mess_id !== $messId) {
                    abort(403, 'Only the active mess manager can manage task types.');
                }

                $locked = TaskType::whereKey($taskType->id)->lockForUpdate()->first();
                if (! $locked || (int) $locked->mess_id !== $messId) {
                    abort(404);
                }

                if (TaskType::nameExistsInMess($messId, $name, (int) $locked->id)) {
                    throw ValidationException::withMessages([
                        'name' => 'This mess already has a task type with that name.',
                    ]);
                }

                $locked->update([
                    'name'        => $name,
                    'description' => $data['description'] ?? null,
                ]);
            });
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                throw ValidationException::withMessages([
                    'name' => 'This mess already has a task type with that name.',
                ]);
            }

            throw $e;
        }

        return redirect()->route('task-types.index')
            ->with('success', "Task type \"{$name}\" updated.");
    }

    public function toggle(Request $request, TaskType $taskType)
    {
        $membership = $this->requireManagerMembership($request);
        $this->ensureOwnTaskType($membership, $taskType);

        $taskType->is_active = ! $taskType->is_active;
        $taskType->save();

        $stateLabel = $taskType->is_active ? 'reactivated' : 'deactivated';

        return redirect()->route('task-types.index')
            ->with('success', "Task type \"{$taskType->name}\" {$stateLabel}.");
    }

    private function requireManagerMembership(Request $request): Membership
    {
        $membership = $request->user()?->activeMembership()->with('mess')->first();

        if (! $membership || ! $membership->isManager()) {
            abort(403, 'Only the mess manager can manage task types.');
        }

        return $membership;
    }

    private function ensureOwnTaskType(Membership $membership, TaskType $taskType): void
    {
        if ((int) $taskType->mess_id !== (int) $membership->mess_id) {
            abort(404);
        }
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        $detail = strtolower((string) ($e->errorInfo[2] ?? $e->getMessage()));

        // PostgreSQL unique_violation SQLSTATE.
        if ($sqlState === '23505') {
            return true;
        }

        // MySQL / MariaDB ER_DUP_ENTRY.
        if ($driverCode === 1062) {
            return true;
        }

        // SQLite SQLITE_CONSTRAINT (19) is generic; require unique constraint detail.
        if ($driverCode === 19 && str_contains($detail, 'unique constraint failed')) {
            return true;
        }

        return false;
    }
}
