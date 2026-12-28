<?php

namespace Tests\Feature;

use App\Http\Controllers\Periocular\PeriocularRegisterController;
use App\Models\PeriocularCredential;
use App\Models\User;
use App\Services\EcdsaVerifier;
use App\Services\PeriocularMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

/** One face, one account, checked with eyes that the browser code enrolled (tests/js/make-periocular-fixture.mjs). */
class PeriocularDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private const REFUSED = ['message' => 'Muka ini sudah terdaftar di akun lain. Hubungi admin.', 'duplicate_face' => true];

    /** @var array<string, array<string, mixed>> */
    private array $eyes;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->mock(EcdsaVerifier::class, fn (MockInterface $mock) => $mock->shouldReceive('verify')->andReturnTrue());
        $this->eyes = json_decode(gzdecode(file_get_contents(base_path('tests/Fixtures/periocular-eyes.json.gz'))), true);
    }

    public function test_a_face_that_has_an_account_cannot_be_enrolled_for_another(): void
    {
        $alice = User::factory()->create();
        $second = User::factory()->create();
        $this->enroll($alice, $this->eyes['alice'])->assertCreated();

        // Also refused in other light, while the first enrollment still waits for approval.
        foreach (['alice', 'aliceAgain'] as $scan) {
            $this->enroll($second, $this->eyes[$scan])->assertUnprocessable()->assertExactJson(self::REFUSED);
        }

        $this->assertDatabaseCount('periocular_credentials', 1);
        $this->assertDatabaseHas('auth_logs', ['user_id' => $second->id, 'detail' => 'duplicate_face', 'matched_user_id' => $alice->id]);

        // Only an admin sees whose account it is.
        $this->get('/account/security')->assertDontSee($alice->name)->assertDontSee($alice->nim);
        $admin = User::factory()->create();
        config(['auth.admin_emails' => [$admin->email]]);
        $this->actingAs($admin)->get('/admin/periokular')->assertSee("Mukanya cocok dengan akun {$alice->name}");
    }

    public function test_the_check_cannot_be_avoided_with_another_model_version(): void
    {
        $this->enroll(User::factory()->create(), $this->eyes['alice'])->assertCreated();

        $this->enroll(User::factory()->create(), $this->eyes['alice'], 'made-up-version')->assertJsonValidationErrors('model_version');
        $this->assertDatabaseCount('periocular_credentials', 1);
    }

    public function test_other_eyes_and_the_owners_own_eyes_can_be_enrolled(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $this->enroll($alice, $this->eyes['alice'])->assertCreated();
        $this->enroll($bob, $this->eyes['bob'])->assertCreated();
        $this->enroll($alice, $this->eyes['aliceAgain'])->assertCreated();

        $alice->periocularCredential()->delete();
        $this->enroll(User::factory()->create(), $this->eyes['alice'])->assertCreated();
    }

    public function test_the_compared_eyes_must_be_the_enrolled_ones(): void
    {
        $this->enroll(User::factory()->create(), $this->eyes['alice'])->assertCreated();
        $user = User::factory()->create();

        $this->enroll($user, ['projections' => $this->eyes['bob']['projections']] + $this->eyes['alice'])
            ->assertUnprocessable()
            ->assertJsonMissingPath('duplicate_face');
        $this->actingAs($user)->postJson('/periokular/register', ['projections' => ['x']])->assertJsonValidationErrors('projections.0');
        $this->assertDatabaseCount('periocular_credentials', 1);
    }

    public function test_an_extra_recording_cannot_be_of_someone_with_an_account(): void
    {
        $bob = User::factory()->create();
        $this->enroll(User::factory()->create(), $this->eyes['alice'])->assertCreated();
        $this->enroll($bob, $this->eyes['bob'])->assertCreated();

        $this->record($bob, $this->eyes['aliceInBobsAccount'])->assertUnprocessable()->assertExactJson(self::REFUSED);
        $this->record($bob, $this->eyes['bobsNewSession'])->assertCreated()->assertJsonPath('label', 'session-1');

        // Nobody else's eyes either, with or without an account.
        $this->record($bob, $this->eyes['strangerInBobsAccount'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Mata tidak cocok dengan akun ini.']);
        $this->assertCount(2, $bob->periocularCredential()->sole()->helper_data['templates']);

        $session = ['projections' => null] + $this->eyes['bobsNewSession'];
        $this->record($bob, $session)->assertJsonValidationErrors('projections');
    }

    public function test_a_learned_recording_is_checked_like_one_made_on_purpose(): void
    {
        $bob = User::factory()->create();
        $this->enroll(User::factory()->create(), $this->eyes['alice'])->assertCreated();
        $this->enroll($bob, $this->eyes['bob'])->assertCreated();

        $this->record($bob, ['projections' => null] + $this->eyes['strangerInBobsAccount'], 'adapt')->assertJsonValidationErrors('projections');
        $this->record($bob, ['projections' => $this->eyes['bob']['projections']] + $this->eyes['strangerInBobsAccount'], 'adapt')->assertUnprocessable();
        $this->record($bob, $this->eyes['strangerInBobsAccount'], 'adapt')->assertExactJson(['message' => 'Mata tidak cocok dengan akun ini.']);
        $this->record($bob, $this->eyes['aliceInBobsAccount'], 'adapt')->assertExactJson(self::REFUSED);
        $this->assertCount(1, $bob->periocularCredential()->sole()->helper_data['templates']);

        $this->record($bob, $this->eyes['bobsNewSession'], 'adapt')->assertCreated()->assertJsonPath('label', 'adapt-1');
    }

    public function test_an_enrollment_that_was_never_approved_does_not_keep_the_owner_out(): void
    {
        $this->enroll(User::factory()->create(), $this->eyes['alice'])->assertCreated();
        $owner = User::factory()->create();

        $this->enroll($owner, $this->eyes['aliceAgain'])->assertExactJson(self::REFUSED);
        $this->travel(PeriocularCredential::APPROVAL_CODE_MINUTES + 1)->minutes();
        $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
        $this->enroll($owner, $this->eyes['aliceAgain'])->assertCreated();
    }

    public function test_an_admin_is_told_about_eyes_that_only_look_alike(): void
    {
        [$alice, $second, $bob] = User::factory()->count(3)->create()->all();
        $this->enroll($alice, $this->eyes['alice'])->assertCreated();
        $this->enroll($bob, $this->eyes['bob'])->assertCreated();
        $this->assertNull($bob->periocularCredential->similar_user_id);

        // Too different to refuse, and the person enrolling is not told.
        $this->enroll($second, $this->eyes['aliceBarely'])->assertCreated()->assertExactJson(['message' => 'Biometrik periokular berhasil didaftarkan.', 'active' => false]);
        $this->get('/account/security')->assertDontSee($alice->name);

        $admin = User::factory()->create();
        config(['auth.admin_emails' => [$admin->email]]);
        $this->actingAs($admin)->get('/admin/periokular')->assertSee("Matanya mirip akun {$alice->name} (NIM {$alice->nim})");
    }

    public function test_two_people_cannot_share_one_account(): void
    {
        $user = User::factory()->create();
        $matcher = app(PeriocularMatcher::class);
        $this->assertTrue($matcher->areOnePerson([$this->eyes['alice']['projections'], $this->eyes['aliceAgain']['projections']]));
        $this->assertTrue($matcher->areOnePerson([$this->eyes['alice']['projections']]));

        // Both templates lock Bob's secret, but one was made from Alice's eyes.
        $helper = $this->eyes['bob']['helper'];
        $helper['templates'][] = ['label' => 'no-glasses'] + $this->eyes['aliceInBobsAccount']['template'];
        $this->actingAs($user)->postJson('/periokular/register/options')->assertOk();
        $this->postJson('/periokular/register', [
            'public_key' => '04'.str_repeat('ab', 64),
            'signature' => str_repeat('ab', 64),
            'model_version' => PeriocularMatcher::MODEL_VERSION,
            'helper_data' => $helper,
            'projections' => [$this->eyes['bob']['projections'], $this->eyes['aliceInBobsAccount']['projections']],
        ])->assertUnprocessable()->assertJsonPath('message', 'Rekaman pakai dan tanpa kacamata tidak terlihat seperti orang yang sama. Ulangi di tempat yang terang.');

        $this->assertDatabaseCount('periocular_credentials', 0);
        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'detail' => 'different_people']);
    }

    public function test_accounts_that_shared_a_face_before_the_rule_can_only_keep_one(): void
    {
        [$first, $second, $reviewed] = User::factory()->count(3)->create(['password' => 'password'])->all();
        $this->enroll($first, $this->eyes['alice'])->assertCreated();
        $credential = PeriocularCredential::sole();
        $credential->replicate()->forceFill(['user_id' => $second->id])->save();
        PeriocularCredential::query()->update(['approved_at' => now(), 'approval_code' => null, 'approval_code_expires_at' => null]);
        $approved = $credential->replicate()->forceFill([
            'user_id' => $reviewed->id, 'model_version' => 'other', 'approved_at' => now(), 'approved_by' => $first->id,
        ]);
        $approved->save();

        $migration = require glob(database_path('migrations/*_withdraw_periocular_enrollments_no_admin_approved.php'))[0];
        $migration->up();

        $this->assertTrue($approved->refresh()->isApproved());
        auth()->logout();
        foreach ([$first, $second] as $user) {
            $this->postJson('/periokular/login/options', ['email' => $user->email, 'password' => 'password'])
                ->assertUnprocessable()
                ->assertJsonPath('message', 'Pendaftaran matamu belum disetujui admin. Masuk dengan password, lalu daftar ulang mata di depan admin.');
        }

        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->enroll($second, $this->eyes['aliceAgain'])->assertSuccessful();
        $this->enroll($first, $this->eyes['alice'])->assertUnprocessable()->assertExactJson(self::REFUSED);
    }

    public function test_the_eyes_are_not_stored(): void
    {
        $this->enroll(User::factory()->create(), $this->eyes['alice'])->assertCreated();

        $stored = json_encode([PeriocularCredential::sole()->getAttributes(), DB::table('auth_logs')->get()]);
        $this->assertStringNotContainsString(substr($this->eyes['alice']['projections'], 0, 40), stripslashes($stored));
        $this->assertTrue(cache()->lock(PeriocularRegisterController::LOCK)->get(), 'the lock is released');
    }

    /**
     * @param  array{helper: array<string, mixed>, projections: string}  $eyes
     */
    private function enroll(User $user, array $eyes, string $modelVersion = PeriocularMatcher::MODEL_VERSION): TestResponse
    {
        $this->actingAs($user)->postJson('/periokular/register/options')->assertOk();

        return $this->postJson('/periokular/register', [
            'public_key' => '04'.str_repeat('ab', 64),
            'signature' => str_repeat('ab', 64),
            'model_version' => $modelVersion,
            'helper_data' => $eyes['helper'],
            'projections' => [$eyes['projections']],
        ]);
    }

    /**
     * @param  array{template: array<string, mixed>, projections: ?string}  $eyes
     */
    private function record(User $user, array $eyes, string $kind = 'session'): TestResponse
    {
        $this->actingAs($user)->postJson('/periokular/templates/options')->assertOk();

        return $this->postJson('/periokular/templates', [
            'kind' => $kind,
            'template' => $eyes['template'],
            'signature' => str_repeat('ab', 64),
            ...($eyes['projections'] === null ? [] : ['projections' => [$eyes['projections']]]),
        ]);
    }
}
