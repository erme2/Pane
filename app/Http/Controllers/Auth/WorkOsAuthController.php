<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\ApplicationRegistration;
use App\Models\AuditEvent;
use App\Models\DeviceToken;
use App\Models\User;
use App\Services\ApplicationRegistryService;
use App\Services\AuditEventService;
use App\Services\DeviceTokenService;
use App\Services\PaneAdminLifecycleService;
use App\Services\UserInvitationService;
use App\Services\WorkOsService;
use App\Support\LatteApplicationConfig;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;

class WorkOsAuthController extends Controller
{
    private const STATE_COOKIE = 'pane_workos_state';

    private const INVITATION_TOKEN_HASH_COOKIE = 'pane_workos_invitation';

    private const V1_APPLICATION_SESSION_KEY = 'pane_v1_application_id';

    private const V1_APPLICATION_SESSION_VERSION_KEY = 'pane_v1_application_session_version';

    private const PANE_ADMIN_INVITATION_TOKEN_HASH_SESSION_KEY = 'pane_admin_invitation_token_hash';

    public function __construct(
        private readonly WorkOsService $workOs,
        private readonly PaneAdminLifecycleService $administrators,
        private readonly UserInvitationService $userInvitations,
        private readonly ApplicationRegistryService $applications,
        private readonly DeviceTokenService $deviceTokens,
        private readonly AuditEventService $audit,
    ) {}

    public function loginUrl(Request $request): JsonResponse
    {
        return $this->loginIntentResponse($request, false);
    }

    public function csrfCookie(Request $request): Response
    {
        $request->session()->regenerateToken();

        return $this->versionedNoContentResponse($request);
    }

    public function loginIntent(Request $request): JsonResponse
    {
        return $this->loginIntentResponse($request, true);
    }

    public function session(Request $request): JsonResponse
    {
        return $this->versionedAuthenticatedResponse($request);
    }

    public function destroySession(Request $request): JsonResponse
    {
        $device = $this->deviceTokens->deviceForRequest($request);

        if ($device instanceof DeviceToken) {
            // A native client signs out this device only; there is no cookie session to end.
            $application = $this->activeSessionApplication($request);
            $workOsSessionId = $device->workos_session_id;
            $logoutUrl = $application instanceof ApplicationRegistration && filled($workOsSessionId)
                ? $this->workOs->logoutUrl($workOsSessionId, $application)
                : null;
            $requestId = $this->requestId($request);

            $this->deviceTokens->revoke($device);
            $this->recordLogout($request, $device->user_id, $requestId, 'native');

            return response()->json([
                'data' => ['logout_url' => $logoutUrl],
                'meta' => ['request_id' => $requestId],
            ])->header('X-Request-Id', $requestId);
        }

        $application = $this->activeSessionApplication($request);

        if ($application instanceof JsonResponse) {
            return $application;
        }

        $workOsSessionId = $request->session()->get('workos_session_id');

        if (! is_string($workOsSessionId) || ! filled($workOsSessionId)) {
            return $this->versionedErrorResponse(
                $request,
                'provider_session_missing',
                'The WorkOS session cannot be closed because Pane did not retain its session id.',
                Response::HTTP_CONFLICT
            );
        }

        $logoutUrl = $this->workOs->logoutUrl($workOsSessionId, $application);
        $requestId = $this->requestId($request);

        $userId = Auth::guard()->id();

        Auth::guard()->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $this->recordLogout($request, is_int($userId) ? $userId : null, $requestId, 'session');

        return response()->json([
            'data' => [
                'logout_url' => $logoutUrl,
            ],
            'meta' => [
                'request_id' => $requestId,
            ],
        ])->header('X-Request-Id', $requestId);
    }

