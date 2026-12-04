<?php

namespace App\Support;

use Illuminate\Contracts\Config\Repository;

/**
 * Settings a production install must not boot with (Pane#208). Each problem names the env variable to fix and never
 * prints a secret value.
 */
final class ProductionConfigGuard
{
    private const PLACEHOLDERS = ['sk_', 'client_', 'base64:'];

    private const UNDELIVERABLE_MAILERS = ['log', 'array'];

    /**
     * @return array<int, string>
     */
    public static function problems(Repository $config): array
    {
        $problems = [];

        if ($config->get('app.debug') === true) {
            $problems[] = 'APP_DEBUG must be false when APP_ENV is production.';
        }

        if (self::blank($config->get('app.key'))) {
            $problems[] = 'APP_KEY is missing.';
        }

        foreach (['api_key' => 'WORKOS_API_KEY', 'client_id' => 'WORKOS_CLIENT_ID', 'redirect_uri' => 'WORKOS_REDIRECT_URI'] as $key => $env) {
            if (self::blank($config->get('services.workos.'.$key))) {
                $problems[] = $env.' is missing.';
            }
        }

        $redirectUri = $config->get('services.workos.redirect_uri');

        if (! self::blank($redirectUri) && ! self::isHttpsUrl($redirectUri)) {
            $problems[] = 'WORKOS_REDIRECT_URI must be an https URL.';
        }

        if ($config->get('session.secure') !== true) {
            $problems[] = 'SESSION_SECURE_COOKIE must be true (it also protects the CSRF cookie).';
        }

        if ($config->get('session.http_only') !== true) {
            $problems[] = 'The session cookie must be HTTP only.';
        }

        if (! in_array($config->get('session.same_site'), ['lax', 'strict'], true)) {
            $problems[] = 'The session and CSRF cookies must use SameSite lax or strict.';
        }

        return [...$problems, ...self::frontendProblems($config), ...self::mailProblems($config)];
    }

    /**
     * @return array<int, string>
     */
    private static function frontendProblems(Repository $config): array
    {
        $problems = [];

        if (! self::isHttpsUrl($config->get('services.latte.frontend_url'))) {
            $problems[] = 'FRONTEND_URL must be a valid https URL.';
        }

        foreach (self::entries($config->get('services.latte.redirect_uris'), ',') as $uri) {
            if (! self::isHttpsUrl($uri)) {
                $problems[] = 'LATTE_REDIRECT_URIS has an invalid or non-https entry.';

                break;
            }
        }

        foreach (self::entries($config->get('services.latte.extra_frontend_origins'), ';') as $entry) {
            $parts = explode('|', $entry, 2);

            $valid = self::isHttpsOrigin($parts[0]);

            foreach (self::entries($parts[1] ?? '', ',') as $url) {
                $valid = $valid && self::isHttpsUrl($url);
            }

            if (! $valid) {
                $problems[] = 'PANE_EXTRA_FRONTEND_ORIGINS has an invalid or non-https entry.';

                break;
            }
        }

        return $problems;
    }

    /**
     * @return array<int, string>
     */
    private static function mailProblems(Repository $config): array
    {
        $mailer = $config->get('mail.default');

        if (self::blank($mailer) || in_array($mailer, self::UNDELIVERABLE_MAILERS, true)) {
            return ['MAIL_MAILER must be a real mailer (not log or array) in production.'];
        }

        if ($mailer !== 'smtp') {
            return [];
        }

        $problems = [];

        if (self::blank($config->get('mail.mailers.smtp.host'))) {
            $problems[] = 'MAIL_HOST is missing.';
        }

        if (! in_array($config->get('mail.mailers.smtp.encryption'), ['tls', 'ssl'], true)) {
            $problems[] = 'MAIL_ENCRYPTION must be tls or ssl for smtp.';
        }

        return $problems;
    }

    private static function blank(mixed $value): bool
    {
        return ! is_string($value) || in_array(trim($value), ['', ...self::PLACEHOLDERS], true);
    }

    private static function isHttpsUrl(mixed $value): bool
    {
        return is_string($value)
            && str_starts_with(strtolower(trim($value)), 'https://')
            && LatteApplicationConfig::normalizeRedirectUri($value) !== null;
    }

    /** Same parser the runtime uses for frontend origins, so a value the guard accepts is never silently dropped. */
    private static function isHttpsOrigin(string $value): bool
    {
        return str_starts_with(strtolower(trim($value)), 'https://')
            && LatteApplicationConfig::normalizeOrigin($value) !== null;
    }

    /**
     * @return array<int, string>
     */
    private static function entries(mixed $value, string $separator): array
    {
        if (is_array($value)) {
            return array_values(array_filter($value, is_string(...)));
        }

        if (! is_string($value)) {
            return [];
        }

        return preg_split('/\s*'.preg_quote($separator, '/').'\s*/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
