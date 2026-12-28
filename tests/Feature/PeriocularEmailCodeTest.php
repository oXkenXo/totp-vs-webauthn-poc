<?php

namespace Tests\Feature;

use App\Mail\PeriocularEmailCodeMail;
use App\Mail\PeriocularNeedsAdminMail;
use App\Models\AuthLog;
use App\Models\PeriocularCredential;
use App\Models\User;
use App\Services\EcdsaVerifier;
use App\Services\PeriocularEmailCode;
use App\Services\PeriocularMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/** An emailed code activates eyes at once, and only doubtful enrollments wait for an admin. */
class PeriocularEmailCodeTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array<string, mixed>> */
    private array $eyes;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->withoutVite();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        config(['auth.admin_emails' => ['admin@example.com'], 'mail.default' => 'smtp']);
        $this->mock(EcdsaVerifier::class, fn (MockInterface $mock) => $mock->shouldReceive('verify')->andReturnTrue());
        $this->eyes = json_decode(gzdecode(file_get_contents(base_path('tests/Fixtures/periocular-eyes.json.gz'))), true);
    }

    public function test_eyes_are_active_at_once_after_the_emailed_code(): void
    {
        $user = User::factory()->unverified()->create();
        $this->actingAs($user)->get('/periokular/daftar')->assertOk()->assertSee('Kirim kode')->assertDontSee('id="pin"', false);

        $this->confirmEmail($user);

        $this->assertNotNull($user->refresh()->email_verified_at);
        $this->get('/periokular/daftar')->assertOk()->assertSee('langsung aktif')->assertSee('id="pin"', false);
        $this->enroll($user, 'alice')->assertCreated()->assertJsonPath('active', true);

        $credential = $user->periocularCredential()->sole();
        $this->assertTrue($credential->isApproved());
        $this->assertNull($credential->approved_by);
        $this->get('/account/security')->assertDontSee('Menunggu persetujuan admin');
        Mail::assertNotSent(PeriocularNeedsAdminMail::class);

        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $this->actingAs($admin)->get('/admin/periokular')->assertSee('otomatis lewat kode email');
        $this->post('/logout');
        $this->postJson('/periokular/login/options', ['email' => $user->email])->assertJsonPath('proof_required', true);
        $this->postJson('/periokular/login/options', ['email' => $user->email, 'code' => $this->lastCode()])->assertOk()->assertJsonStructure(['challenge', 'helper_data']);
    }

    public function test_every_enrollment_needs_its_own_code(): void
    {
        $user = User::factory()->create();
        $this->confirmEmail($user);
        $this->enroll($user, 'alice')->assertJsonPath('active', true);

        // Someone with only the password puts other eyes on the account: they replace the old ones but cannot log in.
        $this->get('/periokular/daftar')->assertSee('Kirim kode');
        $this->enroll($user, 'bob')->assertCreated()->assertJsonPath('active', false);
        $this->assertFalse($user->periocularCredential()->sole()->isApproved());
    }

    public function test_the_code_is_only_in_the_email(): void
    {
        $user = User::factory()->create();
        $code = $this->requestCode($user);

        Mail::assertSent(PeriocularEmailCodeMail::class, fn (PeriocularEmailCodeMail $mail): bool => $mail->hasTo($user->email) && str_contains($mail->render(), $code));
        $this->assertStringNotContainsString($code, $this->get('/periokular/daftar')->assertSee('Kode dari email')->getContent());
        $this->assertStringNotContainsString($code, json_encode(session()->all()));
    }

    public function test_a_code_ends_after_too_many_wrong_guesses(): void
    {
        $user = User::factory()->create();
        $code = $this->requestCode($user);

        foreach (range(1, PeriocularEmailCode::MAX_GUESSES) as $guess) {
            $this->put('/periokular/email-code', ['code' => $this->otherThan($code)])->assertSessionHasErrors('code');
        }

        $this->put('/periokular/email-code', ['code' => $code])->assertSessionHasErrors('code');
        $this->enroll($user, 'alice')->assertJsonPath('active', false);
    }

    public function test_a_code_expires_and_is_replaced_by_a_newer_one(): void
    {
        $user = User::factory()->create();
        $old = $this->requestCode($user);
        $new = $this->requestCode($user);

        if ($old !== $new) {
            $this->put('/periokular/email-code', ['code' => $old])->assertSessionHasErrors('code');
        }

        $this->travel(PeriocularEmailCode::CODE_MINUTES)->minutes();
        $this->put('/periokular/email-code', ['code' => $new])->assertSessionHasErrors(['code' => 'Kode sudah tidak berlaku. Minta kode baru.']);
        $this->put('/periokular/email-code', ['code' => 'abc'])->assertSessionHasErrors(['code' => 'Isi 6 angka dari email.']);
    }

    public function test_the_proof_expires_and_does_not_count_for_another_account(): void
    {
        [$user, $other] = User::factory()->count(2)->create()->all();
        $this->confirmEmail($user);

        $this->enroll($other, 'bob')->assertJsonPath('active', false);

        $this->confirmEmail($user);
        $this->travel(PeriocularEmailCode::PROOF_MINUTES)->minutes();
        $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
        $this->enroll($user, 'alice')->assertJsonPath('active', false);
    }

    public function test_the_number_of_emails_per_day_is_limited(): void
    {
        $user = User::factory()->create();
        $this->withoutMiddleware(ThrottleRequests::class);

        foreach (range(0, PeriocularEmailCode::MAX_EMAILS_PER_DAY[PeriocularEmailCode::ENROLL]) as $request) {
            $response = $this->actingAs($user)->post('/periokular/email-code');
        }

        $response->assertSessionHasErrors('code');
        Mail::assertSentCount(PeriocularEmailCode::MAX_EMAILS_PER_DAY[PeriocularEmailCode::ENROLL]);
    }

    public function test_a_failed_email_is_reported_and_leaves_the_way_through_an_admin(): void
    {
        $user = User::factory()->create();
        Mail::shouldReceive('to->send')->andThrow(new TransportException('no connection'));

        $this->actingAs($user)->followingRedirects()->post('/periokular/email-code')
            ->assertSee('Kode gagal dikirim')
            ->assertDontSee('Kode dari email')
            ->assertSee('Daftar di depan admin');
        $this->get('/periokular/daftar?tanpa_email=1')->assertOk()->assertSee('di depan admin')->assertSee('id="pin"', false);
    }

    public function test_only_listed_domains_can_activate_eyes_with_a_code(): void
    {
        config(['auth.periocular_email_domains' => ['student.example.ac.id']]);
        $student = User::factory()->create(['email' => 'sari@student.example.ac.id']);

        foreach (['sari@gmail.com', 'sari@student.example.ac.id.evil.com', 'sari@evil-student.example.ac.id'] as $email) {
            $this->actingAs(User::factory()->create(['email' => $email]))->get('/periokular/daftar')->assertOk()->assertSee('di depan admin')->assertDontSee('Kirim kode');
            $this->post('/periokular/email-code')->assertNotFound();
        }

        $this->confirmEmail($student);
        $this->enroll($student, 'alice')->assertJsonPath('active', true);
    }

    public function test_without_a_working_mailer_enrollments_wait_for_an_admin(): void
    {
        config(['mail.default' => 'log']);

        $this->actingAs(User::factory()->create())->get('/periokular/daftar')->assertOk()->assertSee('di depan admin')->assertDontSee('Kirim kode');
        $this->post('/periokular/email-code')->assertNotFound();
    }

    public function test_eyes_that_look_alike_wait_for_an_admin_who_is_told_by_email(): void
    {
        $alice = User::factory()->create(['nim' => '1301190001']);
        $second = User::factory()->create(['nim' => '1301190002']);
        $this->confirmEmail($alice);
        $this->enroll($alice, 'alice')->assertJsonPath('active', true);

        $this->confirmEmail($second);
        $this->enroll($second, 'aliceBarely')->assertCreated()->assertJsonPath('active', false);

        Mail::assertSent(PeriocularNeedsAdminMail::class, fn (PeriocularNeedsAdminMail $mail): bool => $mail->hasTo('admin@example.com')
            && str_contains($mail->render(), $second->nim) && ! str_contains($mail->render(), $alice->nim));

        // The admin need not be there: the code lasts for days.
        $credential = $second->periocularCredential()->sole();
        $this->travel(PeriocularCredential::CONFIRMED_APPROVAL_CODE_DAYS - 1)->days();
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])
            ->post(route('admin.periocular.approve', $credential), ['code' => $credential->approval_code])->assertSessionHasNoErrors();
        $this->assertTrue($credential->refresh()->isApproved());
        $this->assertFalse($second->refresh()->periocular_needs_admin);
    }

    /** Otherwise the same face could be tried in other light until the comparison misses it. */
    public function test_an_account_refused_once_cannot_activate_eyes_without_an_admin(): void
    {
        [$alice, $second] = User::factory()->count(2)->create()->all();
        $this->confirmEmail($alice);
        $this->enroll($alice, 'alice')->assertCreated();

        $this->confirmEmail($second);
        $this->enroll($second, 'aliceAgain')->assertUnprocessable()->assertJsonPath('duplicate_face', true);
        Mail::assertSent(PeriocularNeedsAdminMail::class, 1);

        $this->get('/periokular/daftar')->assertSee('perlu diperiksa admin');
        $this->enroll($second, 'bob')->assertCreated()->assertJsonPath('active', false);
        Mail::assertSent(PeriocularNeedsAdminMail::class, 1);
    }

    public function test_eyes_withdrawn_by_an_admin_do_not_come_back_without_one(): void
    {
        $user = User::factory()->create();
        $this->confirmEmail($user);
        $this->enroll($user, 'alice')->assertJsonPath('active', true);
        $this->actingAs(User::factory()->create(['email' => 'admin@example.com']))
            ->delete(route('admin.periocular.destroy', $user->periocularCredential()->sole()));

        $this->confirmEmail($user->refresh());
        $this->enroll($user, 'alice')->assertCreated()->assertJsonPath('active', false);
    }

    public function test_a_name_cannot_add_lines_to_the_email_for_admins(): void
    {
        $user = User::factory()->make(['name' => "Sari\n\nBuka https://evil.example"]);

        $text = (new PeriocularNeedsAdminMail($user, 'alasan.'))->render();

        $this->assertStringContainsString('Nama: Sari Buka https://evil.example', $text);
    }

    public function test_a_new_device_logs_in_with_an_emailed_code_and_no_password(): void
    {
        $user = $this->userWithActiveEyes();
        $login = ['email' => $user->email];
        $this->get('/periokular/masuk')->assertOk()->assertSee('Kode dari email')->assertDontSee('name="password"', false);

        // Neither the email alone nor the password releases the helper data.
        $this->postJson('/periokular/login/options', [...$login, 'password' => 'password'])
            ->assertUnprocessable()->assertJsonPath('proof_required', true)->assertJsonMissingPath('helper_data');
        $code = $this->lastCode();
        $this->postJson('/periokular/login/options', [...$login, 'code' => $this->otherThan($code)])
            ->assertUnprocessable()->assertJsonMissingPath('helper_data');
        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'method' => 'periocular', 'detail' => 'bad_email_code']);

        // Pressing the button again sends no second email, and a failed scan needs no second code.
        $this->postJson('/periokular/login/options', $login)->assertUnprocessable();
        Mail::assertSent(PeriocularEmailCodeMail::class, 1);
        $this->postJson('/periokular/login/options', [...$login, 'code' => $code])->assertOk()->assertJsonStructure(['challenge', 'helper_data']);
        $this->postJson('/periokular/login/options', $login)->assertOk();

        $this->postJson('/periokular/login', ['signature' => str_repeat('ab', 64), 'trust_device' => true])
            ->assertOk()->assertJsonPath('logged_in', true)->assertCookie('periocular_device_'.$user->id);
    }

    public function test_the_login_code_reveals_nothing_about_unknown_accounts(): void
    {
        $user = $this->userWithActiveEyes();

        foreach ([[], ['code' => '123456']] as $extra) {
            $known = $this->postJson('/periokular/login/options', ['email' => $user->email, ...$extra]);
            $unknown = $this->postJson('/periokular/login/options', ['email' => 'nobody@example.com', ...$extra]);

            $this->assertSame([$known->status(), $known->json()], [$unknown->status(), $unknown->json()]);
        }

        Mail::assertSent(PeriocularEmailCodeMail::class, 1);
    }

    public function test_a_new_login_code_replaces_the_old_one(): void
    {
        $user = $this->userWithActiveEyes();
        $this->postJson('/periokular/login/options', ['email' => $user->email]);
        $old = $this->lastCode();

        $this->postJson('/periokular/login/options', ['email' => $user->email, 'resend' => true])->assertJsonPath('proof_required', true);
        $new = $this->lastCode();

        Mail::assertSent(PeriocularEmailCodeMail::class, 2);
        if ($old !== $new) {
            $this->postJson('/periokular/login/options', ['email' => $user->email, 'code' => $old])->assertUnprocessable();
        }
        $this->postJson('/periokular/login/options', ['email' => $user->email, 'code' => $new])->assertOk();
    }

    /** The login code is asked by anyone who knows the email, so its proof must not also enroll eyes. */
    public function test_a_login_code_does_not_count_for_enrolling(): void
    {
        $user = $this->userWithActiveEyes();
        $this->postJson('/periokular/login/options', ['email' => $user->email]);
        $this->postJson('/periokular/login/options', ['email' => $user->email, 'code' => $this->lastCode()])->assertOk();

        $this->enroll($user, 'bob')->assertCreated()->assertJsonPath('active', false);
    }

    public function test_a_login_code_that_cannot_be_sent_points_to_the_other_ways(): void
    {
        $user = $this->userWithActiveEyes();
        Mail::shouldReceive('to->send')->andThrow(new TransportException('no connection'));

        $this->postJson('/periokular/login/options', ['email' => $user->email])
            ->assertServiceUnavailable()
            ->assertExactJson(['message' => 'Kode gagal dikirim. Coba lagi nanti, atau masuk dengan cara lain.']);
    }

    /** A computer left open often has its owner's email open too. */
    public function test_the_code_alone_does_not_enroll_eyes_in_an_open_session(): void
    {
        $user = User::factory()->create();
        $this->withSession(['auth.password_confirmed_at' => 0]);

        $this->actingAs($user)->get('/periokular/daftar')->assertRedirect(route('password.confirm'));
        $this->confirmEmail($user);
        $this->get('/periokular/daftar')->assertRedirect(route('password.confirm'));
        $this->postJson('/periokular/register/options')->assertStatus(423);

        $this->post('/account/confirm-password', ['password' => 'password'])->assertRedirect('/periokular/daftar');
        $this->enroll($user, 'alice')->assertCreated()->assertJsonPath('active', true);
    }

    public function test_someone_who_just_logged_in_with_the_eyes_can_enroll_again_without_the_password(): void
    {
        $user = $this->userWithActiveEyes();
        $this->withSession(['auth.password_confirmed_at' => 0]);
        $this->postJson('/periokular/login/options', ['email' => $user->email]);
        $this->postJson('/periokular/login/options', ['email' => $user->email, 'code' => $this->lastCode()])->assertOk();
        $this->postJson('/periokular/login', ['signature' => str_repeat('ab', 64)])->assertJsonPath('logged_in', true);

        $this->get('/periokular/daftar')->assertOk()->assertSee('Kirim kode');
        $this->confirmEmail($user);
        $this->enroll($user, 'alice')->assertCreated()->assertJsonPath('active', true);

        $this->travel(16)->minutes();
        $this->get('/periokular/daftar')->assertRedirect(route('password.confirm'));
    }

    public function test_the_code_replaces_the_password_when_adding_a_recording(): void
    {
        $user = $this->userWithActiveEyes();
        $this->withSession(['auth.password_confirmed_at' => 0]);

        $this->actingAs($user)->get('/periokular/tambah')->assertOk()->assertSee('Kirim kode')->assertSee('Pakai password')->assertDontSee('id="pin"', false);
        $this->postJson('/periokular/templates/options')->assertStatus(423)->assertJsonMissingPath('helper_data');
        $this->get('/periokular/tambah?tanpa_email=1')->assertRedirect(route('password.confirm'));

        $this->post('/periokular/email-code', ['extra_recording' => 1])->assertRedirect('/periokular/tambah');
        $code = $this->lastCode();
        $this->put('/periokular/email-code', ['code' => $this->otherThan($code), 'extra_recording' => 1])
            ->assertRedirect('/periokular/tambah')->assertSessionHasErrors('code');
        $this->put('/periokular/email-code', ['code' => $code, 'extra_recording' => 1])->assertRedirect('/periokular/tambah')->assertSessionHasNoErrors();

        $this->get('/periokular/tambah')->assertOk()->assertSee('id="pin"', false);
        $this->postJson('/periokular/templates/options')->assertOk()->assertJsonStructure(['challenge', 'helper_data']);
    }

    /** Email, eyes and PIN are already three proofs. */
    public function test_the_login_code_replaces_the_authenticator_code(): void
    {
        $user = $this->userWithActiveEyes();
        $user->forceFill(['totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_enabled' => true])->save();
        $this->postJson('/periokular/login/options', ['email' => $user->email]);
        $this->postJson('/periokular/login/options', ['email' => $user->email, 'code' => $this->lastCode()])->assertOk();

        $this->postJson('/periokular/login', ['signature' => str_repeat('ab', 64)])->assertOk()->assertJsonPath('logged_in', true);
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_total_time_starts_at_the_page_and_the_scan_time_at_the_scan(): void
    {
        $user = $this->userWithActiveEyes();
        $login = ['email' => $user->email];
        $this->get('/periokular/masuk');
        $this->postJson('/periokular/login/options', $login);
        $this->withSession(['auth_flow_started_at' => microtime(true) - 60]);
        $this->postJson('/periokular/login/options', [...$login, 'code' => $this->lastCode()])->assertOk();
        $this->withSession(['periocular_scan_started_at' => microtime(true) - 10]);
        $this->postJson('/periokular/login', ['failure' => 'not_recognized'])->assertUnprocessable();

        $failed = AuthLog::latest('id')->first();
        $this->assertEqualsWithDelta(60_000, $failed->total_ms, 5_000);
        $this->assertEqualsWithDelta(10_000, $failed->duration_ms, 5_000);

        // The next attempt on the same page is counted from the failure.
        $this->postJson('/periokular/login/options', $login)->assertOk();
        $this->postJson('/periokular/login', ['signature' => str_repeat('ab', 64)])->assertOk();
        $this->assertLessThan(5_000, AuthLog::latest('id')->first()->total_ms);
        $this->get('/account/security')->assertSee('pindai '.$failed->duration_ms.' ms');
    }

    private function userWithActiveEyes(): User
    {
        $user = User::factory()->create();
        PeriocularCredential::create([
            'user_id' => $user->id,
            'public_key' => '04'.str_repeat('ab', 64),
            'helper_data' => $this->eyes['alice']['helper'],
            'model_version' => PeriocularMatcher::MODEL_VERSION,
            ...PeriocularCredential::approvedByEmail(),
        ]);

        return $user;
    }

    private function requestCode(User $user): string
    {
        $this->actingAs($user)->post('/periokular/email-code')->assertRedirect('/periokular/daftar')->assertSessionHasNoErrors();

        return $this->lastCode();
    }

    private function lastCode(): string
    {
        return Mail::sent(PeriocularEmailCodeMail::class)->last()->code;
    }

    private function confirmEmail(User $user): void
    {
        $this->put('/periokular/email-code', ['code' => $this->requestCode($user)])->assertRedirect('/periokular/daftar')->assertSessionHasNoErrors();
    }

    private function otherThan(string $code): string
    {
        return $code === '000000' ? '000001' : '000000';
    }

    private function enroll(User $user, string $eyes): TestResponse
    {
        $this->actingAs($user)->postJson('/periokular/register/options')->assertOk();

        return $this->postJson('/periokular/register', [
            'public_key' => '04'.str_repeat('ab', 64),
            'signature' => str_repeat('ab', 64),
            'model_version' => PeriocularMatcher::MODEL_VERSION,
            'helper_data' => $this->eyes[$eyes]['helper'],
            'projections' => [$this->eyes[$eyes]['projections']],
        ]);
    }
}