    /** Audits the end of a session; `$kind` says whether a cookie session or a native device was revoked. */
    private function recordLogout(Request $request, int|string|null $userId, string $requestId, string $kind): void
    {
        $user = $userId === null ? null : User::query()->find($userId);

        $this->audit->record('auth.logout', AuditEvent::OUTCOME_SUCCESS, [
            'real_actor' => $user,
            'effective_user' => $user,
            'resource_ids' => ['user_id' => $userId],
            'request_id' => $requestId,
            'metadata' => ['session_kind' => $kind],
        ]);
    }

    private function loginIntentResponse(Request $request, bool $versioned): JsonResponse
    {
        $application = $versioned ? $this->requestApplication($request) : null;

        if ($application instanceof JsonResponse) {
            return $application;
        }

        $intendedRedirectUrl = $versioned
            ? $this->versionedIntendedRedirectUrl($request, $application)
            : $this->intendedRedirectUrl($request);

        if ($intendedRedirectUrl instanceof JsonResponse) {
            return $intendedRedirectUrl;
        }

        $invitationTokenHash = $versioned ? $this->versionedInvitationTokenHash($request) : null;

        if ($invitationTokenHash instanceof JsonResponse) {
            return $invitationTokenHash;
        }

        $this->workOs->ensureConfigured();

        $state = $this->workOs->makeState();

        $request->session()->put('workos_state', $state);
        $request->session()->put('workos_intended_url', $intendedRedirectUrl);

        if ($versioned) {
            $request->session()->put(self::V1_APPLICATION_SESSION_KEY, $application->getKey());
            $request->session()->put(self::V1_APPLICATION_SESSION_VERSION_KEY, $application->session_version);

            if (is_string($invitationTokenHash)) {
                $request->session()->put(self::PANE_ADMIN_INVITATION_TOKEN_HASH_SESSION_KEY, $invitationTokenHash);
            } else {
                $request->session()->forget(self::PANE_ADMIN_INVITATION_TOKEN_HASH_SESSION_KEY);
            }
        }

        $intent = [
            'authorization_url' => $this->workOs->authorizationUrl($state, $application),
            'state' => $state,
        ];
        $requestId = $this->requestId($request);
        $payload = $versioned
            ? ['data' => $intent, 'meta' => ['request_id' => $requestId]]
            : $intent;

        $response = response()->json($payload)
            ->cookie(self::STATE_COOKIE, $state, 10, '/', null, false, true, false, 'lax');

        if ($versioned && is_string($invitationTokenHash)) {
            $response->cookie(
                self::INVITATION_TOKEN_HASH_COOKIE,
                $state.'|'.$invitationTokenHash,
                10,
                '/',
                null,
                false,
                true,
                false,
                'lax'
            );
        } else {
            $response->cookie(Cookie::forget(self::INVITATION_TOKEN_HASH_COOKIE));
        }

        return $versioned
            ? $response->header('X-Request-Id', $requestId)
            : $response;
    }

    public function login(Request $request): RedirectResponse
    {
        $response = $this->loginUrl($request)->getData(true);

        return redirect()->away($response['authorization_url']);
    }

    public function callback(Request $request): RedirectResponse|Response
    {
        if ($request->filled('error')) {
            return redirect('/')
                ->withErrors(['workos' => $request->query('error_description', $request->query('error'))]);
        }

        $response = $this->completeCallback($request);

        if ($response->getStatusCode() !== Response::HTTP_OK) {
            return response($response->getData(true)['message'], $response->getStatusCode());
        }

        return redirect()->to($request->session()->pull('workos_intended_url', url('/')));
    }

    public function completeCallback(Request $request): JsonResponse
    {
        return $this->completeCallbackResponse($request, false);
    }

    public function completeV1Callback(Request $request): JsonResponse
    {
        return $this->completeCallbackResponse($request, true);
    }

