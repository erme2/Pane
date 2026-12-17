<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ApplicationRegistryService;
use Illuminate\Auth\SessionGuard;
use Illuminate\Console\Command;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Signs a reserved test user in without WorkOS, for browser tests against a local install (Pane#299).
 * A command, never a route: whoever can run it already has the server and its database.
 */
class TestSession extends Command
{
    protected $signature = 'pane:test-session {--role=user : Role of the test user: admin or user}';

    protected $description = 'Sign in a test user and print the session cookie (local and testing only).';

    public function handle(ApplicationRegistryService $applications): int
    {
        // An allow list of environments, so a mislabelled server stays closed.
        if (! $this->laravel->environment('local', 'testing') || config('pane.test_login') !== true) {
            $this->error('Refused: needs APP_ENV local or testing and PANE_TEST_LOGIN=true.');

            return self::FAILURE;
        }

        $role = $this->option('role');

        if (! in_array($role, [User::ROLE_ADMIN, User::ROLE_USER], true)) {
            $this->error('--role must be admin or user.');

            return self::FAILURE;
        }

        // The .invalid domain can never receive mail, so nobody can sign in as this user through WorkOS.
        $email = "pane-test-{$role}@example.invalid";
        $user = User::query()->firstOrNew(['email' => $email]);
        $user->fill([
            'user_type_id' => $role === User::ROLE_ADMIN ? User::PANE_ADMINISTRATOR_USER_TYPE_ID : User::STANDARD_USER_TYPE_ID,
            'name' => "Test {$role}",
            'is_active' => true,
        ]);

        if (! $user->exists) {
            $user->password = Str::random(64);
        }

        $user->save();

        $application = $applications->configuredLatteApplication();

        /** @var SessionGuard $guard */
        $guard = Auth::guard('web');

        // The same keys a WorkOS sign-in leaves in the session.
        $session = $this->laravel->make('session')->driver();
        $session->setId(null);
        $session->start();
        $session->put([
            $guard->getName() => $user->getAuthIdentifier(),
            'pane_v1_application_id' => $application->getKey(),
            'pane_v1_application_session_version' => $application->session_version,
        ]);
        $session->save();

        $name = (string) config('session.cookie');
        $encrypter = $this->laravel->make('encrypter');

        $this->line((string) json_encode([
            'name' => $name,
            'value' => $encrypter->encrypt(CookieValuePrefix::create($name, $encrypter->getKey()).$session->getId(), false),
            'email' => $email,
            'role' => $role,
        ]));

        return self::SUCCESS;
    }
}
