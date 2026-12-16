<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Sign-in for browser tests without WorkOS (Pane#299). */
class TestSessionCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        User::query()->where('email', 'like', 'pane-test-%')->delete();

        config()->set('pane.test_login', true);
        config()->set('session.driver', 'file');
        config()->set('services.latte.application_id', (string) Str::uuid());
        config()->set('services.latte.frontend_url', 'https://latte.test');
        config()->set('services.latte.redirect_uris', ['https://latte.test/dashboard']);
    }

    #[DataProvider('roles')]
    public function test_the_printed_cookie_signs_in(string $role): void
    {
        $this->assertSame(0, Artisan::call('pane:test-session', ['--role' => $role]));
        $cookie = json_decode(Artisan::output(), true);

        // Without the cookie: nothing the command held in memory signs a request in.
        $this->newProcess();
        $this->withCredentials()->getJson('/api/v1/session')->assertStatus(401);

        $this->newProcess();
        $this->withCredentials()
            ->withUnencryptedCookie($cookie['name'], $cookie['value'])
            ->getJson('/api/v1/session')
            ->assertOk()
            ->assertJsonPath('data.user.attributes.email', "pane-test-{$role}@example.invalid")
            ->assertJsonPath('data.user.attributes.role', $role);
    }

    /** The test app outlives a request; a real one starts with no session or user in memory. */
    private function newProcess(): void
    {
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app['auth']->forgetGuards();
    }

    /** @return array<string, array{string}> */
    public static function roles(): array
    {
        return ['admin' => ['admin'], 'user' => ['user']];
    }

    #[DataProvider('closedInstalls')]
    public function test_it_is_refused_outside_local_and_testing_or_without_the_switch(string $environment, bool $switch): void
    {
        $this->app['env'] = $environment;
        config()->set('pane.test_login', $switch);

        $this->assertSame(1, Artisan::call('pane:test-session'));
        $this->assertStringContainsString('Refused', Artisan::output());
        $this->assertSame(0, User::query()->where('email', 'like', 'pane-test-%')->count());
    }

    /** @return array<string, array{string, bool}> */
    public static function closedInstalls(): array
    {
        return [
            'production' => ['production', true],
            'staging' => ['staging', true],
            'local without the switch' => ['local', false],
        ];
    }
}
