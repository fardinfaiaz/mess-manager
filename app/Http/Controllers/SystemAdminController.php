<?php

namespace App\Http\Controllers;

use App\Models\Membership;
use App\Models\Mess;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SystemAdminController extends Controller
{
    public function index()
    {
        $messes = Mess::with([
            'rooms',
            'activeMembers.user',
        ])->orderBy('name')->get();

        $totalUsers = User::where('is_system_admin', false)->count();
        $totalSystemAdmins = User::where('is_system_admin', true)->count();
        $totalMesses = $messes->count();

        // Eligible users who are NOT system admins and have NO active mess membership
        $unassignedUsers = User::where('is_system_admin', false)
            ->whereDoesntHave('activeMembership')
            ->orderBy('name')
            ->get();

        return view('admin.dashboard', [
            'messes' => $messes,
            'totalUsers' => $totalUsers,
            'totalSystemAdmins' => $totalSystemAdmins,
            'totalMesses' => $totalMesses,
            'unassignedUsers' => $unassignedUsers,
        ]);
    }

    public function storeMess(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'address' => ['required', 'string', 'max:255'],
            'area' => ['required', 'string', 'max:100'],
            'manager_user_id' => ['required', 'integer', 'min:1', 'exists:users,id'],
        ], [
            'manager_user_id.required' => 'Select an eligible registered user to serve as the initial Mess Manager.',
        ]);

        $admin = $request->user();

        $result = DB::transaction(function () use ($data, $admin) {
            $managerUser = User::whereKey((int) $data['manager_user_id'])->lockForUpdate()->first();
            if (! $managerUser) {
                return ['ok' => false, 'error' => 'Selected user was not found.'];
            }

            if ($managerUser->isSystemAdmin()) {
                return ['ok' => false, 'error' => 'A Global System Administrator cannot be assigned as a Mess Manager.'];
            }

            $existingActive = Membership::where('user_id', $managerUser->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if ($existingActive) {
                return ['ok' => false, 'error' => "{$managerUser->name} already belongs to another active mess and cannot be assigned here."];
            }

            $mess = Mess::create([
                'name' => $data['name'],
                'address' => $data['address'],
                'area' => $data['area'],
                'created_by' => $admin->id,
                'status' => 'active',
            ]);

            Membership::create([
                'user_id' => $managerUser->id,
                'mess_id' => $mess->id,
                'room_id' => null,
                'role' => 'manager',
                'status' => 'active',
                'joined_at' => now()->toDateString(),
            ]);

            return ['ok' => true, 'error' => null, 'mess' => $mess, 'manager' => $managerUser];
        });

        if (! $result['ok']) {
            return back()->withInput()->with('error', $result['error']);
        }

        return redirect()->route('admin.dashboard')
            ->with('success', "Mess \"{$result['mess']->name}\" created and assigned to {$result['manager']->name} as Manager.");
    }

    public function assignManager(Request $request, Mess $mess)
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'min:1', 'exists:users,id'],
        ], [
            'user_id.required' => 'Choose an eligible registered user to assign as Manager.',
        ]);

        $result = DB::transaction(function () use ($mess, $data) {
            $lockedMess = Mess::whereKey($mess->id)->lockForUpdate()->first();
            if (! $lockedMess) {
                abort(404);
            }

            $targetUser = User::whereKey((int) $data['user_id'])->lockForUpdate()->first();
            if (! $targetUser) {
                return ['ok' => false, 'error' => 'Selected user was not found.'];
            }

            if ($targetUser->isSystemAdmin()) {
                return ['ok' => false, 'error' => 'A Global System Administrator cannot be assigned as a Mess Manager.'];
            }

            $activeForTarget = Membership::where('user_id', $targetUser->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            // Prevent cross-mess assignment mistakes
            if ($activeForTarget && (int) $activeForTarget->mess_id !== (int) $lockedMess->id) {
                return ['ok' => false, 'error' => "{$targetUser->name} is already an active member of another mess and cannot be assigned to {$lockedMess->name}."];
            }

            if ($activeForTarget && $activeForTarget->isManager()) {
                return ['ok' => false, 'error' => "{$targetUser->name} is already the Manager of {$lockedMess->name}."];
            }

            // Demote any current active manager(s) of this mess to active resident
            Membership::where('mess_id', $lockedMess->id)
                ->where('status', 'active')
                ->where('role', 'manager')
                ->lockForUpdate()
                ->update(['role' => 'resident']);

            if ($activeForTarget) {
                // Promoting an existing member of this mess (vacates room_leader if previously held)
                $activeForTarget->update(['role' => 'manager']);
            } else {
                // Adding an unassigned registered user directly as this mess's manager
                Membership::create([
                    'user_id' => $targetUser->id,
                    'mess_id' => $lockedMess->id,
                    'room_id' => null,
                    'role' => 'manager',
                    'status' => 'active',
                    'joined_at' => now()->toDateString(),
                ]);
            }

            return ['ok' => true, 'error' => null, 'mess' => $lockedMess, 'manager' => $targetUser];
        });

        if (! $result['ok']) {
            return back()->with('error', $result['error']);
        }

        return redirect()->route('admin.dashboard')
            ->with('success', "{$result['manager']->name} is now the Manager of {$result['mess']->name}.");
    }
}
