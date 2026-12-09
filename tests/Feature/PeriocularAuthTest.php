<?php

namespace Tests\Feature;

use App\Models\PeriocularCredential;
use App\Models\User;
use App\Services\PeriocularTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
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
        'scheme' => 'simhash-repetition-soft-v2',
        'projectionSeed' => 20261119,
        'projectionCount' => 128,
        'secretBits' => 64,
        'repetition' => 1,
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
            'model_version' => 'pixel-grid-v1-48x24',
            'helper_data' => self::HELPER,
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
            'model_version' => 'pixel-grid-v1-48x24',
            'helper_data' => ['templates' => [['indices' => [0, 1, 2]] + self::TEMPLATE]] + self::HELPER,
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
            'model_version' => 'fusion-v1',
            'helper_data' => $helper,
        ])->assertCreated();

        $this->assertEquals($helper, $user->periocularCredential->helper_data);
        $this->assertDatabaseHas('auth_logs', ['method' => 'periocular-register', 'detail' => 'templates:glasses+no-glasses']);
    }

    /**
     * @return iterable<string, array{array}>
     */
    public static function invalidTemplateSets(): iterable
    {
        yield 'secrets of different length' => [[
            ['label' => 'glasses'] + self::TEMPLATE,
            ['label' => 'no-glasses', 'secretBits' => 72, 'indices' => range(0, 71), 'commitment' => str_repeat('ab', 9)] + self::TEMPLATE,
        ]];
        yield 'duplicate labels' => [[self::TEMPLATE, self::TEMPLATE]];
        yield 'more than two conditions' => [[
            ['label' => 'a'] + self::TEMPLATE,
            ['label' => 'b'] + self::TEMPLATE,
            ['label' => 'c'] + self::TEMPLATE,
        ]];
        yield 'no templates' => [[]];
        yield 'a label reserved for learned templates' => [[['label' => 'adapt-1'] + self::TEMPLATE]];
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

    public function test_guests_cannot_add_templates(): void
    {
        $this->postJson('/periokular/templates/options')->assertUnauthorized();
        $this->postJson('/periokular/templates', [])->assertUnauthorized();
    }

    public function test_a_login_challenge_cannot_be_used_to_add_a_template(): void
    {
        [$user, $key] = $this->enrolledUser();
        $content = array_diff_key(self::TEMPLATE, ['label' => true]);
        $loginChallenge = $this->postJson('/periokular/login/options', ['email' => $user->email])->json('challenge');

        $this->actingAs($user)->postJson('/periokular/templates', [
            'template' => $content,
            'signature' => $this->sign($key, $this->message('adapt', $loginChallenge.'|'.PeriocularTemplates::digest($content))),
        ])->assertUnprocessable();

        $this->assertCount(1, $user->periocularCredential->fresh()->helper_data['templates']);
    }

    public function test_a_learned_template_must_lock_a_secret_of_the_same_length(): void
    {
        [$user, $key] = $this->enrolledUser();
        $other = ['secretBits' => 72, 'indices' => range(0, 71), 'commitment' => str_repeat('ab', 9)] + array_diff_key(self::TEMPLATE, ['label' => true]);

        $this->actingAs($user)->postJson('/periokular/templates', $this->adaptPayload($key, $other))->assertUnprocessable();
    }

    /**
     * Requests an adapt challenge as the logged-in user and signs it together with the template's digest,
     * like learnCondition() in resources/js/periocular/login.js.
     *
     * @return array{template: array, signature: string}
     */
    private function adaptPayload(array $key, array $template): array
    {
        $challenge = $this->postJson('/periokular/templates/options')->assertOk()->json('challenge');

        return [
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
            'model_version' => 'fusion-v1',
            'helper_data' => ['templates' => $templates] + self::HELPER,
        ])->assertUnprocessable();

        $this->assertDatabaseCount('periocular_credentials', 0);
    }

    public function test_login_logs_which_enrolled_condition_matched(): void
    {
        [$user, $key] = $this->enrolledUser();
        $challenge = $this->postJson('/periokular/login/options', ['email' => $user->email])->json('challenge');

        $this->postJson('/periokular/login', [
            'signature' => $this->sign($key, $this->message('login', $challenge)),
            'template' => 'default',
        ])->assertOk();

        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'method' => 'periocular', 'status' => 'success', 'detail' => 'template:default']);
    }

    public function test_login_ignores_a_template_label_the_account_does_not_have(): void
    {
        [$user, $key] = $this->enrolledUser();
        $challenge = $this->postJson('/periokular/login/options', ['email' => $user->email])->json('challenge');

        $this->postJson('/periokular/login', [
            'signature' => $this->sign($key, $this->message('login', $challenge)),
            'template' => 'made-up',
        ])->assertOk();

        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'method' => 'periocular', 'status' => 'success', 'detail' => null]);
    }

    public function test_registration_is_rejected_when_the_signature_comes_from_another_key(): void
    {
        $user = User::factory()->create();
        $challenge = $this->actingAs($user)->postJson('/periokular/register/options')->json('challenge');

        $this->postJson('/periokular/register', [
            'public_key' => $this->newKey()['public_hex'],
            'signature' => $this->sign($this->newKey(), $this->message('register', $challenge)),
            'model_version' => 'pixel-grid-v1-48x24',
            'helper_data' => self::HELPER,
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
            'model_version' => 'pixel-grid-v1-48x24',
            'helper_data' => self::HELPER,
        ];

        $this->postJson('/periokular/register', $payload)->assertCreated();
        $this->postJson('/periokular/register', $payload)->assertUnprocessable();
    }

    public function test_login_options_need_an_enrolled_user(): void
    {
        $user = User::factory()->create();

        $this->postJson('/periokular/login/options', ['email' => $user->email])->assertUnprocessable();
    }

    public function test_user_logs_in_with_a_valid_signature(): void
    {
        [$user, $key] = $this->enrolledUser();

        $this->get('/periokular/masuk')->assertOk();
        $options = $this->postJson('/periokular/login/options', ['email' => $user->email])->assertOk();
        $this->assertSame(self::HELPER, $options->json('helper_data'));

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
        $challenge = $this->postJson('/periokular/login/options', ['email' => $user->email])->json('challenge');

        $this->postJson('/periokular/login', [
            'signature' => $this->sign($this->newKey(), $this->message('login', $challenge)),
        ])->assertUnprocessable();

        $this->assertGuest();
        $this->assertDatabaseHas('auth_logs', ['method' => 'periocular', 'status' => 'failed', 'detail' => 'bad_signature']);
    }

    public function test_a_login_challenge_cannot_be_replayed(): void
    {
        [$user, $key] = $this->enrolledUser();
        $challenge = $this->postJson('/periokular/login/options', ['email' => $user->email])->json('challenge');
        $signature = $this->sign($key, $this->message('login', $challenge));

        $this->postJson('/periokular/login', ['signature' => $signature])->assertOk();
        $this->post('/logout');

        $this->postJson('/periokular/login', ['signature' => $signature])->assertUnprocessable();
        $this->assertGuest();
    }

    public function test_a_signature_for_registration_is_not_accepted_for_login(): void
    {
        [$user, $key] = $this->enrolledUser();
        $challenge = $this->postJson('/periokular/login/options', ['email' => $user->email])->json('challenge');

        $this->postJson('/periokular/login', [
            'signature' => $this->sign($key, $this->message('register', $challenge)),
        ])->assertUnprocessable();

        $this->assertGuest();
    }

    public function test_client_side_failures_are_logged_for_the_research_data(): void
    {
        [$user] = $this->enrolledUser();
        $this->postJson('/periokular/login/options', ['email' => $user->email]);

        $this->postJson('/periokular/login', [
            'failure' => 'not_recognized',
            'scenario' => 'impostor',
            'bit_errors' => 192,
            'code_length' => 640,
        ])->assertUnprocessable();

        $this->assertDatabaseHas('auth_logs', [
            'user_id' => $user->id,
            'method' => 'periocular',
            'status' => 'failed',
            'detail' => 'not_recognized',
            'scenario' => 'impostor',
            'bit_errors' => 192,
            'code_length' => 640,
            'ber' => 0.3,
        ]);
        $this->assertNotNull(\App\Models\AuthLog::latest('id')->first()->duration_ms);
    }

    public function test_login_logs_ber_metrics_and_ignores_impossible_bit_errors(): void
    {
        [$user, $key] = $this->enrolledUser();
        $challenge = $this->postJson('/periokular/login/options', ['email' => $user->email])->json('challenge');

        $this->postJson('/periokular/login', [
            'signature' => $this->sign($key, $this->message('login', $challenge)),
            'template' => 'default',
            'bit_errors' => 32,
            'code_length' => 640,
        ])->assertOk();

        $this->assertDatabaseHas('auth_logs', [
            'user_id' => $user->id,
            'method' => 'periocular',
            'status' => 'success',
            'detail' => 'template:default',
            'bit_errors' => 32,
            'code_length' => 640,
            'ber' => 0.05,
        ]);

        $this->post('/logout');
        $challenge2 = $this->postJson('/periokular/login/options', ['email' => $user->email])->json('challenge');

        $this->postJson('/periokular/login', [
            'signature' => $this->sign($key, $this->message('login', $challenge2)),
            'template' => 'default',
            'bit_errors' => 999,
            'code_length' => 640,
        ])->assertOk();

        $latest = \App\Models\AuthLog::latest('id')->first();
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
            $this->postJson('/periokular/login/options', ['email' => $alice->email])->assertOk();
        }

        $this->postJson('/periokular/login/options', ['email' => $alice->email])->assertStatus(429);
        $this->postJson('/periokular/login/options', ['email' => $bob->email])->assertOk();
    }

    public function test_capture_quality_failures_are_logged(): void
    {
        [$user] = $this->enrolledUser();
        $this->postJson('/periokular/login/options', ['email' => $user->email]);

        $this->postJson('/periokular/login', ['failure' => 'poor_capture'])->assertUnprocessable();

        $this->assertDatabaseHas('auth_logs', ['user_id' => $user->id, 'method' => 'periocular', 'detail' => 'poor_capture']);
    }

    public function test_pages_link_to_the_periocular_method(): void
    {
        $this->get('/login')->assertSee(route('periocular.login'));

        $this->actingAs(User::factory()->create())
            ->get('/account/security')
            ->assertSee('Biometrik Periokular');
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
            'model_version' => 'pixel-grid-v1-48x24',
        ]);

        return [$user, $key];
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
