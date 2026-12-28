<?php

namespace Tests\Feature;

use App\Models\AuthLog;
use App\Models\PeriocularCredential;
use App\Models\User;
use App\Services\PeriocularDevice;
use App\Services\PeriocularMatcher;
use App\Services\PeriocularTemplates;
use App\Services\PeriocularTestSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * The browser-side biometrics are covered by tests/js/periocular-crypto.test.mjs; here the
 * browser is played by OpenSSL keys, to test what the server accepts and rejects.
 */
class PeriocularAuthTest extends TestCase
{
    use RefreshDatabase;

    /** One template as enroll() in resources/js/periocular/fuzzy-extractor.js produces, with the smallest allowed secret. */
    private const TEMPLATE = [
        'label' => 'default',
        'scheme' => 'simhash-hadamard-rs-v3',
        'projectionSeed' => 20261119,
        'projectionCount' => 128,
        'secretBits' => 64,
        'codeLength' => 64,
        'indices' => [
            0, 2, 4, 6, 8, 10, 12, 14, 16, 18, 20, 22, 24, 26, 28, 30,
            32, 34, 36, 38, 40, 42, 44, 46, 48, 50, 52, 54, 56, 58, 60, 62,
            64, 66, 68, 70, 72, 74, 76, 78, 80, 82, 84, 86, 88, 90, 92, 94,
            96, 98, 100, 102, 104, 106, 108, 110, 112, 114, 116, 118, 120, 122, 124, 126,
        ],
        'commitment' => 'a1b2c3d4e5f60718',
    ];

    private const HELPER = [
        'salt' => '00112233445566778899aabbccddeeff',
        'check' => '0123456789abcdef0123456789abcdef',
        'templates' => [self::TEMPLATE],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->withSession(['auth.password_confirmed_at' => time()]);

        // The templates here are too small to decode; PeriocularDuplicateTest compares real ones.
        $this->mock(PeriocularMatcher::class, function (MockInterface $mock): void {
            $mock->shouldReceive('belongTogether')->andReturnTrue();
            $mock->shouldReceive('findOtherAccount')->andReturnNull();
            $mock->shouldReceive('openAccount')->andReturnTrue();
            $mock->shouldReceive('areOnePerson')->andReturnTrue();
            $mock->shouldReceive('findSimilarAccount')->andReturnNull();
        });
    }

    public function test_guests_cannot_register_a_periocular_credential(): void
    {
        $this->postJson('/periokular/register/options')->assertUnauthorized();
    }