    /**
     * `POST /api/v1/auth/native/exchange` (Pane#130): a native app signs in with WorkOS itself (its own
     * PKCE verifier and `sweegly://auth/callback` redirect), then posts the `code`, its `code_verifier`
     * and the `state` here. Pane exchanges the code, applies the same membership and invitation rules
     * as the browser flow, and returns a per-device access and refresh token. No cookie is set.
     * Pane stores no WorkOS token. The app checks that the returned `state` is its own.
     */
    public function exchangeNative(Request $request): JsonResponse
    {
        $body = $this->requestBody($request);
        $unsupported = array_diff(array_keys($body), ['code', 'code_verifier', 'state', 'device_label', 'invitation_token']);

        if ($unsupported !== []) {
            return $this->nativeInvalid($request, 'The '.reset($unsupported).' field is not supported.');
        }

        $code = $body['code'] ?? null;
        $verifier = $body['code_verifier'] ?? null;
        $state = $body['state'] ?? null;
        $label = $body['device_label'] ?? null;

        if (! is_string($code) || $code === '' || strlen($code) > 2048) {
            return $this->nativeInvalid($request, 'The code field is required.');
        }

        // RFC 7636: 43 to 128 characters from the unreserved set.
        if (! is_string($verifier) || preg_match('/\A[A-Za-z0-9\-._~]{43,128}\z/', $verifier) !== 1) {
            return $this->nativeInvalid($request, 'The code_verifier field must be a PKCE code verifier.');
        }

        if (! is_string($state) || $state === '' || strlen($state) > 255) {
            return $this->nativeInvalid($request, 'The state field is required.');
        }

        if ($label !== null && (! is_string($label) || mb_strlen($label) > 100)) {
            return $this->nativeInvalid($request, 'The device_label field must be text of at most 100 characters.');
        }

        $invitationTokenHash = $this->versionedInvitationTokenHash($request);

        if ($invitationTokenHash instanceof JsonResponse) {
            return $invitationTokenHash;
        }

        $this->workOs->ensureConfigured();

        try {
            $authentication = $this->workOs->authenticateWithCode($code, $request->ip(), $request->userAgent(), $verifier);
        } catch (RequestException) {
            return $this->versionedErrorResponse($request, 'invalid_request', 'The WorkOS callback was rejected.', Response::HTTP_BAD_REQUEST);
        }

        $workOsUser = is_array($authentication['user'] ?? null) ? $authentication['user'] : [];

        if (! filled($workOsUser['email'] ?? null)) {
            return $this->nativeInvalid($request, 'WorkOS did not return a user email.');
        }

        try {
            $user = $this->syncResolvedUser($authentication, $workOsUser, $invitationTokenHash);
        } catch (InvalidArgumentException $exception) {
            return $this->versionedErrorResponse(
                $request,
                $this->invitationErrorCode($exception),
                $exception->getMessage(),
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        if (! (bool) $user->is_active) {
            return $this->versionedErrorResponse($request, 'permission_denied', 'Pane account is inactive.', Response::HTTP_FORBIDDEN);
        }

        $issued = $this->deviceTokens->issue(
            $user,
            is_string($label) && trim($label) !== '' ? trim($label) : null,
            $this->workOsSessionId($authentication)
        );
        $requestId = $this->requestId($request);

        return response()->json([
            'data' => $this->nativeTokenResource($issued) + [
                'state' => $state,
                'user' => $this->userResource($user),
                'application' => $this->applicationResource($this->applications->configuredLatteApplication()),
            ],
            'meta' => ['request_id' => $requestId],
        ], Response::HTTP_CREATED)->header('X-Request-Id', $requestId)->header('Cache-Control', 'no-store');
    }

    /**
     * @param  array{device: DeviceToken, access_token: string, refresh_token: string}  $issued
     * @return array<string, mixed>
     */
    public static function nativeTokenResource(array $issued): array
    {
        $tokens = app(DeviceTokenService::class);

        return [
            'device_id' => $issued['device']->device_id,
            'token_type' => 'Bearer',
            'access_token' => $issued['access_token'],
            'expires_in' => $tokens->accessTtl(),
            'refresh_token' => $issued['refresh_token'],
            'refresh_expires_in' => $tokens->refreshTtl(),
        ];
    }

    private function nativeInvalid(Request $request, string $message): JsonResponse
    {
        return $this->versionedErrorResponse($request, 'validation_failed', $message, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    private function completeCallbackResponse(Request $request, bool $versioned): JsonResponse
    {
        if ($request->filled('error')) {
            return $this->callbackErrorResponse(
                $request,
                $versioned,
                $this->providerCallbackErrorMessage($request, $versioned),
                Response::HTTP_BAD_REQUEST,
                'invalid_request'
            );
        }

        if (! $request->filled('code')) {
            return $this->callbackErrorResponse(
                $request,
                $versioned,
                'Missing WorkOS authorization code.',
                Response::HTTP_BAD_REQUEST,
                'invalid_request'
            );
        }

        $state = (string) $request->input('state');
        $sessionState = (string) $request->session()->get('workos_state');
        $cookieState = (string) $request->cookie(self::STATE_COOKIE);
        $stateIsValid = (filled($sessionState) && hash_equals($sessionState, $state))
            || (filled($cookieState) && hash_equals($cookieState, $state));

        if (! $stateIsValid) {
            // React StrictMode mounts effects twice in development. If the first
            // callback already completed, return the resulting session instead
            // of attempting to exchange the one-time WorkOS code again.
            if ($request->user() && hash_equals(
                (string) $request->session()->get('workos_completed_state'),
                $state
            )) {
                return $versioned
                    ? $this->versionedAuthenticatedResponse($request)
                    : $this->authenticatedResponse($request);
            }

            return $this->callbackErrorResponse(
                $request,
                $versioned,
                'Invalid WorkOS state.',
                Response::HTTP_BAD_REQUEST,
                'invalid_request'
            );
        }

        $authentication = $this->workOs->authenticateWithCode(
            $request->input('code'),
            $request->ip(),
            $request->userAgent()
        );

        if (! filled($authentication['user']['email'] ?? null)) {
            return $this->callbackErrorResponse(
                $request,
                $versioned,
                'WorkOS did not return a user email.',
                $versioned ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_BAD_REQUEST,
                'validation_failed'
            );
        }

        $invitationTokenHash = $versioned
            ? $this->versionedCallbackInvitationTokenHash($request, $state)
            : null;
        $workOsUser = is_array($authentication['user'] ?? null) ? $authentication['user'] : [];

        try {
            $user = $versioned
                ? $this->syncVersionedUser($request, $authentication, $workOsUser, $invitationTokenHash)
                : $this->syncUser($authentication);
        } catch (InvalidArgumentException $exception) {
            $request->session()->forget(self::PANE_ADMIN_INVITATION_TOKEN_HASH_SESSION_KEY);
            Cookie::queue(Cookie::forget(self::INVITATION_TOKEN_HASH_COOKIE));

            $errorCode = $this->invitationErrorCode($exception);

            if ($versioned && $errorCode === 'membership_required') {
                return $this->membershipRefusedResponse($request, $authentication, $exception->getMessage());
            }

            return $this->callbackErrorResponse(
                $request,
                $versioned,
                $exception->getMessage(),
                Response::HTTP_UNPROCESSABLE_ENTITY,
                $errorCode
            );
        }

        if (! (bool) $user->is_active) {
            return $this->callbackErrorResponse(
                $request,
                $versioned,
                'Pane account is inactive.',
                Response::HTTP_FORBIDDEN,
                'permission_denied'
            );
        }

        Auth::login($user);

        $request->session()->regenerate();
        $request->session()->forget([
            'workos_state',
            self::PANE_ADMIN_INVITATION_TOKEN_HASH_SESSION_KEY,
        ]);
        $request->session()->put([
            'workos_completed_state' => $state,
            'workos_session_id' => $this->workOsSessionId($authentication),
            'workos_organization_id' => $authentication['organization_id'] ?? null,
        ]);

        Cookie::queue(Cookie::forget(self::STATE_COOKIE));
        Cookie::queue(Cookie::forget(self::INVITATION_TOKEN_HASH_COOKIE));

        return $versioned
            ? $this->versionedAuthenticatedResponse($request)
            : $this->authenticatedResponse($request);
    }

    public function user(Request $request): JsonResponse
    {
        return $this->authenticatedResponse($request);
    }

    private function authenticatedResponse(Request $request): JsonResponse
    {
        return response()->json([
            'user' => $request->user(),
            'workos_organization_id' => $request->session()->get('workos_organization_id'),
        ]);
    }

    private function versionedAuthenticatedResponse(Request $request): JsonResponse
    {
        $user = $request->user();
        $application = $this->activeSessionApplication($request);

        if ($application instanceof JsonResponse) {
            return $application;
        }

        $requestId = $this->requestId($request);

        return response()->json([
            'data' => [
                'mode' => 'latte',
                'user' => $this->userResource($user),
                'application' => $this->applicationResource($application),
            ],
            'meta' => ['request_id' => $requestId],
        ])->header('X-Request-Id', $requestId);
    }

    private function versionedUserId(User $user): string
    {
        return (string) ($user->getAttribute('uuid')
            ?: Uuid::uuid5(Uuid::NAMESPACE_URL, 'pane:user:'.$user->getKey()));
    }

    private function activeSessionApplication(Request $request): ApplicationRegistration|JsonResponse
    {
        // A native client has no browser origin: it works as the install's primary application.
        if ($this->deviceTokens->deviceForRequest($request) instanceof DeviceToken) {
            return $this->applications->configuredLatteApplication();
        }

        $sessionApplicationId = $request->session()->get(self::V1_APPLICATION_SESSION_KEY);

        if (! is_string($sessionApplicationId)) {
            return $this->versionedErrorResponse(
                $request,
                'application_not_allowed',
                'The application origin is not allowed.',
                Response::HTTP_FORBIDDEN
            );
        }

        $application = $this->applications->activeApplicationForSessionRequest(
            $sessionApplicationId,
            $request->session()->get(self::V1_APPLICATION_SESSION_VERSION_KEY),
            $request->headers->get('Origin')
        );

        if (! $application instanceof ApplicationRegistration) {
            return $this->versionedErrorResponse(
                $request,
                'application_not_allowed',
                'The application origin is not allowed.',
                Response::HTTP_FORBIDDEN
            );
        }

        return $application;
    }

    private function requestApplication(Request $request): ApplicationRegistration|JsonResponse
    {
        $origin = $request->header('Origin');

        if (! is_string($origin)) {
            return $this->versionedErrorResponse(
                $request,
                'application_not_allowed',
                'The application origin is not allowed.',
                Response::HTTP_FORBIDDEN
            );
        }

        $application = $this->applications->activeApplicationForOrigin($origin);

        return $application instanceof ApplicationRegistration
            ? $application
            : $this->versionedErrorResponse(
                $request,
                'application_not_allowed',
                'The application origin is not allowed.',
                Response::HTTP_FORBIDDEN
            );
    }

    private function versionedErrorResponse(
        Request $request,
        string $code,
        string $message,
        int $status,
        ?string $logoutUrl = null
    ): JsonResponse {
        $requestId = $this->requestId($request);

        return response()->json([
            'error' => array_filter([
                'code' => $code,
                'message' => $message,
                'request_id' => $requestId,
                'logout_url' => $logoutUrl,
            ], fn ($value) => $value !== null),
        ], $status)->header('X-Request-Id', $requestId);
    }

    /**
     * No Pane session exists for a refused sign-in, so the WorkOS session id
     * from this callback is the only way to let the frontend end that session.
     *
     * @param  array<string, mixed>  $authentication
     */
    private function membershipRefusedResponse(Request $request, array $authentication, string $message): JsonResponse
    {
        $application = $this->activeSessionApplication($request);
        $sessionId = $this->workOsSessionId($authentication);
        $logoutUrl = $application instanceof ApplicationRegistration && is_string($sessionId)
            ? $this->workOs->logoutUrl($sessionId, $application)
            : null;

        return $this->versionedErrorResponse(
            $request,
            'membership_required',
            $message,
            Response::HTTP_UNPROCESSABLE_ENTITY,
            $logoutUrl
        );
    }

    private function callbackErrorResponse(
        Request $request,
        bool $versioned,
        string $message,
        int $status,
        string $code
    ): JsonResponse {
        if ($versioned) {
            return $this->versionedErrorResponse($request, $code, $message, $status);
        }

        return response()->json(['message' => $message], $status);
    }

    private function providerCallbackErrorMessage(Request $request, bool $versioned): string
    {
        if ($versioned) {
            return 'The WorkOS callback was rejected.';
        }

        return (string) $request->input('error_description', $request->input('error'));
    }

    private function requestId(Request $request): string
    {
        $requestId = $request->header('X-Request-Id');

        return is_string($requestId) && Str::isUuid($requestId)
            ? $requestId
            : (string) Str::uuid();
    }

    private function versionedNoContentResponse(Request $request): Response
    {
        return response()->noContent()
            ->header('X-Request-Id', $this->requestId($request));
    }

    private function intendedRedirectUrl(Request $request): string
    {
        $fallback = $this->workOs->logoutReturnTo();
        $redirectTo = $request->input('redirect_to', $request->query('redirect_to'));

        if (! is_string($redirectTo) || blank($redirectTo)) {
            return $fallback;
        }

        if (str_starts_with($redirectTo, '/') && ! str_starts_with($redirectTo, '//')) {
            return $redirectTo;
        }

        if (! filter_var($redirectTo, FILTER_VALIDATE_URL)) {
            return $fallback;
        }

        $allowedOrigins = array_filter(array_merge([
            config('services.workos.return_to'),
            config('app.url'),
        ], config('cors.allowed_origins', [])));

        foreach ($allowedOrigins as $allowedOrigin) {
            if ($this->sameOrigin($redirectTo, $allowedOrigin)) {
                return $redirectTo;
            }
        }

        return $fallback;
    }

    private function versionedIntendedRedirectUrl(Request $request, ApplicationRegistration $application): string|JsonResponse
    {
        $body = $this->requestBody($request);
        $unsupportedFields = array_values(array_diff(array_keys($body), ['redirect_to', 'invitation_token']));

        if ($unsupportedFields !== []) {
            sort($unsupportedFields);

            return $this->versionedErrorResponse(
                $request,
                'validation_failed',
                'The '.$unsupportedFields[0].' field is not supported.',
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $redirectTo = $body['redirect_to'] ?? null;

        if (! is_string($redirectTo) || blank($redirectTo)) {
            return $this->versionedErrorResponse(
                $request,
                'validation_failed',
                'The redirect_to field is required.',
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $normalizedRedirectTo = LatteApplicationConfig::normalizeRedirectUri($redirectTo);

        if ($normalizedRedirectTo === null) {
            return $this->versionedErrorResponse(
                $request,
                'validation_failed',
                'The redirect_to field must be a valid redirect URI.',
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        if (! in_array($normalizedRedirectTo, $application->redirect_uris, true)) {
            return $this->versionedErrorResponse(
                $request,
                'redirect_not_allowed',
                'The redirect_to URL is not allowed.',
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        return $normalizedRedirectTo;
    }

    /**
     * @return array{id: string, type: string, attributes: array<string, string>}
     */
    private function userResource(User $user): array
    {
        $email = (string) $user->getAttribute('email');

        return [
            'id' => $this->versionedUserId($user),
            'type' => 'user',
            'attributes' => [
                'email' => $email,
                'name' => (string) ($user->getAttribute('name') ?: $email),
                'role' => $user->role(),
                'terms_version' => $user->terms_version,
                'terms_accepted_at' => $user->terms_accepted_at?->toJSON(),
            ],
        ];
    }

    /**
     * @return array{id: string, type: string, attributes: array<string, mixed>}
     */
    private function applicationResource(ApplicationRegistration $application): array
    {
        $attributes = [
            'kind' => $application->kind,
            'name' => $application->name,
            'trusted_origin' => $application->trusted_origin,
            'redirect_uris' => array_values($application->redirect_uris),
            'status' => $application->status,
        ];

        return [
            'id' => (string) $application->getKey(),
            'type' => 'application',
            'attributes' => $attributes,
        ];
    }

    private function versionedInvitationTokenHash(Request $request): string|JsonResponse|null
    {
        $body = $this->requestBody($request);
        $token = $body['invitation_token'] ?? null;

        if ($token === null) {
            return null;
        }

        if (! is_string($token) || blank($token) || strlen($token) > 255) {
            return $this->versionedErrorResponse(
                $request,
                'validation_failed',
                'The invitation_token field must be a valid invitation token.',
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        return hash('sha256', $token);
    }

    private function versionedCallbackInvitationTokenHash(Request $request, string $state): ?string
    {
        $sessionHash = $request->session()->get(self::PANE_ADMIN_INVITATION_TOKEN_HASH_SESSION_KEY);

        if (is_string($sessionHash) && preg_match('/\A[a-f0-9]{64}\z/', $sessionHash) === 1) {
            return $sessionHash;
        }

        $cookie = $request->cookie(self::INVITATION_TOKEN_HASH_COOKIE);

        if (! is_string($cookie) || ! str_contains($cookie, '|')) {
            return null;
        }

        [$cookieState, $cookieHash] = explode('|', $cookie, 2);

        if (
            ! filled($cookieState)
            || ! hash_equals($cookieState, $state)
            || preg_match('/\A[a-f0-9]{64}\z/', $cookieHash) !== 1
        ) {
            return null;
        }

        return $cookieHash;
    }

    /**
     * @param  array<string, mixed>  $authentication
     */
    private function workOsSessionId(array $authentication): ?string
    {
        $sessionId = $authentication['session_id'] ?? null;

        if (is_string($sessionId) && filled($sessionId)) {
            return $sessionId;
        }

        $accessToken = $authentication['access_token'] ?? null;

        if (! is_string($accessToken) || substr_count($accessToken, '.') < 2) {
            return null;
        }

        [, $payload] = explode('.', $accessToken, 3);
        $decoded = base64_decode(strtr($payload, '-_', '+/'), true);

        if (! is_string($decoded)) {
            return null;
        }

        $claims = json_decode($decoded, true);
        $sid = is_array($claims) ? ($claims['sid'] ?? null) : null;

        return is_string($sid) && filled($sid) ? $sid : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function requestBody(Request $request): array
    {
        return $request->isJson()
            ? $request->json()->all()
            : $request->request->all();
    }

    private function sameOrigin(string $url, string $allowedOrigin): bool
    {
        $urlParts = parse_url($url);
        $allowedParts = parse_url($allowedOrigin);

        if (! isset($urlParts['scheme'], $urlParts['host'], $allowedParts['scheme'], $allowedParts['host'])) {
            return false;
        }

        return strtolower($urlParts['scheme']) === strtolower($allowedParts['scheme'])
            && strtolower($urlParts['host']) === strtolower($allowedParts['host'])
            && $this->originPort($urlParts) === $this->originPort($allowedParts);
    }

    /**
     * @param  array{scheme?: string, port?: int}  $parts
     */
    private function originPort(array $parts): ?int
    {
        if (isset($parts['port'])) {
            return $parts['port'];
        }

        return match (strtolower($parts['scheme'] ?? '')) {
            'http' => 80,
            'https' => 443,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $authentication
     */
    private function syncUser(array $authentication): User
    {
        $workOsUser = $authentication['user'] ?? [];
        $email = $workOsUser['email'];

        $details = [
            'workos' => [
                'first_name' => $workOsUser['first_name'] ?? null,
                'last_name' => $workOsUser['last_name'] ?? null,
                'profile_picture_url' => $workOsUser['profile_picture_url'] ?? null,
                'external_id' => $workOsUser['external_id'] ?? null,
                'authentication_method' => $authentication['authentication_method'] ?? null,
            ],
        ];

        $user = User::query()
            ->when($workOsUser['id'] ?? null, fn ($query, $workOsId) => $query->where('workos_id', $workOsId))
            ->orWhere('email', $email)
            ->first();

        if (! $user) {
            $user = new User([
                'email' => $email,
                'password' => Hash::make(Str::random(40)),
            ]);
        }

        $user->forceFill([
            'user_type_id' => $user->user_type_id ?: User::STANDARD_USER_TYPE_ID,
            'name' => $email,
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

    /**
     * @param  array<string, mixed>  $authentication
     * @param  array<string, mixed>  $workOsUser
     */
    private function syncVersionedUser(
        Request $request,
        array $authentication,
        array $workOsUser,
        mixed $invitationTokenHash
    ): User {
        $application = $this->activeSessionApplication($request);

        if ($application instanceof JsonResponse) {
            throw new InvalidArgumentException('The application origin is not allowed.');
        }

        return $this->syncResolvedUser($authentication, $workOsUser, $invitationTokenHash);
    }

    /**
     * @param  array<string, mixed>  $authentication
     * @param  array<string, mixed>  $workOsUser
     */
    private function syncResolvedUser(array $authentication, array $workOsUser, mixed $invitationTokenHash): User
    {
        if (is_string($invitationTokenHash)) {
            return $this->acceptVersionedInvitation($invitationTokenHash, $workOsUser, $authentication);
        }

        return DB::transaction(function () use ($authentication): User {
            $user = $this->existingVersionedUser($authentication);

            $this->assertVersionedUserCanActivate($user);

            return $this->syncExistingVersionedUser($user, $authentication);
        });
    }

    /**
     * @param  array<string, mixed>  $workOsUser
     * @param  array<string, mixed>  $authentication
     */
    private function acceptVersionedInvitation(
        string $tokenHash,
        array $workOsUser,
        array $authentication
    ): User {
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
    private function existingVersionedUser(array $authentication): User
    {
        $workOsUser = $authentication['user'] ?? [];
        $email = $this->normalizeEmail((string) ($workOsUser['email'] ?? ''));

        $user = User::query()
            ->where(function ($query) use ($workOsUser, $email): void {
                if (filled($workOsUser['id'] ?? null)) {
                    $query->where('workos_id', $workOsUser['id'])
                        ->orWhere('email', $email);

                    return;
                }

                $query->where('email', $email);
            })
            ->lockForUpdate()
            ->first();

        if (! $user instanceof User) {
            return $this->newOpenSignUpUser($workOsUser, $email);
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
    private function syncExistingVersionedUser(User $user, array $authentication): User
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

    private function assertVersionedUserCanActivate(User $user): void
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

    private function invitationErrorCode(InvalidArgumentException $exception): string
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

    private function normalizeEmail(string $email): string
    {
        $normalized = strtolower(trim($email));

        if (! filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('WorkOS did not return a user email.');
        }

        return $normalized;
    }

    private function workOsDisplayName(array $workOsUser, string $fallback): string
    {
        $name = trim(implode(' ', array_filter([
            $workOsUser['first_name'] ?? null,
            $workOsUser['last_name'] ?? null,
        ])));

        return $name !== '' ? $name : $fallback;
    }
}
