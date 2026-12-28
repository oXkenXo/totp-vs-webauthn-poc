<?php

namespace Tests\Feature;

use App\Models\PeriocularCredential;
use App\Models\User;
use App\Services\PeriocularMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PeriocularReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->admin = User::factory()->create(['email' => 'admin@example.com']);
        config(['auth.admin_emails' => ['admin@example.com']]);
    }

    public function test_only_a_listed_admin_with_a_recent_password_can_review(): void
    {
        $credential = $this->pendingCredential();

        $this->get('/admin/periokular')->assertRedirect(route('login'));

        foreach ([$credential->user, User::factory()->create(['email' => 'admin@example.com.test'])] as $user) {
            $this->actingAs($user)->get('/admin/periokular')->assertForbidden();
            $this->post(route('admin.periocular.approve', $credential), ['code' => '012345'])->assertForbidden();
            $this->delete(route('admin.periocular.destroy', $credential))->assertForbidden();
            $this->post(route('admin.periocular.test-link.store'))->assertForbidden()->assertSessionMissing('test_link');
            $this->get('/dashboard')->assertDontSee('Persetujuan Mata');
        }

        $this->actingAs($this->admin)->get('/dashboard')->assertSee('Persetujuan Mata');
        $this->withSession(['auth.password_confirmed_at' => 0])->get('/admin/periokular')->assertRedirect(route('password.confirm'));
        $this->assertFalse($credential->refresh()->isApproved());
    }

    public function test_pending_eyes_cannot_log_in_until_an_admin_enters_the_code(): void
    {
        $credential = $this->pendingCredential();
        $user = $credential->user;
        $login = ['email' => $user->email, 'password' => 'password'];

        $this->postJson('/periokular/login/options', $login)
            ->assertUnprocessable()
            ->assertJsonMissingPath('helper_data')
            ->assertJsonPath('message', 'Pendaftaran matamu masih menunggu persetujuan admin. Masuk dengan password dulu.');

        $this->actingAs($user)->get('/account/security')->assertSee('012345');
        $this->actingAs($this->admin)->get('/admin/periokular')->assertOk()->assertSee($user->nim)->assertDontSee('012345');

        $this->post(route('admin.periocular.approve', $credential), ['code' => '999999'])->assertSessionHasErrors('code');
        $this->assertFalse($credential->refresh()->isApproved());

        $this->post(route('admin.periocular.approve', $credential), ['code' => '012345'])->assertSessionHasNoErrors();
        $this->assertTrue($credential->refresh()->isApproved());
        $this->assertSame($this->admin->id, $credential->approved_by);
        $this->assertNull($credential->approval_code);
        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'method' => 'periocular-review', 'detail' => 'approved']);

        $this->post('/logout');
        $this->postJson('/periokular/login/options', $login)->assertOk()->assertJsonStructure(['challenge', 'helper_data']);
    }

    public function test_an_expired_code_is_refused(): void
    {
        $credential = $this->pendingCredential();
        $this->travel(PeriocularCredential::APPROVAL_CODE_MINUTES + 1)->minutes();

        $this->actingAs($credential->user)->get('/account/security')->assertDontSee('012345')->assertSee('Daftar ulang di depan admin');
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])
            ->post(route('admin.periocular.approve', $credential), ['code' => '012345'])
            ->assertSessionHasErrors('code');
        $this->assertFalse($credential->refresh()->isApproved());
    }

    public function test_an_admin_cannot_approve_their_own_eyes(): void
    {
        $credential = $this->pendingCredential($this->admin);

        $this->actingAs($this->admin)
            ->post(route('admin.periocular.approve', $credential), ['code' => '012345'])
            ->assertSessionHasErrors('code');
        $this->assertFalse($credential->refresh()->isApproved());
    }

    public function test_replaced_eyes_wait_for_approval_again(): void
    {
        $credential = $this->pendingCredential();
        $credential->update(['approved_at' => now(), 'approved_by' => $this->admin->id, 'approval_code' => null]);

        $credential->update(PeriocularCredential::awaitingApproval());

        $credential->refresh();
        $this->assertFalse($credential->isApproved());
        $this->assertNull($credential->approved_by);
        $this->assertTrue($credential->hasActiveApprovalCode());
        $this->assertMatchesRegularExpression('/^\d{6}$/', $credential->approval_code);
    }

    public function test_an_admin_can_reject_and_the_user_is_told(): void
    {
        $credential = $this->pendingCredential();

        $this->actingAs($this->admin)->delete(route('admin.periocular.destroy', $credential))->assertRedirect(route('admin.periocular.index'));

        $this->assertDatabaseEmpty('periocular_credentials');
        $this->assertDatabaseHas('auth_logs', ['user_id' => $credential->user_id, 'method' => 'periocular-review', 'detail' => 'rejected']);
        $this->actingAs($credential->user)->get('/account/security')->assertSee('ditolak atau dicabut admin');
    }

    public function test_an_admin_can_make_a_test_link_that_opens_a_test_session(): void
    {
        $this->actingAs($this->admin)->post(route('admin.periocular.test-link.store'))->assertRedirect(route('admin.periocular.index').'#link-uji');
        $link = session('test_link');

        $this->get('/admin/periokular')->assertOk()->assertSee($link);
        $this->get($link)->assertRedirect(route('periocular.login'))->assertCookie('periocular_test_session');
    }

    private function pendingCredential(?User $user = null): PeriocularCredential
    {
        return PeriocularCredential::create([
            'user_id' => ($user ?? User::factory()->create())->id,
            'public_key' => '04'.str_repeat('ab', 64),
            'helper_data' => ['salt' => str_repeat('0', 32), 'check' => str_repeat('0', 32), 'templates' => [['label' => 'default']]],
            'model_version' => PeriocularMatcher::MODEL_VERSION,
            ...PeriocularCredential::awaitingApproval(),
            'approval_code' => '012345',
        ]);
    }
}
