<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LoginSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_login_is_rate_limited_per_email(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['password' => 'secret-password-123']);

        foreach (range(1, 5) as $attempt) {
            $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong-password']);
        }

        $response = $this->post(route('login'), ['email' => $user->email, 'password' => 'secret-password-123']);

        $response->assertSessionHasErrors(['email' => 'Terlalu banyak percobaan. Coba lagi dalam 60 detik.']);
        $this->assertGuest();
    }

    public function test_an_unknown_email_costs_the_same_password_hashing_as_a_known_one(): void
    {
        $user = User::factory()->create();
        Hash::spy();
        Hash::shouldReceive('check')->once()->andReturnFalse();
        Hash::shouldReceive('make')->twice()->andReturn('x');

        foreach ([$user->email, 'nobody@example.com'] as $email) {
            $this->post(route('login'), ['email' => $email, 'password' => 'wrong-password'])
                ->assertSessionHasErrors(['email' => 'Email atau password salah.']);
        }

        $this->postJson('/periokular/login/options', ['email' => 'nobody@example.com', 'password' => 'wrong-password'])->assertUnprocessable();
    }

    public function test_an_email_is_one_account_whatever_its_capitals(): void
    {
        $account = ['name' => 'Budi', 'prodi' => 'TI', 'kelas' => 'A', 'password' => 'secret-password-123', 'password_confirmation' => 'secret-password-123'];

        $this->post(route('register'), ['nim' => '1', 'email' => 'Budi@Example.com'] + $account)->assertRedirect(route('dashboard'));
        $this->post(route('logout'));
        $this->post(route('register'), ['nim' => '2', 'email' => 'BUDI@example.com'] + $account)->assertSessionHasErrors('email');

        $this->assertSame('budi@example.com', User::sole()->email);
        $this->post(route('login'), ['email' => 'BUDI@example.com', 'password' => 'secret-password-123'])->assertRedirect(route('dashboard'));
    }

    public function test_old_emails_become_lowercase_unless_that_would_make_two_accounts_the_same(): void
    {
        $ids = User::factory()->count(3)->create()->modelKeys();

        foreach (['Ani@example.com', 'Budi@example.com', 'budi@example.com'] as $i => $email) {
            DB::table('users')->where('id', $ids[$i])->update(['email' => $email]);
        }

        (require database_path('migrations/2026_12_28_144227_lowercase_user_emails.php'))->up();

        $this->assertSame(['ani@example.com', 'Budi@example.com', 'budi@example.com'], User::orderBy('id')->pluck('email')->all());
        $this->assertSame($ids[1], User::findByEmail('Budi@example.com')->id);
        $this->assertSame($ids[2], User::findByEmail('BUDI@example.com')->id);

        config(['auth.admin_emails' => ['budi@example.com']]);
        $this->assertFalse(User::find($ids[1])->isAdmin());
    }

    public function test_an_admin_address_without_an_account_cannot_be_registered_by_anyone(): void
    {
        config(['auth.admin_emails' => ['kepala.lab@example.com']]);

        $this->post(route('register'), [
            'name' => 'A', 'nim' => '1', 'prodi' => 'TI', 'kelas' => 'A', 'email' => 'Kepala.Lab@example.com',
            'password' => 'secret-password-123', 'password_confirmation' => 'secret-password-123',
        ])->assertSessionHasErrors(['email' => 'The email has already been taken.']);
        $this->assertDatabaseEmpty('users');
    }

    public function test_guesses_elsewhere_do_not_stop_the_owner_from_confirming_the_password(): void
    {
        $user = User::factory()->create(['password' => 'secret-password-123']);
        $confirm = fn (string $session, string $password) => $this->withCookie(config('session.cookie'), $session)
            ->actingAs($user)
            ->post(route('password.confirm.store'), ['password' => $password]);

        foreach (range(1, 10) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])->post(route('login'), ['email' => $user->email, 'password' => 'wrong']);
        }

        // Someone at a stolen laptop is still limited, but only in that session.
        foreach (range(1, 10) as $i) {
            $confirm(str_repeat('a', 40), 'wrong')->assertSessionHasErrors(['password' => 'Password salah.']);
        }

        $confirm(str_repeat('a', 40), 'secret-password-123')->assertSessionHasErrors('password');
        $confirm(str_repeat('b', 40), 'secret-password-123')->assertSessionHasNoErrors();
    }

    public function test_other_sites_cannot_frame_the_pages(): void
    {
        $this->get(route('login'))
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");
    }

    public function test_passkey_login_is_rate_limited_with_a_json_message(): void
    {
        $this->freezeTime();

        foreach (range(1, 10) as $attempt) {
            $this->postJson(route('webauthn.login'), []);
        }

        $this->postJson(route('webauthn.login'), [])
            ->assertStatus(429)
            ->assertJson(['message' => 'Terlalu banyak percobaan. Coba lagi dalam 60 detik.']);
    }

    public function test_passkey_options_are_rate_limited_separately_from_passkey_login(): void
    {
        foreach (range(1, 10) as $attempt) {
            $this->postJson(route('webauthn.login.options'))->assertOk();
        }

        $this->postJson(route('webauthn.login.options'))->assertStatus(429);
        $this->postJson(route('webauthn.login'), [])->assertStatus(422);
    }

    public function test_totp_last_timestep_cannot_be_mass_assigned(): void
    {
        $user = User::factory()->create();

        $user->fill(['totp_last_timestep' => 999])->save();

        $this->assertNull($user->fresh()->totp_last_timestep);
    }

    public function test_passkey_options_require_user_verification(): void
    {
        $this->postJson(route('webauthn.login.options'))
            ->assertOk()
            ->assertJsonPath('userVerification', 'required');

        $this->actingAs(User::factory()->create())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->postJson(route('webauthn.register.options'))
            ->assertOk()
            ->assertJsonPath('authenticatorSelection.userVerification', 'required');
    }

    public function test_login_and_register_pages_warn_this_is_not_the_official_igracias(): void
    {
        $this->get(route('login'))->assertSee('Prototipe riset SecuLab, bukan iGracias resmi.');
        $this->get(route('register'))->assertSee('Prototipe riset SecuLab, bukan iGracias resmi.');
    }
}
