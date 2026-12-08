<?php

namespace Tests\Unit\Documentation;

use PHPUnit\Framework\TestCase;

class ReleasePolicyDocumentationTest extends TestCase
{
    public function test_release_policy_is_linked_and_covers_versioning_tags_and_notes(): void
    {
        $root = dirname(__DIR__, 3);
        $readme = file_get_contents($root.'/README.md');
        $doc = file_get_contents($root.'/docs/release.md');

        self::assertIsString($readme);
        self::assertIsString($doc);
        self::assertStringContainsString('docs/release.md', $readme);
        self::assertStringContainsString('Every merge to `main` bumps the patch.', $doc);
        self::assertStringContainsString('`v0.1.0-alpha.4` is the same release as `v0.1.4`', $doc);
        self::assertStringContainsString('Pane tags use `v<version>`, for example `v0.1.5`', $doc);
        self::assertStringContainsString('Latte tags use `v<version>`', $doc);
        self::assertStringContainsString('Pane v0.1.0-alpha.1 + Latte v0.1.0-alpha.1', $doc);
        self::assertStringContainsString('Compatible release pair:', $doc);
        self::assertStringContainsString('Cross-app smoke checks:', $doc);
        self::assertStringContainsString('The release note must not contain secret values', $doc);
        self::assertStringContainsString('## Automatic Tags', $doc);
        self::assertStringContainsString('bash/release-tag.sh', $doc);
        self::assertStringContainsString('Starting a new minor or major version stays a manual step.', $doc);
    }

    public function test_release_gate_has_a_data_leak_checklist_that_the_pr_template_references(): void
    {
        $root = dirname(__DIR__, 3);
        $gate = file_get_contents($root.'/docs/release-gate.md');
        $template = file_get_contents($root.'/.github/pull_request_template.md');

        self::assertIsString($gate);
        self::assertIsString($template);
        self::assertStringContainsString('## 6. No Secret or Cross-User Data Leak', $gate);
        self::assertStringContainsString('No data from another user in responses', $gate);
        // The template is copied into PR bodies, where relative links do not resolve.
        self::assertStringContainsString(
            '(https://github.com/erme2/Pane/blob/main/docs/release-gate.md#6-no-secret-or-cross-user-data-leak)',
            $template,
        );
        self::assertStringNotContainsString('](../docs/release-gate.md', $template);
        self::assertStringContainsString('section 6', $template);

        $tests = [
            'AuditEventServiceTest' => 'tests/Feature/Audit/AuditEventServiceTest.php',
            'EnvironmentSecretContractTest' => 'tests/Unit/Security/EnvironmentSecretContractTest.php',
            'NativeAuthTest' => 'tests/Feature/NativeAuthTest.php',
            'UserInvitationApiTest' => 'tests/Feature/PaneAdmin/UserInvitationApiTest.php',
        ];

        foreach ($tests as $name => $path) {
            self::assertStringContainsString($name, $gate);
            self::assertFileExists($root.'/'.$path);
        }
    }
}
