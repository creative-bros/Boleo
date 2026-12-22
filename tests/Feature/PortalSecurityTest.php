<?php

namespace Tests\Feature;

use App\Models\CondominiumProfile;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PortalSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_credentials_can_create_a_missing_administrator(): void
    {
        $this->post(route('authenticate'), ['email' => 'admin@boleo.mx', 'password' => 'secret123'])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();
        $this->assertTrue(User::where('email', 'admin@boleo.mx')->firstOrFail()->isAdmin());
        $this->assertDatabaseCount('users', 1);
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_public_registration_page_and_submission_are_disabled(): void
    {
        $this->get(route('register'))->assertForbidden();
        $this->post(route('register.store'), [
            'name' => 'Intruso', 'email' => 'guest@example.com', 'phone' => '5511112222',
            'password' => 'A-long-password-123', 'password_confirmation' => 'A-long-password-123',
            'role' => 'admin', 'access_approved_at' => now()->toDateTimeString(),
        ])->assertForbidden();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_unapproved_existing_account_cannot_read_portal_or_use_selected_profile(): void
    {
        $profile = CondominiumProfile::create(['commercial_name' => 'Privado']);
        $user = User::factory()->create(['role' => 'user', 'access_approved_at' => null]);
        $this->actingAs($user)->withSession(['settings_condominium_profile_id' => $profile->id]);
        foreach (['dashboard', 'units', 'billing', 'billing.export', 'maintenance', 'settings', 'altas', 'quote-requests'] as $name) {
            $this->get(route($name, ['condominium_profile_id' => $profile->id]))->assertForbidden();
        }
        $this->post(route('logout'))->assertRedirect(route('login'));
    }

    public function test_residents_cannot_access_aggregated_management_views_even_with_approval(): void
    {
        $own = CondominiumProfile::create(['commercial_name' => 'Propio']);
        $other = CondominiumProfile::create(['commercial_name' => 'Ajeno']);
        $this->actingAs(User::factory()->create(['role' => 'resident', 'condominium_profile_id' => $own->id]));
        foreach ([$own, $other] as $profile) {
            foreach (['dashboard', 'units', 'billing', 'billing.export', 'maintenance.pdf', 'settings'] as $name) {
                $this->get(route($name, ['condominium_profile_id' => $profile->id]))->assertForbidden();
            }
        }
    }

    public function test_approved_auxiliary_keeps_read_access_but_cannot_manage_accounts(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'user']));
        $this->get(route('dashboard'))->assertOk();
        $this->get(route('quote-requests'))->assertOk();
        foreach (['settings', 'altas'] as $name) {
            $this->get(route($name))->assertForbidden();
        }
        $this->post(route('users.store'), [])->assertForbidden();
    }

    public function test_administrator_explicitly_approves_existing_auxiliary_when_saving_account(): void
    {
        $user = User::factory()->create(['role' => 'user', 'access_approved_at' => null]);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->patch(route('users.update', $user), [
                'name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'role' => 'user',
            ])->assertSessionHasNoErrors()->assertRedirect(route('altas'));
        $this->assertNotNull($user->fresh()->access_approved_at);
        $this->actingAs($user->fresh())->get(route('dashboard'))->assertOk();
    }

    public function test_login_is_limited_by_account_even_across_different_addresses(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$i])
                ->post(route('authenticate'), ['email' => 'victim@example.com', 'password' => 'incorrect-password'])
                ->assertSessionHasErrors('email');
        }
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.99'])
            ->post(route('authenticate'), ['email' => 'VICTIM@example.com', 'password' => 'incorrect-password'])
            ->assertStatus(429);
    }

    public function test_login_is_limited_by_address_when_account_names_rotate(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->post(route('authenticate'), ['email' => "person{$i}@example.com", 'password' => 'incorrect-password'])
                ->assertSessionHasErrors('email');
        }
        $this->post(route('authenticate'), ['email' => 'next@example.com', 'password' => 'incorrect-password'])->assertStatus(429);
    }

    public function test_recovery_and_password_reset_requests_are_rate_limited(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->post(route('password.email'), ['email' => 'absent@example.com', 'phone' => '5512345678'])->assertRedirect();
        }
        $this->post(route('password.email'), ['email' => 'absent@example.com', 'phone' => '5512345678'])->assertStatus(429);
        for ($i = 1; $i <= 6; $i++) {
            $this->post(route('password.update'), [])->assertRedirect();
        }
        $this->post(route('password.update'), [])->assertStatus(429);
    }

    public function test_security_migration_revokes_legacy_access_and_preserves_administrator_passwords(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => 'secret123']);
        $safe = User::factory()->create(['role' => 'admin', 'password' => 'A-custom-password-123']);
        $user = User::factory()->create(['role' => 'user']);
        DB::table('sessions')->insert(['id' => 'old-session', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => time()]);
        $migration = require database_path('migrations/2026_12_21_000001_secure_portal_access.php');
        $migration->down();
        $migration->up();
        $this->assertTrue(Hash::check('secret123', $admin->fresh()->password));
        $this->assertTrue(Hash::check('A-custom-password-123', $safe->fresh()->password));
        $this->assertNull($user->fresh()->access_approved_at);
        $this->assertNull($safe->fresh()->remember_token);
        $this->assertDatabaseCount('sessions', 0);
    }

    public function test_legacy_documents_move_privately_and_public_link_is_removed_idempotently(): void
    {
        Storage::fake('public');
        Storage::fake('documents');
        Storage::fake('web');
        $this->app->usePublicPath(Storage::disk('web')->path(''));
        Storage::disk('public')->put('billing-imports/legacy.csv', 'private balances');
        symlink(Storage::disk('public')->path(''), public_path('storage'));
        $this->artisan('security:privatize-uploads')->assertSuccessful();
        $this->assertFalse(is_link(public_path('storage')));
        Storage::disk('public')->assertMissing('billing-imports/legacy.csv');
        $this->assertSame('private balances', Storage::disk('documents')->get('billing-imports/legacy.csv'));
        $this->artisan('security:privatize-uploads')->assertSuccessful();
    }

    public function test_conflicting_private_files_are_not_overwritten_and_original_is_preserved(): void
    {
        Storage::fake('public');
        Storage::fake('documents');
        Storage::fake('web');
        $this->app->usePublicPath(Storage::disk('web')->path(''));
        Storage::disk('public')->put('billing-imports/legacy.csv', 'original');
        Storage::disk('documents')->put('billing-imports/legacy.csv', 'different');
        try {
            $this->artisan('security:privatize-uploads');
            $this->fail('A conflicting migration must fail.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Conflicto', $exception->getMessage());
        }
        $this->assertSame('original', Storage::disk('public')->get('billing-imports/legacy.csv'));
        $this->assertSame('different', Storage::disk('documents')->get('billing-imports/legacy.csv'));
    }

    public function test_administrator_provisioning_requires_an_explicit_strong_password(): void
    {
        $this->artisan('security:create-admin', ['email' => 'new-admin@example.com'])
            ->expectsQuestion('Contraseña (mínimo 12 caracteres)', 'A-unique-password-123')
            ->expectsQuestion('Confirma la contraseña', 'A-unique-password-123')
            ->assertSuccessful();
        $admin = User::where('email', 'new-admin@example.com')->firstOrFail();
        $this->assertTrue($admin->isAdmin());
        $this->assertTrue(Hash::check('A-unique-password-123', $admin->password));
        $this->assertNotNull($admin->access_approved_at);

        $this->artisan('security:create-admin', ['email' => 'weak-admin@example.com'])
            ->expectsQuestion('Contraseña (mínimo 12 caracteres)', 'weak')
            ->expectsQuestion('Confirma la contraseña', 'weak')
            ->assertFailed();
        $this->assertDatabaseMissing('users', ['email' => 'weak-admin@example.com']);
    }

    public function test_administrator_password_recovery_revokes_tokens_and_sessions_without_promoting_users(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        DB::table('sessions')->insert(['id' => 'admin-session', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => time()]);
        $token = $admin->remember_token;
        $this->artisan('security:create-admin', ['email' => $admin->email, '--reset-password' => true])
            ->expectsQuestion('Contraseña (mínimo 12 caracteres)', 'A-new-password-123')
            ->expectsQuestion('Confirma la contraseña', 'A-new-password-123')
            ->assertSuccessful();
        $this->assertTrue(Hash::check('A-new-password-123', $admin->fresh()->password));
        $this->assertNotSame($token, $admin->fresh()->remember_token);
        $this->assertDatabaseCount('sessions', 0);
        $user = User::factory()->create(['role' => 'user']);
        $this->artisan('security:create-admin', ['email' => $user->email, '--reset-password' => true])->assertFailed();
        $this->assertSame('user', $user->fresh()->role);
    }
}
