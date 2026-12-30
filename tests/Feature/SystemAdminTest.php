<?php

namespace Tests\Feature;

use App\Models\Membership;
use App\Models\Mess;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SystemAdminTest extends TestCase
{
    use RefreshDatabase;

    private function createSystemAdmin(string $email = 'sysadmin@example.com', string $password = 'AdminSecret!2026'): User
    {
        $admin = new User([
            'name' => 'Platform Admin',
            'email' => $email,
            'password' => Hash::make($password),
        ]);
        $admin->is_system_admin = true;
        $admin->save();

        return $admin;
    }

    private function createMessWithManager(string $name = 'Alpha Mess', ?User $creator = null): array
    {
        $manager = User::factory()->create();
        $mess = Mess::create([
            'name' => $name,
            'address' => '12 Main Road',
            'area' => 'Mirpur',
            'created_by' => $creator?->id ?? $manager->id,
            'status' => 'active',
        ]);
        $membership = Membership::create([
            'user_id' => $manager->id,
            'mess_id' => $mess->id,
            'room_id' => null,
            'role' => 'manager',
            'status' => 'active',
            'joined_at' => now()->toDateString(),
        ]);

        return [$manager, $mess, $membership];
    }

    public function test_is_system_admin_is_not_mass_assignable(): void
    {
        $user = User::create([
            'name' => 'Sneaky User',
            'email' => 'sneaky@example.com',
            'password' => Hash::make('password123'),
            'is_system_admin' => true,
        ]);

        $this->assertFalse($user->fresh()->isSystemAdmin());
    }

    public function test_cli_command_provisions_system_admin_with_hashed_password(): void
    {
        $this->artisan('app:create-system-admin')
            ->expectsQuestion('Full name', 'Root Operator')
            ->expectsQuestion('Administrator email / ID', 'Root@Example.com')
            ->expectsQuestion('Password (minimum 8 characters)', 'StrongPass!99')
            ->expectsQuestion('Confirm password', 'StrongPass!99')
            ->expectsOutput('Global System Administrator created successfully for root@example.com.')
            ->assertExitCode(0);

        $admin = User::where('email', 'root@example.com')->firstOrFail();
        $this->assertSame('Root Operator', $admin->name);
        $this->assertTrue($admin->isSystemAdmin());
        $this->assertNotSame('StrongPass!99', $admin->password);
        $this->assertTrue(Hash::check('StrongPass!99', $admin->password));
    }

    public function test_cli_command_rejects_duplicate_email_weak_password_and_mismatch(): void
    {
        User::factory()->create(['email' => 'existing@example.com']);

        $this->artisan('app:create-system-admin')
            ->expectsQuestion('Full name', 'Duplicate Attempt')
            ->expectsQuestion('Administrator email / ID', 'existing@example.com')
            ->expectsQuestion('Password (minimum 8 characters)', 'StrongPass!99')
            ->expectsQuestion('Confirm password', 'StrongPass!99')
            ->expectsOutput('An account with this email already exists. Provisioning aborted to prevent duplicates or unintended escalation.')
            ->assertExitCode(1);

        $this->assertFalse(User::where('email', 'existing@example.com')->firstOrFail()->isSystemAdmin());

        $this->artisan('app:create-system-admin')
            ->expectsQuestion('Full name', 'Weak Admin')
            ->expectsQuestion('Administrator email / ID', 'weak@example.com')
            ->expectsQuestion('Password (minimum 8 characters)', 'short')
            ->expectsQuestion('Confirm password', 'short')
            ->assertExitCode(1);

        $this->artisan('app:create-system-admin')
            ->expectsQuestion('Full name', 'Mismatch Admin')
            ->expectsQuestion('Administrator email / ID', 'mismatch@example.com')
            ->expectsQuestion('Password (minimum 8 characters)', 'StrongPass!99')
            ->expectsQuestion('Confirm password', 'DifferentPass!99')
            ->assertExitCode(1);

        $this->assertDatabaseMissing('users', ['email' => 'weak@example.com']);
        $this->assertDatabaseMissing('users', ['email' => 'mismatch@example.com']);
    }

    public function test_system_admin_login_and_dashboard_redirect_to_admin_console(): void
    {
        $admin = $this->createSystemAdmin('console@example.com', 'AdminSecret!2026');

        $this->post(route('login'), [
            'email' => 'console@example.com',
            'password' => 'AdminSecret!2026',
        ])->assertRedirect(route('admin.dashboard'));

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertRedirect(route('admin.dashboard'));

        $this->actingAs($admin)
            ->get(route('messes.create'))
            ->assertRedirect(route('admin.dashboard'));

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('System Admin Dashboard')
            ->assertSee('Create a New Mess');
    }

    public function test_non_admin_users_receive_403_on_admin_and_mess_creation_routes(): void
    {
        $visitor = User::factory()->create();
        [$manager, $mess] = $this->createMessWithManager('Protected Mess');
        $leader = User::factory()->create();
        $resident = User::factory()->create();
        $room = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 2]);

        Membership::create([
            'user_id' => $leader->id,
            'mess_id' => $mess->id,
            'room_id' => $room->id,
            'role' => 'room_leader',
            'status' => 'active',
            'joined_at' => now()->toDateString(),
        ]);
        Membership::create([
            'user_id' => $resident->id,
            'mess_id' => $mess->id,
            'room_id' => $room->id,
            'role' => 'resident',
            'status' => 'active',
            'joined_at' => now()->toDateString(),
        ]);

        foreach ([$visitor, $manager, $leader, $resident] as $actor) {
            $this->actingAs($actor)->get(route('admin.dashboard'))->assertForbidden();
            $this->actingAs($actor)->post(route('admin.messes.store'), [
                'name' => 'Unauthorized Mess',
                'address' => '1 Bad Street',
                'area' => 'Banani',
                'manager_user_id' => $visitor->id,
            ])->assertForbidden();
            $this->actingAs($actor)->post(route('admin.messes.assign-manager', $mess), [
                'user_id' => $visitor->id,
            ])->assertForbidden();
            $this->actingAs($actor)->get(route('messes.create'))->assertForbidden();
            $this->actingAs($actor)->post(route('messes.store'), [
                'name' => 'Self Created Mess',
                'address' => '2 Bad Street',
                'area' => 'Uttara',
            ])->assertForbidden();
        }

        $this->assertSame(1, Mess::count());
    }

    public function test_system_admin_creates_mess_and_assigns_initial_manager(): void
    {
        $admin = $this->createSystemAdmin();
        $futureManager = User::factory()->create(['name' => 'Assigned Manager']);

        $this->actingAs($admin)
            ->post(route('admin.messes.store'), [
                'name' => 'Emerald Residency',
                'address' => 'House 4, Road 9',
                'area' => 'Dhanmondi',
                'manager_user_id' => $futureManager->id,
            ])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('success', 'Mess "Emerald Residency" created and assigned to Assigned Manager as Manager.');

        $mess = Mess::where('name', 'Emerald Residency')->firstOrFail();
        $this->assertSame($admin->id, $mess->created_by);

        $this->assertDatabaseHas('memberships', [
            'user_id' => $futureManager->id,
            'mess_id' => $mess->id,
            'role' => 'manager',
            'status' => 'active',
        ]);
        $this->assertFalse($futureManager->fresh()->isSystemAdmin());
    }

    public function test_system_admin_cannot_assign_system_admin_or_cross_mess_member(): void
    {
        $admin = $this->createSystemAdmin();
        [$managerA, $messA] = $this->createMessWithManager('Mess A', $admin);
        [$managerB] = $this->createMessWithManager('Mess B', $admin);

        // Cannot create a mess with a System Admin as manager
        $this->actingAs($admin)
            ->post(route('admin.messes.store'), [
                'name' => 'Invalid Admin Mess',
                'address' => '1 Test Road',
                'area' => 'Mirpur',
                'manager_user_id' => $admin->id,
            ])
            ->assertSessionHas('error', 'A Global System Administrator cannot be assigned as a Mess Manager.');

        // Cannot create a mess with an active member of another mess
        $this->actingAs($admin)
            ->post(route('admin.messes.store'), [
                'name' => 'Cross Mess Attempt',
                'address' => '1 Test Road',
                'area' => 'Mirpur',
                'manager_user_id' => $managerA->id,
            ])
            ->assertSessionHas('error', "{$managerA->name} already belongs to another active mess and cannot be assigned here.");

        // Cannot reassign Mess A to a System Admin
        $this->actingAs($admin)
            ->post(route('admin.messes.assign-manager', $messA), [
                'user_id' => $admin->id,
            ])
            ->assertSessionHas('error', 'A Global System Administrator cannot be assigned as a Mess Manager.');

        // Cannot reassign Mess A to Manager B
        $this->actingAs($admin)
            ->post(route('admin.messes.assign-manager', $messA), [
                'user_id' => $managerB->id,
            ])
            ->assertSessionHas('error', "{$managerB->name} is already an active member of another mess and cannot be assigned to Mess A.");

        $this->assertSame(2, Mess::count());
        $this->assertDatabaseHas('memberships', [
            'user_id' => $managerA->id,
            'mess_id' => $messA->id,
            'role' => 'manager',
            'status' => 'active',
        ]);
    }

    public function test_system_admin_reassigns_manager_to_same_mess_leader_and_to_unassigned_user(): void
    {
        $admin = $this->createSystemAdmin();
        [$oldManager, $mess] = $this->createMessWithManager('Orion Mess', $admin);
        $room = Room::create(['mess_id' => $mess->id, 'name' => '201', 'capacity' => 2]);
        $leader = User::factory()->create(['name' => 'Room Leader One']);
        Membership::create([
            'user_id' => $leader->id,
            'mess_id' => $mess->id,
            'room_id' => $room->id,
            'role' => 'room_leader',
            'status' => 'active',
            'joined_at' => now()->toDateString(),
        ]);
        $unassigned = User::factory()->create(['name' => 'Fresh Manager']);

        // Promote room leader in same mess
        $this->actingAs($admin)
            ->post(route('admin.messes.assign-manager', $mess), [
                'user_id' => $leader->id,
            ])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('success', 'Room Leader One is now the Manager of Orion Mess.');

        $this->assertDatabaseHas('memberships', [
            'user_id' => $oldManager->id,
            'mess_id' => $mess->id,
            'role' => 'resident',
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('memberships', [
            'user_id' => $leader->id,
            'mess_id' => $mess->id,
            'role' => 'manager',
            'status' => 'active',
        ]);
        $this->assertNull($room->fresh()->leader);

        // Assign an unassigned user as the new manager
        $this->actingAs($admin)
            ->post(route('admin.messes.assign-manager', $mess), [
                'user_id' => $unassigned->id,
            ])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('success', 'Fresh Manager is now the Manager of Orion Mess.');

        $this->assertDatabaseHas('memberships', [
            'user_id' => $leader->id,
            'mess_id' => $mess->id,
            'role' => 'resident',
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('memberships', [
            'user_id' => $unassigned->id,
            'mess_id' => $mess->id,
            'role' => 'manager',
            'status' => 'active',
        ]);
    }

    public function test_mess_manager_transfer_cannot_target_system_admin_or_grant_admin_role(): void
    {
        $admin = $this->createSystemAdmin();
        [$manager, $mess] = $this->createMessWithManager('Local Mess', $admin);

        // Even if a System Admin somehow had an active membership row in the mess, transfer must reject it
        $adminMembership = Membership::create([
            'user_id' => $admin->id,
            'mess_id' => $mess->id,
            'room_id' => null,
            'role' => 'resident',
            'status' => 'active',
            'joined_at' => now()->toDateString(),
        ]);

        $this->actingAs($manager)
            ->post(route('rooms.transfer-manager'), [
                'membership_id' => $adminMembership->id,
            ])
            ->assertSessionHas('error', 'A Global System Administrator cannot be assigned as a Mess Manager.');

        $this->assertTrue($admin->fresh()->isSystemAdmin());
        $this->assertFalse($manager->fresh()->isSystemAdmin());
        $this->assertDatabaseHas('memberships', [
            'user_id' => $manager->id,
            'mess_id' => $mess->id,
            'role' => 'manager',
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('memberships', [
            'id' => $adminMembership->id,
            'role' => 'resident',
        ]);
    }
}
