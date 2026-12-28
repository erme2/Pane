<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ApplicationRegistryService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\ContractFixture;
use Tests\TestCase;

/**
 * Pane's side of the shared contract fixtures (Pane#206). The same JSON files are read by the front ends'
 * tests, so a contract change fails here and there until every side is updated.
 */
class ContractFixturesTest extends TestCase
{
    public function test_login_intent_matches_the_fixture(): void
    {
        $this->configureLatte();

        $response = $this->withHeader('Origin', 'https://latte.test')
            ->postJson('/api/v1/auth/login-intents', ['redirect_to' => 'https://latte.test/dashboard']);

        $response->assertOk();
        ContractFixture::assertMatches('login-intent', $response->json());
    }

    public function test_callback_matches_the_fixture(): void
    {
        $this->configureLatte();
        $application = app(ApplicationRegistryService::class)->configuredLatteApplication();
        $lastName = (string) Str::uuid();
        $email = 'guest-'.$lastName.'@example.com';
        User::query()->create([
            'user_type_id' => User::STANDARD_USER_TYPE_ID,
            'name' => 'Guest '.$lastName,
            'email' => $email,
            'password' => 'password',
            'is_active' => true,
        ]);
        Http::fake([
            'api.workos.com/user_management/authenticate' => Http::response([
                'user' => [
                    'id' => 'user_'.Str::uuid(),
                    'email' => $email,
                    'email_verified' => true,
                    'first_name' => 'Guest',
                    'last_name' => $lastName,
                ],
                'session_id' => 'session_123',
                'authentication_method' => 'sso',
            ]),
        ]);

        $response = $this
            ->withSession(array_merge($this->v1ApplicationSession($application), ['workos_state' => 'expected_state']))
            ->withHeader('Origin', 'https://latte.test')
            ->postJson('/api/v1/auth/callback', ['code' => 'code_123', 'state' => 'expected_state']);

        $response->assertOk();
        ContractFixture::assertMatches('callback', $response->json());
    }

    public function test_session_matches_the_fixture(): void
    {
        $this->configureLatte();
        $this->authenticateAsUser();

        $response = $this->withV1ApplicationSession()->getJson('/api/v1/session');

        $response->assertOk();
        ContractFixture::assertMatches('session', $response->json());
    }

    public function test_csrf_cookie_matches_the_fixture(): void
    {
        $this->configureLatte();
        $requestId = (string) Str::uuid();

        $response = $this->withHeader('X-Request-Id', $requestId)
            ->withHeader('Origin', 'https://latte.test')
            ->postJson('/api/v1/csrf-cookie');

        $fixture = ContractFixture::load('csrf-cookie');
        $response->assertStatus($fixture['response']['status'])->assertHeader('X-Request-Id', $requestId);
        $this->assertSame('', $response->getContent());
    }

    public function test_unauthenticated_error_matches_the_fixture(): void
    {
        $requestId = (string) Str::uuid();

        $response = $this->withHeader('X-Request-Id', $requestId)->getJson('/api/v1/session');

        $response->assertUnauthorized();
        ContractFixture::assertMatches('error-authentication-required', $response->json());
        $this->assertSame($requestId, $response->json('error.request_id'));
    }

    public function test_invalid_request_error_matches_the_fixture(): void
    {
        $this->configureLatte();

        $response = $this->withHeader('Origin', 'https://latte.test')
            ->withSession(['workos_state' => 'expected_state'])
            ->postJson('/api/v1/auth/callback', ['code' => 'code_123', 'state' => 'wrong_state']);

        $response->assertBadRequest();
        ContractFixture::assertMatches('error-invalid-request', $response->json());
    }

    public function test_not_found_error_matches_the_fixture(): void
    {
        $this->configureLatte();
        $this->actingAs($this->makePaneUser(User::PANE_ADMINISTRATOR_USER_TYPE_ID));

        $response = $this->withV1ApplicationSession()
            ->withHeader('Origin', 'https://latte.test')
            ->getJson('/api/v1/maps/nowhere/lists');

        $response->assertNotFound();
        ContractFixture::assertMatches('error-not-found', $response->json());
    }

    public function test_csrf_failure_error_matches_the_fixture(): void
    {
        $this->configureLatte();
        $this->authenticateAsUser();

        // Laravel bypasses CSRF verification in the testing environment.
        $environment = $this->app->environment();
        $this->app->instance('env', 'local');
        try {
            $response = $this->withV1ApplicationSession()
                ->withHeader('Origin', 'https://latte.test')
                ->deleteJson('/api/v1/session/devices/'.Str::uuid());
        } finally {
            $this->app->instance('env', $environment);
        }

        $response->assertForbidden();
        ContractFixture::assertMatches('error-csrf-failed', $response->json());
    }

    public function test_fixtures_carry_no_organisation_membership_or_managed_database_fields(): void
    {
        $files = glob(ContractFixture::directory().'/*.json');
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression(
                '/organi[sz]ation|membership|managed_database|database_connection/i',
                (string) file_get_contents($file),
                basename($file).' must not mention organisations, memberships or managed databases.'
            );
        }
    }

    private function configureLatte(): void
    {
        config()->set('services.workos.api_key', 'sk_test_123');
        config()->set('services.workos.client_id', 'client_123');
        config()->set('services.workos.redirect_uri', 'https://latte.test/auth/callback');
        config()->set('services.workos.return_to', 'https://latte.test');
        config()->set('services.workos.provider', 'authkit');
        config()->set('services.latte.application_id', '00000000-0000-4000-8000-000000000101');
        config()->set('services.latte.frontend_url', 'https://latte.test');
        config()->set('services.latte.redirect_uris', ['https://latte.test/dashboard']);
    }
}
