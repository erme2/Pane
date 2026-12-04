<?php

namespace Tests\Unit\Providers;

use App\Providers\AppServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AppServiceProviderTest extends TestCase
{
    public function test_production_fails_closed_when_debug_is_enabled(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => true,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_DEBUG must be false');

        (new AppServiceProvider($this->app))->register();
    }

    public function test_production_boots_with_a_safe_configuration(): void
    {
        $this->safeProductionConfig();

        (new AppServiceProvider($this->app))->register();

        $this->assertFalse(config('app.debug'));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function unsafeProductionSettings(): array
    {
        return [
            'missing application key' => [['app.key' => ''], 'APP_KEY is missing'],
            'missing WorkOS api key' => [['services.workos.api_key' => null], 'WORKOS_API_KEY is missing'],
            'placeholder WorkOS client id' => [['services.workos.client_id' => 'client_'], 'WORKOS_CLIENT_ID is missing'],
            'missing WorkOS redirect uri' => [['services.workos.redirect_uri' => ''], 'WORKOS_REDIRECT_URI is missing'],
            'insecure WorkOS redirect uri' => [['services.workos.redirect_uri' => 'http://latte.example.com/auth/callback'], 'WORKOS_REDIRECT_URI must be an https URL'],
            'debug on' => [['app.debug' => true], 'APP_DEBUG must be false'],
            'insecure session cookie' => [['session.secure' => false], 'SESSION_SECURE_COOKIE must be true'],
            'session cookie readable by scripts' => [['session.http_only' => false], 'HTTP only'],
            'cross-site cookies' => [['session.same_site' => 'none'], 'SameSite'],
            'missing front-end origin' => [['services.latte.frontend_url' => ''], 'FRONTEND_URL must be a valid https URL'],
            'plain http front-end origin' => [['services.latte.frontend_url' => 'http://localhost:5173'], 'FRONTEND_URL must be a valid https URL'],
            'extra front-end origin with a path' => [['services.latte.extra_frontend_origins' => 'https://extra.example.com/path'], 'PANE_EXTRA_FRONTEND_ORIGINS'],
            'extra front-end origin with a query' => [['services.latte.extra_frontend_origins' => 'https://extra.example.com?x=1|https://extra.example.com/auth/callback'], 'PANE_EXTRA_FRONTEND_ORIGINS'],
            'bad extra front-end origin' => [['services.latte.extra_frontend_origins' => 'https://ok.example.com;http://evil.example.com'], 'PANE_EXTRA_FRONTEND_ORIGINS'],
            'bad latte redirect uri' => [['services.latte.redirect_uris' => 'https://latte.example.com/auth/callback,not-a-url'], 'LATTE_REDIRECT_URIS'],
            'log mailer' => [['mail.default' => 'log'], 'MAIL_MAILER must be a real mailer'],
            'smtp without host' => [['mail.mailers.smtp.host' => ''], 'MAIL_HOST is missing'],
            'smtp without encryption' => [['mail.mailers.smtp.encryption' => null], 'MAIL_ENCRYPTION must be tls or ssl'],
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     */
    #[DataProvider('unsafeProductionSettings')]
    public function test_production_fails_closed_on_an_unsafe_setting(array $override, string $message): void
    {
        $this->safeProductionConfig();
        config($override);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        (new AppServiceProvider($this->app))->register();
    }

    public function test_the_message_lists_every_problem_and_no_secret(): void
    {
        $this->safeProductionConfig();
        config(['app.debug' => true, 'app.key' => '', 'services.workos.api_key' => 'sk_live_secret_value', 'mail.default' => 'log']);

        try {
            (new AppServiceProvider($this->app))->register();
            $this->fail('Production booted with an unsafe configuration.');
        } catch (RuntimeException $exception) {
            $this->assertStringStartsWith('Unsafe production configuration:', $exception->getMessage());
            $this->assertStringContainsString('APP_DEBUG', $exception->getMessage());
            $this->assertStringContainsString('APP_KEY', $exception->getMessage());
            $this->assertStringContainsString('MAIL_MAILER', $exception->getMessage());
            $this->assertStringNotContainsString('sk_live_secret_value', $exception->getMessage());
        }
    }

    public function test_non_production_environments_skip_the_production_checks(): void
    {
        config(['app.env' => 'local', 'app.debug' => true, 'app.key' => '', 'mail.default' => 'log', 'session.secure' => false]);

        (new AppServiceProvider($this->app))->register();

        $this->assertTrue(config('app.debug'));
    }

    private function safeProductionConfig(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'services.workos.api_key' => 'sk_live_example',
            'services.workos.client_id' => 'client_example',
            'services.workos.redirect_uri' => 'https://latte.example.com/auth/callback',
            'services.latte.frontend_url' => 'https://latte.example.com',
            'services.latte.redirect_uris' => 'https://latte.example.com/auth/callback',
            'services.latte.extra_frontend_origins' => null,
            'session.secure' => true,
            'session.http_only' => true,
            'session.same_site' => 'lax',
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.com',
            'mail.mailers.smtp.encryption' => 'tls',
        ]);
    }

    public function test_non_local_fails_closed_when_secure_session_cookies_are_disabled(): void
    {
        config([
            'app.env' => 'staging',
            'session.secure' => false,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SESSION_SECURE_COOKIE must be true');

        (new AppServiceProvider($this->app))->register();
    }

    public function test_non_local_boots_when_secure_session_cookies_are_enabled(): void
    {
        config([
            'app.env' => 'staging',
            'session.secure' => true,
        ]);

        (new AppServiceProvider($this->app))->register();

        $this->assertTrue(config('session.secure'));
    }

    public function test_local_allows_insecure_session_cookies(): void
    {
        config([
            'app.env' => 'local',
            'session.secure' => false,
        ]);

        (new AppServiceProvider($this->app))->register();

        $this->assertFalse(config('session.secure'));
    }
}
