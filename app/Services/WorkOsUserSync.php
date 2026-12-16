<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Turns a WorkOS sign-in into a Pane user: accepts an invitation, links or creates the account under
 * the sign-up rules, and syncs the profile. Every sign-in path (browser callback, legacy callback and
 * native exchange) goes through here, so a rule lives in one place.
 */
class WorkOsUserSync
{
    public function __construct(
        private readonly PaneAdminLifecycleService $administrators,
        private readonly UserInvitationService $userInvitations,
    ) {}

    /**
     * @param  array<string, mixed>  $authentication
     * @param  array<string, mixed>  $workOsUser
     */
    public function sync(array $authentication, array $workOsUser, mixed $invitationTokenHash): User
    {
        if (is_string($invitationTokenHash)) {
            return $this->acceptInvitation($invitationTokenHash, $workOsUser, $authentication);
        }

        return DB::transaction(function () use ($authentication): User {
            $user = $this->existingUser($authentication);

            $this->assertCanActivate($user);

            return $this->syncExistingUser($user, $authentication);
        });
    }

    public function invitationErrorCode(InvalidArgumentException $exception): string
    {
        return match ($exception->getMessage()) {
            'Pane administrator invitation has expired.',
            'User invitation has expired.' => 'invitation_expired',
            'Pane administrator invitation was revoked.',
            'User invitation was revoked.' => 'invitation_revoked',
            'Pane administrator invitation was already accepted.',
            'User invitation was already accepted.' => 'invitation_already_accepted',
            'Pane administrator invitation email does not match the WorkOS identity.',
            'User invitation email does not match the WorkOS identity.' => 'invitation_email_mismatch',
            'An active account or invitation is required.' => 'membership_required',
            'Only active Pane administrators can access Burro.' => 'permission_denied',
            'Pane account is inactive.' => 'permission_denied',
            'The application origin is not allowed.' => 'application_not_allowed',
            default => 'invitation_invalid',
        };
    }

    /**
     * @param  array<string, mixed>  $workOsUser
     * @param  array<string, mixed>  $authentication
     */
    private function acceptInvitation(string $tokenHash, array $workOsUser, array $authentication): User
    {
        // The token hash is unique per table, so it is either a user invitation or an administrator one.
        if ($this->userInvitations->exists($tokenHash)) {
            return $this->userInvitations->acceptHash($tokenHash, $workOsUser, $authentication);
        }

        return $this->administrators->acceptPaneAdministratorInvitationHash(
            $tokenHash,
            $workOsUser,
            $authentication
        );
    }

    /**
     * @param  array<string, mixed>  $authentication
     */
    private function existingUser(array $authentication): User
    {
        $workOsUser = $authentication['user'] ?? [];
        $email = $this->normalizeEmail((string) ($workOsUser['email'] ?? ''));

        if (filled($workOsUser['id'] ?? null)) {
            $user = User::query()->where('workos_id', $workOsUser['id'])->lockForUpdate()->first();

            if ($user instanceof User) {
                return $user;
            }
        }

        $user = User::query()->where('email', $email)->lockForUpdate()->first();

        if (! $user instanceof User) {
            return $this->newOpenSignUpUser($workOsUser, $email);
        }

        // An account is linked by email only when WorkOS verified it, and an account that already
        // belongs to another WorkOS user is never taken over.
        if (($workOsUser['email_verified'] ?? false) !== true || filled($user->workos_id)) {
            throw new InvalidArgumentException('An active account or invitation is required.');
        }

        return $user;
    }

    /**
     * An unknown email becomes a standard user only when open sign-up is on (`pane.signup.open`, set by
     * the deploy) and WorkOS verified the email. Administrators always need an invitation.
     *
     * @param  array<string, mixed>  $workOsUser
     */
    private function newOpenSignUpUser(array $workOsUser, string $email): User
    {
        if (! config('pane.signup.open') || ($workOsUser['email_verified'] ?? false) !== true) {
            throw new InvalidArgumentException('An active account or invitation is required.');
        }

        return new User([
            'user_type_id' => User::STANDARD_USER_TYPE_ID,
            'email' => $email,
            'password' => Hash::make(Str::random(40)),
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $authentication
     */
    private function syncExistingUser(User $user, array $authentication): User
    {
        $workOsUser = $authentication['user'] ?? [];
        $email = $this->normalizeEmail((string) ($workOsUser['email'] ?? ''));
        $details = array_filter([
            'workos' => [
                'first_name' => $workOsUser['first_name'] ?? null,
                'last_name' => $workOsUser['last_name'] ?? null,
                'profile_picture_url' => $workOsUser['profile_picture_url'] ?? null,
                'external_id' => $workOsUser['external_id'] ?? null,
                'authentication_method' => $authentication['authentication_method'] ?? null,
            ],
        ]);

        $user->forceFill([
            'name' => $this->workOsDisplayName($workOsUser, $user->name ?: $email),
            'email' => $email,
            'email_verified_at' => ($workOsUser['email_verified'] ?? false) ? now() : $user->email_verified_at,
            'workos_id' => $workOsUser['id'] ?? $user->workos_id,
            'workos_organization_id' => $authentication['organization_id'] ?? null,
            'details' => array_replace_recursive($user->details ?? [], $details),
            'is_active' => $this->shouldActivateSyncedUser($user),
            'last_login_at' => now(),
        ])->save();

        return $user;
    }

    private function shouldActivateSyncedUser(User $user): bool
    {
        if (
            $user->exists
            && (int) $user->user_type_id === User::PANE_ADMINISTRATOR_USER_TYPE_ID
            && ! (bool) $user->is_active
        ) {
            return false;
        }

        return true;
    }

    private function assertCanActivate(User $user): void
    {
        if ((bool) $user->is_active) {
            return;
        }

        // A deactivated user is refused like an unknown one: only an invitation can bring them back.
        throw new InvalidArgumentException(
            (int) $user->user_type_id === User::PANE_ADMINISTRATOR_USER_TYPE_ID
                ? 'Pane account is inactive.'
                : 'An active account or invitation is required.'
        );
    }

    private function normalizeEmail(string $email): string
    {
        $normalized = strtolower(trim($email));

        if (! filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('WorkOS did not return a user email.');
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $workOsUser
     */
    private function workOsDisplayName(array $workOsUser, string $fallback): string
    {
        $name = trim(implode(' ', array_filter([
            $workOsUser['first_name'] ?? null,
            $workOsUser['last_name'] ?? null,
        ])));

        return $name !== '' ? $name : $fallback;
    }
}
