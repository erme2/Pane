<?php

namespace Tests\Feature\PaneAdmin;

use App\Models\AuditEvent;
use App\Models\PaneAdminInvitation;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\PaneAdminLifecycleService;
use App\Services\UserInvitationService;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Regression tests for the access boundaries that remain without organizations: invitation replay,
 * suspension and reactivation, session end on logout, and the audit trail of each. The cases that
 * the invitation, lifecycle and auth suites already cover (expired, revoked, email mismatch and
 * replay of an administrator invitation, final-administrator rule) are not repeated here.
 */
class AccessBoundaryRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        UserInvitation::query()->delete();
        PaneAdminInvitation::query()->delete();
        User::query()->delete();

        config()->set('services.workos.api_key', 'sk_test_123');
        config()->set('services.workos.client_id', 'client_123');
        config()->set('services.workos.redirect_uri', 'https://latte.test/auth/callback');
        config()->set('services.workos.provider', 'authkit');
        config()->set('services.latte.frontend_url', 'https://latte.test');
        config()->set('services.latte.redirect_uris', ['https://latte.test/dashboard']);
    }

    public function test_an_accepted_user_invitation_cannot_be_replayed(): void
    {
        $token = $this->inviteUser('replay@example.com');

        $this->completeLogin($token, 'replay@example.com')->assertOk();
        $this->app['auth']->guard()->logout();

        $this->completeLogin($token, 'replay@example.com')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'invitation_already_accepted');

        $this->assertSame(1, User::query()->where('email', 'replay@example.com')->count());
        $this->assertGuest();
    }

    public function test_an_accepted_user_invitation_cannot_be_replayed_by_another_identity(): void
    {
        $token = $this->inviteUser('owner@example.com');

        $this->completeLogin($token, 'owner@example.com')->assertOk();
        $this->app['auth']->guard()->logout();

        $this->completeLogin($token, 'thief@example.com')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'invitation_already_accepted');

        $this->assertFalse(User::query()->where('email', 'thief@example.com')->exists());
    }

    public function test_a_resent_user_invitation_link_replaces_the_old_one(): void
    {
        $admin = $this->makePaneUser(User::PANE_ADMINISTRATOR_USER_TYPE_ID);
        $this->withCsrfToken()->actingAs($admin);
        $old = $this->tokenFromUrl((string) $this->createInvitation('resend@example.com')->json('meta.invitation_url'));
        $invitationId = UserInvitation::query()->firstOrFail()->getKey();

        $resent = $this->withV1ApplicationSession()
            ->withHeader('Origin', 'https://latte.test')
            ->postJson('/api/v1/installation/user-invitations/'.$invitationId.'/resend')
            ->assertOk();
        $fresh = $this->tokenFromUrl((string) $resent->json('meta.invitation_url'));
        $this->app['auth']->guard()->logout();

        $this->assertNotSame($old, $fresh);
        $this->completeLogin($old, 'resend@example.com')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'invitation_invalid');
        $this->assertFalse(User::query()->where('email', 'resend@example.com')->exists());

        $this->completeLogin($fresh, 'resend@example.com')->assertOk();
    }

    public function test_user_invitation_events_are_audited_without_the_token(): void
    {
        $admin = $this->makePaneUser(User::PANE_ADMINISTRATOR_USER_TYPE_ID);
        $this->withCsrfToken()->actingAs($admin);
        $token = $this->tokenFromUrl((string) $this->createInvitation('audited@example.com')->json('meta.invitation_url'));
        $this->app['auth']->guard()->logout();

        $this->completeLogin($token, 'someone.else@example.com')->assertUnprocessable();
        $this->completeLogin($token, 'audited@example.com')->assertOk();

        $this->assertAudited('installation.user.invite', AuditEvent::OUTCOME_SUCCESS);
        $this->assertAudited('installation.user.invitation.accept', AuditEvent::OUTCOME_DENIED);
        $this->assertAudited('installation.user.invitation.accept', AuditEvent::OUTCOME_SUCCESS);
        $this->assertStringNotContainsString($token, AuditEvent::query()->get()->toJson());
    }

    public function test_revoking_a_user_invitation_is_audited_and_ends_the_link(): void
    {
        $admin = $this->makePaneUser(User::PANE_ADMINISTRATOR_USER_TYPE_ID);
        $this->withCsrfToken()->actingAs($admin);
        $token = $this->tokenFromUrl((string) $this->createInvitation('revoked@example.com')->json('meta.invitation_url'));

        app(UserInvitationService::class)->revoke($admin, UserInvitation::query()->firstOrFail());
        $this->app['auth']->guard()->logout();

        $this->completeLogin($token, 'revoked@example.com')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'invitation_revoked');
        $this->assertAudited('installation.user.invitation.revoke', AuditEvent::OUTCOME_SUCCESS);
    }

    public function test_suspending_and_reactivating_an_administrator_is_audited(): void
    {
        [$actor, $second] = $this->twoAdministrators();
        $lifecycle = app(PaneAdminLifecycleService::class);

        $lifecycle->suspendPaneAdministrator($actor, $second);
        $this->assertAudited('installation.admin.suspend', AuditEvent::OUTCOME_SUCCESS);

        $lifecycle->reactivatePaneAdministrator($actor, $second);
        $this->assertAudited('installation.admin.reactivate', AuditEvent::OUTCOME_SUCCESS);
    }

    public function test_a_suspended_administrators_session_stops_working_and_reactivation_restores_access(): void
    {
        [$actor, $second] = $this->twoAdministrators();
        $lifecycle = app(PaneAdminLifecycleService::class);

        $this->actingAs($second->fresh());
        $this->withV1ApplicationSession()
            ->withHeader('Origin', 'https://latte.test')
            ->getJson('/api/v1/session')
            ->assertOk();

        $lifecycle->suspendPaneAdministrator($actor, $second);

        // A new request loads the user again, so the stored is_active decides.
        $this->actingAs($second->fresh());
        $this->withV1ApplicationSession()
            ->withHeader('Origin', 'https://latte.test')
            ->getJson('/api/v1/session')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'authentication_required');
        $this->assertGuest();

        $lifecycle->reactivatePaneAdministrator($actor, $second);

        $this->actingAs($second->fresh());
        $this->withV1ApplicationSession()
            ->withHeader('Origin', 'https://latte.test')
            ->getJson('/api/v1/session')
            ->assertOk();
    }

    public function test_a_deactivated_standard_user_loses_the_session_on_the_next_request(): void
    {
        $user = $this->makePaneUser(User::STANDARD_USER_TYPE_ID);
        $user->forceFill(['is_active' => false])->save();

        $this->actingAs($user->fresh());
        $this->withV1ApplicationSession()
            ->withHeader('Origin', 'https://latte.test')
            ->getJson('/api/v1/session')
            ->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_a_suspended_administrator_cannot_sign_in_again_through_the_v1_callback(): void
    {
        [$actor, $second] = $this->twoAdministrators();
        app(PaneAdminLifecycleService::class)->suspendPaneAdministrator($actor, $second);
        $this->app['auth']->guard()->logout();

        $this->completeLogin(null, $second->email, 'user_second')->assertStatus(422);

        $this->assertFalse((bool) $second->fresh()->is_active);
        $this->assertGuest();
    }

    public function test_logging_out_ends_the_session(): void
    {
        $user = $this->makePaneUser(User::STANDARD_USER_TYPE_ID);
        $this->withCsrfToken()->actingAs($user);

        $response = $this->withV1ApplicationSession()
            ->withSession(['workos_session_id' => 'session_123'])
            ->withHeader('Origin', 'https://latte.test')
            ->deleteJson('/api/v1/session')
            ->assertOk();

        $this->assertGuest();
        $this->withV1ApplicationSession()
            ->withHeader('Origin', 'https://latte.test')
            ->getJson('/api/v1/session')
            ->assertUnauthorized();

        $event = AuditEvent::query()->where('action', 'auth.logout')->where('request_id', $response->headers->get('X-Request-Id'))->sole();
        $this->assertSame($user->getKey(), $event->real_actor_user_id);
        $this->assertSame('session', $event->metadata['session_kind']);
    }

    /**
     * @return array{0: User, 1: User}
     */
    private function twoAdministrators(): array
    {
        $lifecycle = app(PaneAdminLifecycleService::class);
        $actor = $lifecycle->bootstrapFirstAdministrator('root@example.com', 'Root Admin');
        $second = $lifecycle->acceptPaneAdministratorInvitation(
            $lifecycle->invitePaneAdministrator($actor, 'second@example.com')['token'],
            ['id' => 'user_second', 'email' => 'second@example.com', 'email_verified' => true]
        );

        return [$actor, $second];
    }

    private function inviteUser(string $email): string
    {
        $this->withCsrfToken()->actingAs($this->makePaneUser(User::PANE_ADMINISTRATOR_USER_TYPE_ID));
        $token = $this->tokenFromUrl((string) $this->createInvitation($email)->json('meta.invitation_url'));
        $this->app['auth']->guard()->logout();

        return $token;
    }

    private function createInvitation(string $email): TestResponse
    {
        return $this->withV1ApplicationSession()
            ->withHeader('Origin', 'https://latte.test')
            ->postJson('/api/v1/installation/user-invitations', ['email' => $email])
            ->assertCreated();
    }

    private function assertAudited(string $action, string $outcome): void
    {
        $this->assertTrue(
            AuditEvent::query()->where('action', $action)->where('outcome', $outcome)->exists(),
            "Expected an audit event {$action} with outcome {$outcome}."
        );
    }

    private function tokenFromUrl(string $url): string
    {
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return (string) $query['invitation_token'];
    }

    private function completeLogin(?string $token, string $email, ?string $workOsId = null): TestResponse
    {
        // A later Http::fake would otherwise lose to the stub from the previous login in the same test.
        $this->app->forgetInstance(Factory::class);
        Http::clearResolvedInstance(Factory::class);
        Http::fake([
            'api.workos.com/user_management/authenticate' => Http::response([
                'user' => [
                    'id' => $workOsId ?? 'user_'.md5($email),
                    'email' => $email,
                    'email_verified' => true,
                    'first_name' => 'Test',
                    'last_name' => 'Person',
                ],
                'session_id' => 'session_123',
                'organization_id' => 'org_123',
                'authentication_method' => 'sso',
            ]),
        ]);

        $session = array_merge($this->v1ApplicationSession(), [
            'workos_state' => 'expected_state',
            'workos_intended_url' => 'https://latte.test/dashboard',
        ]);

        if ($token !== null) {
            $session['pane_admin_invitation_token_hash'] = hash('sha256', $token);
        }

        return $this->withSession($session)
            ->withHeader('Origin', 'https://latte.test')
            ->postJson('/api/v1/auth/callback', ['code' => 'code_123', 'state' => 'expected_state']);
    }
}
