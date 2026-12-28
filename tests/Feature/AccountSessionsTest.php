<?php

namespace Tests\Feature;

use App\Models\PeriocularCredential;
use App\Models\User;
use App\Services\PeriocularDevice;
use App\Services\PeriocularMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccountSessionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['session.driver' => 'database']);
    }

    public function test_logging_out_other_devices_ends_their_sessions_and_trust_but_not_this_one(): void
    {
        $user = User::factory()->create(['password' => 'secret-password-123']);
        $credential = $this->enroll($user);
        $devices = app(PeriocularDevice::class);
        $lostPhone = $devices->cookie($user);
        $thisDevice = $devices->cookie($user);
        $this->otherSession('lost-phone', $user);
        $this->otherSession('someone-else', User::factory()->create());

        $this->post(route('login'), ['email' => $user->email, 'password' => 'secret-password-123']);
        $token = $user->fresh()->remember_token;
        $response = $this->withCookie($thisDevice->getName(), $thisDevice->getValue())
            ->delete(route('account.other-devices.destroy'))
            ->assertRedirect(route('account.security'));

        $this->assertDatabaseMissing('sessions', ['id' => 'lost-phone']);
        $this->assertDatabaseHas('sessions', ['id' => 'someone-else']);
        $this->assertNotSame($token, $user->fresh()->remember_token);
        $this->get(route('dashboard'))->assertOk();

        $this->assertSame(1, $credential->fresh()->device_version);
        $trusted = fn (string $cookie): bool => $devices->trustedId(Request::create('/', cookies: [$lostPhone->getName() => $cookie]), $user->fresh()) !== null;
        $this->assertFalse($trusted($lostPhone->getValue()));
        $this->assertTrue($trusted($response->getCookie($thisDevice->getName())->getValue()));
        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'method' => 'logout-others']);
    }

    public function test_a_session_left_open_cannot_log_out_the_owner(): void
    {
        $user = User::factory()->create();
        $this->otherSession('owner', $user);

        $this->actingAs($user)->delete(route('account.other-devices.destroy'))->assertRedirect(route('password.confirm'));
        $this->assertDatabaseHas('sessions', ['id' => 'owner']);
    }

    public function test_eyes_withdrawn_by_an_admin_end_the_users_sessions(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create();
        config(['auth.admin_emails' => [$admin->email]]);
        $this->otherSession('user', $user);

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('admin.periocular.destroy', $this->enroll($user)))
            ->assertRedirect(route('admin.periocular.index'));

        $this->assertDatabaseMissing('sessions', ['id' => 'user']);
    }

    private function enroll(User $user): PeriocularCredential
    {
        return PeriocularCredential::create([
            'user_id' => $user->id,
            'public_key' => '04'.str_repeat('ab', 64),
            'helper_data' => ['salt' => str_repeat('0', 32), 'check' => str_repeat('0', 32), 'templates' => [['label' => 'default']]],
            'model_version' => PeriocularMatcher::MODEL_VERSION,
            'approved_at' => now(),
        ]);
    }

    private function otherSession(string $id, User $user): void
    {
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
    }
}
