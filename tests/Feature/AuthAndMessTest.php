<?php

namespace Tests\Feature;

use App\Models\Membership;
use App\Models\Mess;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthAndMessTest extends TestCase
{
    use RefreshDatabase;

    private function createMessWithManager(string $name = 'Alpha Mess'): array
    {
        $user = User::factory()->create();
        $mess = Mess::create([
            'name' => $name,
            'address' => '12 Main Road',
            'area' => 'Mirpur',
            'created_by' => $user->id,
            'status' => 'active',
        ]);
        $membership = Membership::create([
            'user_id' => $user->id,
            'mess_id' => $mess->id,
            'role' => 'manager',
            'status' => 'active',
            'joined_at' => now()->toDateString(),
        ]);

        return [$user, $mess, $membership];
    }

    public function test_guest_can_view_login_and_register_pages(): void
    {
        $this->get(route('login'))->assertOk()->assertSee('Log in');
        $this->get(route('register'))->assertOk()->assertSee('Create an account');
    }

    public function test_user_can_register_and_is_logged_in_and_redirected_to_dashboard(): void
    {
        $response = $this->post(route('register'), [
            'name' => 'New Resident',
            'email' => 'new@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();

        $user = User::where('email', 'new@example.com')->firstOrFail();
        $this->assertSame('New Resident', $user->name);
        $this->assertTrue(Hash::check('password123', $user->password));
        $this->assertNull($user->activeMembership);
    }

    public function test_registration_validation_rejects_duplicate_email_short_password_and_mismatch(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->post(route('register'), [
            'name' => 'Dup User',
            'email' => 'taken@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertSessionHasErrors('email');

        $this->post(route('register'), [
            'name' => 'Short Pass',
            'email' => 'short@example.com',
            'password' => 'abc',
            'password_confirmation' => 'abc',
        ])->assertSessionHasErrors('password');

        $this->post(route('register'), [
            'name' => 'Mismatch Pass',
            'email' => 'mismatch@example.com',
            'password' => 'password123',
            'password_confirmation' => 'different123',
        ])->assertSessionHasErrors('password');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'short@example.com']);
        $this->assertDatabaseMissing('users', ['email' => 'mismatch@example.com']);
    }

    public function test_user_can_login_with_valid_credentials_and_cannot_with_invalid_credentials(): void
    {
        $user = User::factory()->create([
            'email' => 'login@example.com',
            'password' => Hash::make('secret1234'),
        ]);

        $this->from(route('login'))
            ->post(route('login'), [
                'email' => 'login@example.com',
                'password' => 'wrong-password',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Incorrect email or password.'])
            ->assertSessionHasInput('email', 'login@example.com');

        $this->assertGuest();

        $this->post(route('login'), [
            'email' => 'login@example.com',
            'password' => 'secret1234',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_authenticated_user_can_logout_and_session_is_invalidated(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_guest_is_redirected_to_login_from_protected_routes(): void
    {
        [$manager, $mess] = $this->createMessWithManager();
        $room = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 2]);

        foreach ([
            route('dashboard'),
            route('messes.create'),
            route('messes.search'),
            route('join.index'),
            route('rooms.index'),
            route('rooms.edit', $room),
            route('expenses.index'),
            route('deposits.index'),
            route('statements.index'),
            route('tasks.index'),
        ] as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }
    }

    public function test_guest_routes_redirect_authenticated_users_away(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('login'))->assertRedirect(route('dashboard'));
        $this->actingAs($user)->get(route('register'))->assertRedirect(route('dashboard'));
    }

    public function test_no_mess_user_can_view_dashboard_onboarding_and_create_a_mess_as_manager(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('You are not part of a mess yet.')
            ->assertSee('Find a mess to join')
            ->assertSee('Create a new mess');

        $this->actingAs($user)
            ->get(route('messes.create'))
            ->assertOk()
            ->assertSee('Create a mess');

        $this->actingAs($user)
            ->post(route('messes.store'), [
                'name' => 'Green Valley Mess',
                'address' => 'House 7, Road 3',
                'area' => 'Dhanmondi',
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'Mess created. You are its manager.');

        $mess = Mess::where('name', 'Green Valley Mess')->firstOrFail();
        $this->assertSame($user->id, $mess->created_by);
        $this->assertSame('Dhanmondi', $mess->area);

        $this->assertDatabaseHas('memberships', [
            'user_id' => $user->id,
            'mess_id' => $mess->id,
            'role' => 'manager',
            'status' => 'active',
        ]);
        $this->assertSame(now()->toDateString(), $user->fresh()->activeMembership->joined_at->toDateString());
    }

    public function test_mess_creation_validation_and_existing_member_cannot_create_second_mess(): void
    {
        $newUser = User::factory()->create();

        $this->actingAs($newUser)
            ->post(route('messes.store'), [
                'name' => '',
                'address' => '',
                'area' => '',
            ])
            ->assertSessionHasErrors(['name', 'address', 'area']);

        $this->assertSame(0, Mess::count());

        [$manager] = $this->createMessWithManager('Existing Mess');

        $this->actingAs($manager)
            ->get(route('messes.create'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('error', 'You already belong to a mess.');

        $this->actingAs($manager)
            ->post(route('messes.store'), [
                'name' => 'Second Mess',
                'address' => '99 Street',
                'area' => 'Uttara',
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('error', 'You already belong to a mess.');

        $this->assertSame(1, Mess::count());
    }

    public function test_no_mess_user_receives_403_on_membership_and_manager_routes(): void
    {
        $user = User::factory()->create();

        foreach ([
            route('rooms.index'),
            route('join.index'),
            route('tasks.index'),
            route('expenses.index'),
            route('deposits.index'),
            route('statements.index'),
            route('meals.index'),
            route('violations.index'),
        ] as $url) {
            $this->actingAs($user)->get($url)->assertForbidden();
        }
    }
}
