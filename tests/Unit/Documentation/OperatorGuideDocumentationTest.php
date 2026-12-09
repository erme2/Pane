<?php

namespace Tests\Unit\Documentation;

use PHPUnit\Framework\TestCase;

class OperatorGuideDocumentationTest extends TestCase
{
    public function test_operator_guide_is_linked_and_covers_install_upgrade_health_and_diagnostics(): void
    {
        $root = dirname(__DIR__, 3);
        $readme = file_get_contents($root.'/README.md');
        $guide = file_get_contents($root.'/docs/operations.md');

        self::assertIsString($readme);
        self::assertIsString($guide);
        self::assertStringContainsString('docs/operations.md', $readme);

        self::assertStringContainsString('## 1. Install on a Clean Server', $guide);
        self::assertStringContainsString('./bash/hostinger-preflight.sh', $guide);
        self::assertStringContainsString('php artisan app:install', $guide);
        self::assertStringContainsString('## 2. Upgrade', $guide);
        self::assertStringContainsString('(rollback.md#rolling-back-the-application)', $guide);
        self::assertStringContainsString('## 3. Health Checks', $guide);
        self::assertStringContainsString('/api/v1/release', $guide);
        self::assertStringContainsString('/status', $guide);
        self::assertStringContainsString('## 4. Incident-Safe Diagnostics', $guide);
        self::assertStringContainsString('storage/logs/laravel.log', $guide);
        self::assertStringContainsString('Keep `APP_DEBUG=false`.', $guide);
    }

    public function test_operator_guide_does_not_claim_a_status_worker_check_the_code_lacks(): void
    {
        $root = dirname(__DIR__, 3);
        $guide = (string) file_get_contents($root.'/docs/operations.md');
        $rollback = (string) file_get_contents($root.'/docs/rollback.md');

        self::assertStringNotContainsString('data.messages.worker', $guide);
        self::assertStringNotContainsString('data.messages.worker', $rollback);
    }

    public function test_operator_guide_marks_only_the_deploy_smoke_checks_as_automatic(): void
    {
        $root = dirname(__DIR__, 3);
        $guide = (string) file_get_contents($root.'/docs/operations.md');

        // The four automatic rows are exactly what erme2/deploy's deploy-pane.yml smoke check requests.
        self::assertStringContainsString('runs the first four automatically', $guide);
        self::assertStringContainsString('| `GET /api/v1/session` and `GET /api/v1/installation/pane-admin-invitations` with', $guide);
        // The maps endpoint is not part of the deploy smoke check, so it must be marked manual.
        self::assertStringContainsString('| `GET /api/v1/maps` with `Accept: application/json` (manual: the deploy does not call it) |', $guide);
        self::assertStringNotContainsString('`GET /api/v1/session` and `GET /api/v1/maps`', $guide);
    }

    public function test_operator_guide_links_resolve_to_existing_files(): void
    {
        $root = dirname(__DIR__, 3);
        $guide = (string) file_get_contents($root.'/docs/operations.md');

        preg_match_all('/\]\(([a-z0-9-]+\.md)(?:#[a-z0-9-]+)?\)/', $guide, $matches);

        self::assertNotEmpty($matches[1]);
        foreach (array_unique($matches[1]) as $file) {
            self::assertFileExists($root.'/docs/'.$file);
        }
    }
}