    public function test_user_registers_with_a_signature_from_the_matching_key(): void
    {
        $user = User::factory()->create();
        $key = $this->newKey();

        $challenge = $this->actingAs($user)->postJson('/periokular/register/options')->assertOk()->json('challenge');

        $this->postJson('/periokular/register', [
            'public_key' => $key['public_hex'],
            'signature' => $this->sign($key, $this->message('register', $challenge)),
            'model_version' => PeriocularMatcher::MODEL_VERSION,
            'helper_data' => self::HELPER,
            'projections' => [self::blankProjections()],
        ])->assertCreated();

        $this->assertDatabaseHas('periocular_credentials', ['user_id' => $user->id, 'public_key' => $key['public_hex']]);
        $this->assertEquals(self::HELPER, $user->periocularCredential->helper_data);
        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'method' => 'periocular-register', 'status' => 'success']);
    }

    public function test_registration_rejects_inconsistent_helper_data(): void
    {
        $user = User::factory()->create();
        $key = $this->newKey();
        $challenge = $this->actingAs($user)->postJson('/periokular/register/options')->json('challenge');

        $this->postJson('/periokular/register', [
            'public_key' => $key['public_hex'],
            'signature' => $this->sign($key, $this->message('register', $challenge)),
            'model_version' => PeriocularMatcher::MODEL_VERSION,
            'helper_data' => ['templates' => [['indices' => [0, 1, 2]] + self::TEMPLATE]] + self::HELPER,
            'projections' => [self::blankProjections()],
        ])->assertUnprocessable();

        $this->assertDatabaseCount('periocular_credentials', 0);
    }

    public function test_user_registers_with_and_without_glasses_as_two_templates(): void
    {
        $user = User::factory()->create();
        $key = $this->newKey();
        $helper = ['templates' => [
            ['label' => 'glasses'] + self::TEMPLATE,
            ['label' => 'no-glasses', 'commitment' => '0f1e2d3c4b5a6978'] + self::TEMPLATE,
        ]] + self::HELPER;
        $challenge = $this->actingAs($user)->postJson('/periokular/register/options')->json('challenge');

        $this->postJson('/periokular/register', [
            'public_key' => $key['public_hex'],
            'signature' => $this->sign($key, $this->message('register', $challenge)),
            'model_version' => PeriocularMatcher::MODEL_VERSION,
            'helper_data' => $helper,
            'projections' => [self::blankProjections()],
        ])->assertCreated();

        $this->assertEquals($helper, $user->periocularCredential->helper_data);
        $this->assertDatabaseHas('auth_logs', ['method' => 'periocular-register', 'detail' => 'templates:glasses+no-glasses']);
    }

    public function test_two_templates_of_the_real_size_are_accepted_and_kept_complete(): void
    {
        $user = User::factory()->create();
        $key = $this->newKey();
        // What the browser sends: 4096 of the 8192 hyperplanes, the highest ones being the longest to write.
        $template = [
            'projectionCount' => 8192,
            'secretBits' => 128,
            'codeLength' => 4096,
            'indices' => range(4096, 8191),
            'commitment' => str_repeat('a5', 512),
        ] + self::TEMPLATE;
        $helper = ['templates' => [['label' => 'glasses'] + $template, ['label' => 'no-glasses'] + $template]] + self::HELPER;
        $challenge = $this->actingAs($user)->postJson('/periokular/register/options')->json('challenge');

        $this->postJson('/periokular/register', [
            'public_key' => $key['public_hex'],
            'signature' => $this->sign($key, $this->message('register', $challenge)),
            'model_version' => PeriocularMatcher::MODEL_VERSION,
            'helper_data' => $helper,
            'projections' => [self::blankProjections()],
        ])->assertCreated();

        $this->assertEquals($helper, $user->periocularCredential->helper_data);
    }

    /**
     * @return iterable<string, array{array}>
     */
    public static function invalidTemplateSets(): iterable
    {
        yield 'secrets of different length' => [[
            ['label' => 'glasses'] + self::TEMPLATE,
            ['label' => 'no-glasses', 'secretBits' => 72, 'codeLength' => 72, 'indices' => range(0, 71), 'commitment' => str_repeat('ab', 9)] + self::TEMPLATE,
        ]];
        yield 'duplicate labels' => [[self::TEMPLATE, self::TEMPLATE]];
        yield 'more than two conditions' => [[
            ['label' => 'a'] + self::TEMPLATE,
            ['label' => 'b'] + self::TEMPLATE,
            ['label' => 'c'] + self::TEMPLATE,
        ]];
        yield 'no templates' => [[]];
        yield 'a label reserved for learned templates' => [[['label' => 'adapt-1'] + self::TEMPLATE]];
        yield 'a label reserved for added sessions' => [[['label' => 'session-1'] + self::TEMPLATE]];
    }

    public function test_a_login_in_a_new_condition_adds_a_learned_template_signed_with_the_key(): void
    {
        [$user, $key] = $this->enrolledUser();
        $learned = ['commitment' => 'ffeeddccbbaa9988'] + array_diff_key(self::TEMPLATE, ['label' => true]);

        $this->actingAs($user)->postJson('/periokular/templates', $this->adaptPayload($key, $learned))->assertCreated()->assertJson(['label' => 'adapt-1']);

        $labels = array_column($user->periocularCredential->fresh()->helper_data['templates'], 'label');
        $this->assertSame(['default', 'adapt-1'], $labels);
        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'method' => 'periocular-adapt', 'status' => 'success', 'detail' => 'template:adapt-1']);
    }

    public function test_a_template_changed_after_signing_is_rejected(): void
    {
        [$user, $key] = $this->enrolledUser();
        $signed = array_diff_key(self::TEMPLATE, ['label' => true]);
        $payload = $this->actingAs($user)->adaptPayload($key, $signed);
        $payload['template']['commitment'] = '0000000000000000';

        $this->postJson('/periokular/templates', $payload)->assertUnprocessable();

        $this->assertCount(1, $user->periocularCredential->fresh()->helper_data['templates']);
        $this->assertDatabaseHas('auth_logs', ['method' => 'periocular-adapt', 'status' => 'failed', 'detail' => 'bad_signature']);
    }

    public function test_a_full_account_replaces_its_oldest_learned_template_but_never_an_enrolled_one(): void
    {
        [$user, $key] = $this->enrolledUser();
        $content = array_diff_key(self::TEMPLATE, ['label' => true]);

        foreach (['adapt-1', 'adapt-2', 'adapt-3'] as $expected) {
            $this->actingAs($user)->postJson('/periokular/templates', $this->adaptPayload($key, $content))->assertJson(['label' => $expected]);
        }

        $this->postJson('/periokular/templates', $this->adaptPayload($key, $content))
            ->assertCreated()
            ->assertJson(['label' => 'adapt-4', 'replaced' => 'adapt-1']);

        $labels = array_column($user->periocularCredential->fresh()->helper_data['templates'], 'label');
        $this->assertSame(['default', 'adapt-2', 'adapt-3', 'adapt-4'], $labels);
    }

    public function test_recorded_sessions_replace_learned_templates_but_are_never_replaced(): void
    {
        [$user, $key] = $this->enrolledUser();
        $content = array_diff_key(self::TEMPLATE, ['label' => true]);
        $add = fn (string $kind) => $this->actingAs($user)->postJson('/periokular/templates', $this->adaptPayload($key, $content, $kind));

        $add('session')->assertCreated()->assertJson(['label' => 'session-1', 'replaced' => null, 'remaining' => 2]);
        $add('adapt')->assertCreated()->assertJson(['label' => 'adapt-1', 'remaining' => 2]);
        $add('adapt')->assertCreated()->assertJson(['label' => 'adapt-2', 'remaining' => 2]);
        $add('session')->assertCreated()->assertJson(['label' => 'session-2', 'replaced' => 'adapt-1', 'remaining' => 1]);
        $add('session')->assertCreated()->assertJson(['label' => 'session-3', 'replaced' => 'adapt-2', 'remaining' => 0]);
        $add('session')->assertConflict();
        $add('adapt')->assertConflict();

        $credential = $user->periocularCredential->fresh();
        $this->assertSame(['default', 'session-1', 'session-2', 'session-3'], array_column($credential->helper_data['templates'], 'label'));
        $this->assertSame('satu kondisi, 3 rekaman tambahan', $credential->conditionsDescription());
    }

    public function test_an_unknown_kind_of_template_is_rejected(): void
    {
        [$user, $key] = $this->enrolledUser();
        $content = array_diff_key(self::TEMPLATE, ['label' => true]);

        $this->actingAs($user)
            ->postJson('/periokular/templates', $this->adaptPayload($key, $content, 'default'))
            ->assertJsonValidationErrorFor('kind');
    }

    public function test_the_add_session_page_and_its_options_need_an_enrollment(): void
    {
        [$user] = $this->enrolledUser();

        $this->get('/periokular/tambah')->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get('/periokular/tambah')->assertRedirect(route('periocular.register'));
        $this->actingAs($user)->get('/periokular/tambah')->assertOk()->assertSee('masih bisa menambah 3 rekaman');
        $this->postJson('/periokular/templates/options')
            ->assertOk()
            ->assertJson(['helper_data' => self::HELPER, 'model_version' => PeriocularMatcher::MODEL_VERSION]);
    }

    public function test_a_session_left_open_does_not_get_the_helper_data(): void
    {
        [$user, $key] = $this->enrolledUser();
        $this->withSession(['auth.password_confirmed_at' => 0]);

        $this->actingAs($user)->postJson('/periokular/templates/options')->assertStatus(423)->assertJsonMissingPath('helper_data');
        $this->get('/periokular/tambah')->assertRedirect(route('password.confirm'));

        // Right after the eyes opened the account it may, so the login's scan can be learned, but not for long.
        $this->post('/logout');
        $this->attemptLogin($user, $key)->assertOk();
        $this->postJson('/periokular/templates/options')->assertOk()->assertJsonPath('helper_data', self::HELPER);
        $this->travel(16)->minutes();
        $this->postJson('/periokular/templates/options')->assertStatus(423);
    }

    public function test_guests_cannot_add_templates(): void
    {
        $this->postJson('/periokular/templates/options')->assertUnauthorized();
        $this->postJson('/periokular/templates', [])->assertUnauthorized();
    }

    public function test_a_login_challenge_cannot_be_used_to_add_a_template(): void
    {
        [$user, $key] = $this->enrolledUser();
        $content = array_diff_key(self::TEMPLATE, ['label' => true]);
        $loginChallenge = $this->postJson('/periokular/login/options', self::credentials($user))->json('challenge');

        $this->actingAs($user)->postJson('/periokular/templates', [
            'projections' => [self::blankProjections()],
            'kind' => 'adapt',
            'template' => $content,
            'signature' => $this->sign($key, $this->message('adapt', $loginChallenge.'|'.PeriocularTemplates::digest($content))),
        ])->assertUnprocessable();

        $this->assertCount(1, $user->periocularCredential->fresh()->helper_data['templates']);
    }

    public function test_a_learned_template_must_lock_a_secret_of_the_same_length(): void
    {
        [$user, $key] = $this->enrolledUser();
        $other = ['secretBits' => 72, 'codeLength' => 72, 'indices' => range(0, 71), 'commitment' => str_repeat('ab', 9)] + array_diff_key(self::TEMPLATE, ['label' => true]);

        $this->actingAs($user)->postJson('/periokular/templates', $this->adaptPayload($key, $other))->assertUnprocessable();
    }

    /**
     * Requests an adapt challenge as the logged-in user and signs it together with the template's digest,
     * like learnCondition() in resources/js/periocular/login.js.
     *
     * @return array{template: array, signature: string}
     */
    private function adaptPayload(array $key, array $template, string $kind = 'adapt'): array
    {
        $challenge = $this->postJson('/periokular/templates/options')->assertOk()->json('challenge');

        return [
            'projections' => [self::blankProjections()],
            'kind' => $kind,
            'template' => $template,
            'signature' => $this->sign($key, $this->message('adapt', $challenge.'|'.PeriocularTemplates::digest($template))),
        ];
    }

    #[DataProvider('invalidTemplateSets')]
    public function test_registration_rejects_invalid_template_sets(array $templates): void
    {
        $user = User::factory()->create();
        $key = $this->newKey();
        $challenge = $this->actingAs($user)->postJson('/periokular/register/options')->json('challenge');

        $this->postJson('/periokular/register', [
            'public_key' => $key['public_hex'],
            'signature' => $this->sign($key, $this->message('register', $challenge)),
            'model_version' => PeriocularMatcher::MODEL_VERSION,
            'helper_data' => ['templates' => $templates] + self::HELPER,
            'projections' => [self::blankProjections()],
        ])->assertUnprocessable();

        $this->assertDatabaseCount('periocular_credentials', 0);
    }

    public function test_login_logs_which_enrolled_condition_matched(): void
    {
        [$user, $key] = $this->enrolledUser();
        $challenge = $this->postJson('/periokular/login/options', self::credentials($user))->json('challenge');

        $this->postJson('/periokular/login', [
            'signature' => $this->sign($key, $this->message('login', $challenge)),
            'template' => 'default',
        ])->assertOk();

        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'method' => 'periocular', 'status' => 'success', 'detail' => 'template:default']);
    }

    public function test_movements_missed_before_a_successful_scan_are_logged(): void
    {
        [$user, $key] = $this->enrolledUser();
        $login = function (array $retries) use ($user, $key): TestResponse {
            $challenge = $this->postJson('/periokular/login/options', self::credentials($user))->json('challenge');

            return $this->postJson('/periokular/login', [
                'signature' => $this->sign($key, $this->message('login', $challenge)),
                'template' => 'default',
                'retries' => $retries,
            ]);
        };

        $login(['timeout', 'made-up'])->assertJsonValidationErrors('retries.1');
        $login(['timeout', 'timeout', 'timeout'])->assertJsonValidationErrors('retries');
        $login(['timeout', 'wrong_movement'])->assertOk();

        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'status' => 'success', 'detail' => 'template:default redo:timeout,wrong_movement']);
    }

    public function test_login_ignores_a_template_label_the_account_does_not_have(): void
    {
        [$user, $key] = $this->enrolledUser();
        $challenge = $this->postJson('/periokular/login/options', self::credentials($user))->json('challenge');

        $this->postJson('/periokular/login', [
            'signature' => $this->sign($key, $this->message('login', $challenge)),
            'template' => 'made-up',
        ])->assertOk();

        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'method' => 'periocular', 'status' => 'success', 'detail' => null]);
    }

    public function test_a_login_that_needed_all_templates_together_is_logged_as_combined(): void
    {
        [$user, $key] = $this->enrolledUser();
        $challenge = $this->postJson('/periokular/login/options', self::credentials($user))->json('challenge');

        $this->postJson('/periokular/login', [
            'signature' => $this->sign($key, $this->message('login', $challenge)),
            'template' => 'combined',
        ])->assertOk();

        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'status' => 'success', 'detail' => 'template:combined']);
    }

    public function test_registration_is_rejected_when_the_signature_comes_from_another_key(): void
    {
        $user = User::factory()->create();
        $challenge = $this->actingAs($user)->postJson('/periokular/register/options')->json('challenge');

        $this->postJson('/periokular/register', [
            'public_key' => $this->newKey()['public_hex'],
            'signature' => $this->sign($this->newKey(), $this->message('register', $challenge)),
            'model_version' => PeriocularMatcher::MODEL_VERSION,
            'helper_data' => self::HELPER,
            'projections' => [self::blankProjections()],
        ])->assertUnprocessable();

        $this->assertDatabaseCount('periocular_credentials', 0);
    }

    public function test_a_registration_challenge_cannot_be_used_twice(): void
    {
        $user = User::factory()->create();
        $key = $this->newKey();
        $challenge = $this->actingAs($user)->postJson('/periokular/register/options')->json('challenge');
        $payload = [
            'public_key' => $key['public_hex'],
            'signature' => $this->sign($key, $this->message('register', $challenge)),
            'model_version' => PeriocularMatcher::MODEL_VERSION,
            'helper_data' => self::HELPER,
            'projections' => [self::blankProjections()],
        ];

        $this->postJson('/periokular/register', $payload)->assertCreated();
        $this->postJson('/periokular/register', $payload)->assertUnprocessable();
    }

    public function test_login_options_need_an_enrolled_user(): void
    {
        $user = User::factory()->create();

        $this->postJson('/periokular/login/options', self::credentials($user))->assertUnprocessable();
    }

    public function test_eyes_of_another_model_version_must_be_enrolled_again(): void
    {
        [$user] = $this->enrolledUser();
        $user->periocularCredential->update(['model_version' => 'made-up-version']);

        $this->postJson('/periokular/login/options', self::credentials($user))
            ->assertUnprocessable()
            ->assertJsonMissingPath('helper_data')
            ->assertJsonPath('message', 'Metode pengenalan mata sudah diperbarui sejak kamu mendaftar. Daftarkan ulang matamu.');
        $this->actingAs($user)->postJson('/periokular/templates/options')->assertUnprocessable()->assertJsonMissingPath('helper_data');
    }

    public function test_user_logs_in_with_a_valid_signature(): void
    {
        [$user, $key] = $this->enrolledUser();

        $this->get('/periokular/masuk')->assertOk();
        $options = $this->postJson('/periokular/login/options', self::credentials($user))->assertOk();
        // Not assertSame: MySQL stores JSON objects with their keys in another order.
        $this->assertEquals(self::HELPER, $options->json('helper_data'));

        $this->postJson('/periokular/login', [
            'signature' => $this->sign($key, $this->message('login', $options->json('challenge'))),
        ])->assertOk()->assertJson(['redirect' => route('dashboard')]);

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->periocularCredential->fresh()->last_used_at);
        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'method' => 'periocular', 'status' => 'success']);
    }

    public function test_login_fails_with_a_signature_from_another_key(): void
    {
        [$user] = $this->enrolledUser();
        $challenge = $this->postJson('/periokular/login/options', self::credentials($user))->json('challenge');

        $this->postJson('/periokular/login', [
            'signature' => $this->sign($this->newKey(), $this->message('login', $challenge)),
        ])->assertUnprocessable();

        $this->assertGuest();
        $this->assertDatabaseHas('auth_logs', ['method' => 'periocular', 'status' => 'failed', 'detail' => 'bad_signature']);
    }

    public function test_a_login_challenge_cannot_be_replayed(): void
    {
        [$user, $key] = $this->enrolledUser();
        $challenge = $this->postJson('/periokular/login/options', self::credentials($user))->json('challenge');
        $signature = $this->sign($key, $this->message('login', $challenge));

        $this->postJson('/periokular/login', ['signature' => $signature])->assertOk();
        $this->post('/logout');

        $this->postJson('/periokular/login', ['signature' => $signature])->assertUnprocessable();
        $this->assertGuest();
    }

    public function test_a_signature_for_registration_is_not_accepted_for_login(): void
    {
        [$user, $key] = $this->enrolledUser();
        $challenge = $this->postJson('/periokular/login/options', self::credentials($user))->json('challenge');

        $this->postJson('/periokular/login', [
            'signature' => $this->sign($key, $this->message('register', $challenge)),
        ])->assertUnprocessable();

        $this->assertGuest();
    }

    public function test_client_side_failures_are_logged_for_the_research_data(): void
    {
        [$user] = $this->enrolledUser();
        $this->openTestLink();
        $this->postJson('/periokular/login/options', self::credentials($user));

        $this->postJson('/periokular/login', [
            'failure' => 'not_recognized',
            'scenario' => 'impostor',
            'bit_errors' => 16,
            'code_length' => 64,
        ])->assertUnprocessable();

        $this->assertDatabaseHas('auth_logs', [
            'user_id' => $user->id,
            'method' => 'periocular',
            'status' => 'failed',
            'detail' => 'not_recognized',
            'scenario' => 'impostor',
            'bit_errors' => 16,
            'code_length' => 64,
            'ber' => 0.25,
        ]);
        $this->assertNotNull(AuthLog::latest('id')->first()->duration_ms);
    }

    /**
     * @param  array<string, mixed>  $liveness
     */
    #[DataProvider('livenessFailures')]
    public function test_the_cause_of_a_failed_movement_challenge_is_logged(array $liveness, string $detail): void
    {
        [$user] = $this->enrolledUser();
        $this->postJson('/periokular/login/options', self::credentials($user));

        $this->postJson('/periokular/login', ['failure' => 'liveness_failed', 'liveness' => $liveness])
            ->assertUnprocessable()
            ->assertJsonMissingValidationErrors();

        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'status' => 'failed', 'detail' => $detail]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function livenessFailures(): array
    {
        return [
            'too slow' => [['cause' => 'timeout', 'asked' => 'left', 'value' => 0.0812], 'liveness_failed:timeout:left:0.081'],
            'no movement at all' => [['cause' => 'timeout', 'asked' => 'up', 'value' => 0], 'liveness_failed:timeout:up:0.000'],
            'wrong way' => [['cause' => 'wrong_movement', 'asked' => 'left', 'seen' => 'right', 'value' => 0.231], 'liveness_failed:wrong_movement:left>right:0.231'],
            'never faced the camera again' => [['cause' => 'not_centered', 'asked' => 'blink', 'value' => null], 'liveness_failed:not_centered:blink'],
            'flat picture' => [['cause' => 'flat', 'value' => 0.0059], 'liveness_failed:flat:0.006'],
        ];
    }

    public function test_a_failed_scan_during_registration_is_logged(): void
    {
        $user = User::factory()->create();

        $this->postJson('/periokular/register/failure', ['failure' => 'no_face'])->assertUnauthorized();

        $this->actingAs($user);
        $this->postJson('/periokular/register/failure')->assertJsonValidationErrors('failure');
        $this->postJson('/periokular/register/failure', [
            'failure' => 'liveness_failed',
            'liveness' => ['cause' => 'timeout', 'asked' => 'right', 'value' => 0.1],
        ])->assertOk();

        $this->assertDatabaseCount('auth_logs', 1);
        $this->assertDatabaseHas('auth_logs', [
            'user_id' => $user->id,
            'method' => 'periocular-register',
            'status' => 'failed',
            'detail' => 'liveness_failed:timeout:right:0.100',
        ]);
        $this->assertDatabaseEmpty('periocular_credentials');
    }

    public function test_login_methods_cannot_be_changed_from_an_open_session_without_the_password(): void
    {
        [$user] = $this->enrolledUser();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time() - 901]);

        $this->postJson('/periokular/register/options')->assertStatus(423);
        $this->postJson('/webauthn/register/options')->assertStatus(423);
        $this->delete('/periokular')->assertRedirect(route('password.confirm'));
        $this->assertDatabaseCount('periocular_credentials', 1);

        $this->get('/periokular/daftar')->assertRedirect(route('password.confirm'));
        $this->get('/account/confirm-password')->assertOk()->assertSee($user->email);
        $this->post('/account/confirm-password', ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->get('/periokular/daftar')->assertRedirect(route('password.confirm'));
        $this->post('/account/confirm-password', ['password' => 'password'])->assertRedirect('/periokular/daftar');
        $this->get('/periokular/daftar')->assertOk();
    }

    public function test_eyes_enrolled_again_during_a_login_do_not_skip_the_approval(): void
    {
        [$user, $key] = $this->enrolledUser();
        $challenge = $this->postJson('/periokular/login/options', self::credentials($user))->assertOk()->json('challenge');
        $user->periocularCredential()->update(PeriocularCredential::awaitingApproval());

        $this->postJson('/periokular/login', ['signature' => $this->sign($key, $this->message('login', $challenge))])->assertUnprocessable();
        $this->assertGuest();
    }

    public function test_an_unknown_liveness_cause_is_rejected(): void
    {
        [$user] = $this->enrolledUser();
        $this->postJson('/periokular/login/options', self::credentials($user));

        $this->postJson('/periokular/login', ['failure' => 'liveness_failed', 'liveness' => ['cause' => 'anything']])
            ->assertJsonValidationErrors('liveness.cause');

        $this->assertDatabaseMissing('auth_logs', ['user_id' => $user->id, 'method' => 'periocular', 'status' => 'failed']);
    }

    public function test_login_logs_ber_metrics_and_ignores_impossible_bit_errors(): void
    {
        [$user, $key] = $this->enrolledUser();
        $challenge = $this->postJson('/periokular/login/options', self::credentials($user))->json('challenge');

        $this->postJson('/periokular/login', [
            'signature' => $this->sign($key, $this->message('login', $challenge)),
            'template' => 'default',
            'bit_errors' => 8,
            'code_length' => 64,
        ])->assertOk();

        $this->assertDatabaseHas('auth_logs', [
            'user_id' => $user->id,
            'method' => 'periocular',
            'status' => 'success',
            'detail' => 'template:default',
            'bit_errors' => 8,
            'code_length' => 64,
            'ber' => 0.125,
        ]);

        $this->post('/logout');
        $challenge2 = $this->postJson('/periokular/login/options', self::credentials($user))->json('challenge');

        $this->postJson('/periokular/login', [
            'signature' => $this->sign($key, $this->message('login', $challenge2)),
            'template' => 'default',
            'bit_errors' => 999,
            'code_length' => 64,
        ])->assertOk();

        $latest = AuthLog::latest('id')->first();
        $this->assertNull($latest->bit_errors);
        $this->assertNull($latest->code_length);
        $this->assertNull($latest->ber);
    }

    public function test_rate_limit_is_per_account_so_users_on_one_ip_do_not_block_each_other(): void
    {
        $this->freezeTime();
        [$alice] = $this->enrolledUser();
        [$bob] = $this->enrolledUser();

        foreach (range(1, 10) as $attempt) {
            $this->postJson('/periokular/login/options', self::credentials($alice))->assertOk();
        }

        $this->postJson('/periokular/login/options', self::credentials($alice))->assertStatus(429);
        $this->postJson('/periokular/login/options', self::credentials($bob))->assertOk();
    }

    public function test_capture_quality_failures_are_logged(): void
    {
        [$user] = $this->enrolledUser();
        $this->postJson('/periokular/login/options', self::credentials($user));

        $this->postJson('/periokular/login', ['failure' => 'poor_capture'])->assertUnprocessable();

        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'method' => 'periocular', 'detail' => 'poor_capture']);
    }

    public function test_helper_data_is_not_released_without_the_password(): void
    {
        [$enrolled] = $this->enrolledUser();
        $plain = User::factory()->create();

        // The same answer for every email, so nobody can find out which accounts exist or have biometrics.
        foreach ([$enrolled->email, $plain->email, 'nobody@example.com'] as $email) {
            $this->postJson('/periokular/login/options', ['email' => $email])
                ->assertUnprocessable()
                ->assertExactJson([
                    'message' => 'Perangkat ini belum dikenal. Isi password akun, lalu tekan Masuk lagi.',
                    'proof_required' => true,
                ]);
        }
    }

    public function test_helper_data_is_not_released_with_a_wrong_password(): void
    {
        [$user] = $this->enrolledUser();

        foreach ([$user->email, 'nobody@example.com'] as $email) {
            $this->postJson('/periokular/login/options', ['email' => $email, 'password' => 'wrong'])
                ->assertUnprocessable()
                ->assertExactJson(['message' => 'Email atau password salah.', 'proof_required' => true]);
        }

        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'method' => 'periocular', 'status' => 'failed', 'detail' => 'bad_password']);
    }

    public function test_a_device_trusted_at_login_needs_no_password_next_time(): void
    {
        [$user, $key] = $this->enrolledUser();
        $this->trustThisDevice($user, $key);

        $options = $this->postJson('/periokular/login/options', ['email' => $user->email])->assertOk();
        $this->assertEquals(self::HELPER, $options->json('helper_data'));
    }

    public function test_only_a_trusted_device_remembers_the_email(): void
    {
        [$user, $key] = $this->enrolledUser();
        $this->get('/periokular/masuk')->assertOk()->assertDontSee($user->email);

        $this->trustThisDevice($user, $key);
        $this->get('/periokular/masuk')->assertOk()->assertSee('value="'.$user->email.'"', false);

        $user->periocularCredential()->increment('device_version');
        $this->get('/periokular/masuk')->assertOk()->assertDontSee($user->email);
    }

    public function test_the_research_scenario_is_only_asked_in_test_sessions(): void
    {
        $this->get('/periokular/masuk')->assertOk()->assertDontSee('id="scenario"', false);
        $this->get('/periokular/masuk?riset=1')->assertOk()->assertDontSee('id="scenario"', false);

        $this->openTestLink();
        $this->get('/periokular/masuk')->assertOk()->assertSee('id="scenario"', false);

        $this->travel(PeriocularTestSession::HOURS)->hours();
        $this->get('/periokular/masuk')->assertOk()->assertDontSee('id="scenario"', false);
    }

    public function test_a_browser_cannot_label_its_own_attempts_outside_a_test_session(): void
    {
        [$user, $key] = $this->enrolledUser();
        $this->withCredentials()->withUnencryptedCookie('periocular_test_session', (string) now()->addDay()->getTimestamp());
        $this->get('/periokular/masuk?riset=1')->assertOk();

        $this->postJson('/periokular/login/options', self::credentials($user))->assertOk();
        $this->postJson('/periokular/login', ['failure' => 'not_recognized', 'scenario' => 'impostor'])->assertUnprocessable();
        $this->assertNull(AuthLog::latest('id')->first()->scenario);

        $challenge = $this->postJson('/periokular/login/options', self::credentials($user))->json('challenge');
        $this->postJson('/periokular/login', [
            'signature' => $this->sign($key, $this->message('login', $challenge)),
            'scenario' => 'impostor',
        ])->assertOk();
        $this->assertDatabaseHas('auth_logs', ['method' => 'periocular', 'status' => 'success', 'scenario' => null]);
        $this->assertDatabaseMissing('auth_logs', ['scenario' => 'impostor']);
    }

    /** Someone else getting in is the result the research must not lose, and testers log out between attempts. */
    public function test_a_test_session_labels_successful_logins_and_survives_logging_out(): void
    {
        [$user, $key] = $this->enrolledUser();
        $this->openTestLink();

        foreach (['impostor', 'genuine'] as $scenario) {
            $challenge = $this->postJson('/periokular/login/options', self::credentials($user))->json('challenge');
            $this->postJson('/periokular/login', [
                'signature' => $this->sign($key, $this->message('login', $challenge)),
                'scenario' => $scenario,
            ])->assertOk();

            $this->assertDatabaseHas('auth_logs', ['method' => 'periocular', 'status' => 'success', 'scenario' => $scenario]);
            $this->post('/logout');
        }
    }

    public function test_a_changed_or_expired_test_link_is_refused(): void
    {
        $link = app(PeriocularTestSession::class)->link();
        $later = preg_replace_callback('/expires=(\d+)/', fn (array $match): string => 'expires='.($match[1] + 3600), $link);

        $this->get('/periokular/uji')->assertForbidden();
        $this->get($later)->assertForbidden()->assertCookieMissing('periocular_test_session');

        $this->travel(PeriocularTestSession::HOURS * 60 + 1)->minutes();
        $this->get($link)->assertForbidden()->assertSee('Minta link baru ke admin');
    }

    public function test_bit_errors_for_a_code_the_account_does_not_have_are_ignored(): void
    {
        [$user] = $this->enrolledUser();
        $this->postJson('/periokular/login/options', self::credentials($user));

        $this->postJson('/periokular/login', ['failure' => 'not_recognized', 'bit_errors' => 16, 'code_length' => 4096])->assertUnprocessable();

        $this->assertDatabaseHas('auth_logs', ['detail' => 'not_recognized', 'bit_errors' => null, 'code_length' => null, 'ber' => null]);
    }

    public function test_registration_does_not_preselect_trusting_the_device(): void
    {
        $response = $this->actingAs(User::factory()->create())->get('/periokular/daftar?tanpa_email=1')->assertOk();

        $this->assertMatchesRegularExpression('/<input id="remember"[^>]*>/', $response->getContent());
        $this->assertDoesNotMatchRegularExpression('/<input id="remember"[^>]*\bchecked\b/', $response->getContent());
    }

    public function test_a_device_is_not_trusted_unless_the_user_asks(): void
    {
        [$user, $key] = $this->enrolledUser();
        $challenge = $this->postJson('/periokular/login/options', self::credentials($user))->json('challenge');

        $this->postJson('/periokular/login', ['signature' => $this->sign($key, $this->message('login', $challenge))])
            ->assertOk()
            ->assertCookieMissing('periocular_device_'.$user->id);
    }

    public function test_a_wrong_signature_never_makes_a_device_trusted(): void
    {
        [$user] = $this->enrolledUser();
        $challenge = $this->postJson('/periokular/login/options', self::credentials($user))->json('challenge');

        $this->postJson('/periokular/login', [
            'signature' => $this->sign($this->newKey(), $this->message('login', $challenge)),
            'trust_device' => true,
        ])->assertUnprocessable()->assertCookieMissing('periocular_device_'.$user->id);
    }

    public function test_the_device_used_to_register_can_be_trusted(): void
    {
        [$user] = $this->enrolledUser();
        $key = $this->newKey();
        $salt = 'ffeeddccbbaa99887766554433221100';
        $challenge = $this->actingAs($user)->postJson('/periokular/register/options')->json('challenge');

        $cookie = $this->postJson('/periokular/register', [
            'public_key' => $key['public_hex'],
            'signature' => $this->sign($key, $this->message('register', $challenge)),
            'model_version' => PeriocularMatcher::MODEL_VERSION,
            'helper_data' => ['salt' => $salt] + self::HELPER,
            'trust_device' => true,
            'projections' => [self::blankProjections()],
        ])->assertCreated()->getCookie('periocular_device_'.$user->id);

        $this->post('/logout');
        $this->assertFalse($user->periocularCredential()->sole()->isApproved());
        $user->periocularCredential()->update(['approved_at' => now()]);
        $this->withCredentials()->withCookie($cookie->getName(), $cookie->getValue())
            ->postJson('/periokular/login/options', ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('helper_data.salt', $salt);
    }

    public function test_device_trust_does_not_open_another_account(): void
    {
        [$alice, $key] = $this->enrolledUser();
        [$bob] = $this->enrolledUser();
        $cookie = $this->trustThisDevice($alice, $key);

        $this->withCookie('periocular_device_'.$bob->id, $cookie)
            ->postJson('/periokular/login/options', ['email' => $bob->email])
            ->assertUnprocessable()
            ->assertJsonPath('proof_required', true);
    }

    public function test_device_trust_ends_after_its_period(): void
    {
        [$user, $key] = $this->enrolledUser();
        $this->trustThisDevice($user, $key);

        $this->travel(PeriocularDevice::TRUST_DAYS)->days();
        $this->postJson('/periokular/login/options', ['email' => $user->email])->assertOk();

        $this->travel(1)->minutes();
        $this->postJson('/periokular/login/options', ['email' => $user->email])->assertUnprocessable();
    }

    public function test_enrolling_again_ends_device_trust(): void
    {
        [$user, $key] = $this->enrolledUser();
        $this->trustThisDevice($user, $key);

        $user->periocularCredential->forceFill(['helper_data' => ['salt' => str_repeat('ab', 16)] + self::HELPER])->save();

        $this->postJson('/periokular/login/options', ['email' => $user->email])->assertUnprocessable();
    }

    public function test_an_unencrypted_device_cookie_is_ignored(): void
    {
        [$user] = $this->enrolledUser();
        $forged = json_encode([
            'id' => 'x',
            'user_id' => $user->id,
            'salt' => self::HELPER['salt'],
            'expires_at' => now()->addYear()->getTimestamp(),
        ]);

        $this->withCredentials()->withUnencryptedCookie('periocular_device_'.$user->id, $forged)
            ->postJson('/periokular/login/options', ['email' => $user->email])
            ->assertUnprocessable();
    }

    public function test_wrong_pins_lock_periocular_login_even_with_the_right_key_afterwards(): void
    {
        [$user, $key] = $this->enrolledUser();
        $wrongKey = $this->newKey();

        foreach (range(1, 5) as $attempt) {
            $this->travel(1)->minutes();
            $this->attemptLogin($user, $wrongKey)->assertUnprocessable();
        }

        // A challenge handed out before the lock must not give another guess.
        $this->withSession(['periocular_challenge' => [
            'purpose' => 'login',
            'challenge' => 'earlier',
            'user_id' => $user->id,
            'expires_at' => now()->addMinute()->getTimestamp(),
        ]])->postJson('/periokular/login', ['signature' => $this->sign($key, $this->message('login', 'earlier'))])->assertStatus(429);
        $this->assertGuest();
        $this->postJson('/periokular/login/options', self::credentials($user))->assertStatus(429);

        $this->travel(15)->minutes();
        $this->attemptLogin($user, $key)->assertOk();
    }

    public function test_scans_are_limited_even_when_the_browser_reports_no_failure(): void
    {
        [$user, $key] = $this->enrolledUser();

        foreach (range(1, 10) as $scan) {
            $this->travel(30)->seconds();
            $this->postJson('/periokular/login/options', self::credentials($user))->assertOk();
        }

        $this->travel(30)->seconds();
        $this->postJson('/periokular/login/options', self::credentials($user))->assertTooManyRequests()->assertJsonMissingPath('helper_data');
        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'detail' => 'too_many_scans']);

        $this->travel(15)->minutes();
        $this->attemptLogin($user, $key)->assertOk();
    }

    public function test_a_login_starts_the_count_of_scans_again(): void
    {
        [$user, $key] = $this->enrolledUser();

        foreach (range(1, 2) as $round) {
            foreach (range(1, 8) as $scan) {
                $this->travel(20)->seconds();
                $this->postJson('/periokular/login/options', self::credentials($user))->assertOk();
            }

            $this->travel(20)->seconds();
            $this->attemptLogin($user, $key)->assertOk();
            $this->post('/logout');
        }
    }

    public function test_eyes_on_a_new_device_do_not_replace_the_authenticator_code(): void
    {
        [$user, $key] = $this->enrolledUser();
        $secret = 'JBSWY3DPEHPK3PXP';
        $user->forceFill(['totp_secret' => $secret, 'totp_enabled' => true])->save();
        $cookieName = 'periocular_device_'.$user->id;
        $challenge = $this->postJson('/periokular/login/options', self::credentials($user))->json('challenge');

        $this->postJson('/periokular/login', ['signature' => $this->sign($key, $this->message('login', $challenge)), 'trust_device' => true])
            ->assertOk()
            ->assertExactJson(['redirect' => route('login.totp'), 'logged_in' => false])
            ->assertCookieMissing($cookieName);
        $this->assertGuest();

        $this->post('/login/totp', ['code' => '000000'])->assertSessionHasErrors('code')->assertCookieMissing($cookieName);
        $this->assertGuest();

        $cookie = $this->post('/login/totp', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
            ->assertRedirect(route('dashboard'))
            ->getCookie($cookieName);
        $this->assertAuthenticatedAs($user);
        // Apart from the logins with a password and an authenticator code, which this research compares with.
        $this->assertDatabaseHas('auth_logs', ['method' => 'periocular-totp', 'status' => 'success']);
        $this->assertDatabaseMissing('auth_logs', ['method' => 'totp']);
        $this->post('/logout');

        // Trusted now, so the eyes and the PIN are enough here.
        $this->withCredentials()->withCookie($cookie->getName(), $cookie->getValue());
        $this->attemptLogin($user, $key)->assertOk()->assertJsonPath('logged_in', true);
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_trusted_device_still_works_while_others_are_locked_out(): void
    {
        [$user, $key] = $this->enrolledUser();
        $wrongKey = $this->newKey();

        foreach (range(1, 5) as $attempt) {
            $this->travel(1)->minutes();
            $this->attemptLogin($user, $wrongKey);
        }

        $trusted = app(PeriocularDevice::class)->cookie($user);
        $this->withCredentials()->withCookie($trusted->getName(), $trusted->getValue());

        $this->attemptLogin($user, $key)->assertOk();
    }

    public function test_wrong_passwords_count_together_on_both_login_pages(): void
    {
        [$user] = $this->enrolledUser();

        foreach (range(1, 5) as $attempt) {
            $this->travel(1)->minutes();
            $this->post('/login', ['email' => $user->email, 'password' => 'wrong']);
            $this->postJson('/periokular/login/options', ['email' => strtoupper($user->email), 'password' => 'wrong']);
        }

        $this->travel(1)->minutes();
        $this->postJson('/periokular/login/options', self::credentials($user))->assertStatus(429);
        $this->post('/login', self::credentials($user))->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_an_overlong_user_agent_is_shortened_for_the_log(): void
    {
        [$user] = $this->enrolledUser();

        $this->withHeader('User-Agent', str_repeat('a', 400))
            ->postJson('/periokular/login/options', ['email' => $user->email, 'password' => 'wrong']);

        $this->assertSame(255, strlen(AuthLog::latest('id')->first()->user_agent));
    }

    /** Turns this browser into a test session, as an admin's link does. */
    private function openTestLink(): void
    {
        $cookie = $this->get(app(PeriocularTestSession::class)->link())
            ->assertRedirect(route('periocular.login'))
            ->getCookie('periocular_test_session');

        $this->withCredentials()->withCookie($cookie->getName(), $cookie->getValue());
    }

    private function attemptLogin(User $user, array $key): TestResponse
    {
        $challenge = $this->postJson('/periokular/login/options', self::credentials($user))->assertOk()->json('challenge');

        return $this->postJson('/periokular/login', ['signature' => $this->sign($key, $this->message('login', $challenge))]);
    }

    /** Logs in once with "trust this device", logs out, and keeps the cookie. Returns its value. */
    private function trustThisDevice(User $user, array $key): string
    {
        $challenge = $this->postJson('/periokular/login/options', self::credentials($user))->json('challenge');
        $cookie = $this->postJson('/periokular/login', [
            'signature' => $this->sign($key, $this->message('login', $challenge)),
            'trust_device' => true,
        ])->assertOk()->getCookie('periocular_device_'.$user->id);

        $this->post('/logout');
        $this->withCredentials()->withCookie($cookie->getName(), $cookie->getValue());

        return $cookie->getValue();
    }

    public function test_pages_link_to_the_periocular_method(): void
    {
        $this->get('/login')->assertSee(route('periocular.login'));

        $this->actingAs(User::factory()->create())
            ->get('/account/security')
            ->assertSee('Biometrik Periokular');
    }

    /**
     * What an untrusted device must send to get the helper data.
     *
     * @return array{email: string, password: string}
     */
    private static function credentials(User $user): array
    {
        return ['email' => $user->email, 'password' => 'password'];
    }

    /**
     * @return array{0: User, 1: array}
     */
    private function enrolledUser(): array
    {
        $user = User::factory()->create();
        $key = $this->newKey();

        PeriocularCredential::create([
            'user_id' => $user->id,
            'public_key' => $key['public_hex'],
            'helper_data' => self::HELPER,
            'model_version' => PeriocularMatcher::MODEL_VERSION,
            'approved_at' => now(),
        ]);

        return [$user, $key];
    }

    private static function blankProjections(): string
    {
        return base64_encode(str_repeat("\0", 2 * 8192));
    }

    private function message(string $purpose, string $challenge): string
    {
        // Test requests are sent to APP_URL, so that is the origin the server binds into the message.
        return implode('|', ['igracias-periocular-v1', $purpose, rtrim(config('app.url'), '/'), $challenge]);
    }

    /**
     * @return array{private: \OpenSSLAsymmetricKey, public_hex: string}
     */
    private function newKey(): array
    {
        $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $ec = openssl_pkey_get_details($private)['ec'];

        return [
            'private' => $private,
            'public_hex' => '04'.bin2hex(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)).bin2hex(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)),
        ];
    }

    /**
     * Signs like the browser does: SHA-256 ECDSA, returned as compact R||S hex.
     */
    private function sign(array $key, string $message): string
    {
        openssl_sign($message, $der, $key['private'], OPENSSL_ALGO_SHA256);

        // DER: 30 len 02 lenR R 02 lenS S
        $offset = 2;
        $parts = [];

        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $parts[] = str_pad(ltrim(substr($der, $offset + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $length;
        }

        return bin2hex($parts[0].$parts[1]);
    }
}
