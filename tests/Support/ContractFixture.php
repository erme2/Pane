<?php

namespace Tests\Support;

use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;

/**
 * Loads a shared contract fixture from tests/Fixtures/contract and compares a response against it.
 *
 * A fixture is the exact JSON shape of a Pane v1 exchange. Fixed values are written literally; values that
 * change on every call are placeholders: "<uuid>", "<string>", "<url>", "<int>", "<bool>", "<list>".
 * Every key must be present and no extra key is allowed, so adding, renaming or removing a field fails
 * until the fixture, and the front ends that read the same file, are updated together.
 */
final class ContractFixture
{
    public static function directory(): string
    {
        return dirname(__DIR__).'/Fixtures/contract';
    }

    /**
     * @return array<string, mixed>
     */
    public static function load(string $name): array
    {
        $decoded = json_decode((string) file_get_contents(self::directory().'/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
        Assert::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * Compares the whole JSON body of a response with the named fixture's "response" part.
     *
     * @param  array<string, mixed>  $actual
     */
    public static function assertMatches(string $name, array $actual): void
    {
        self::assertShape(self::load($name)['response'], $actual, $name);
    }

    /**
     * @param  array<array-key, mixed>  $expected
     * @param  array<array-key, mixed>  $actual
     */
    private static function assertShape(array $expected, array $actual, string $path): void
    {
        Assert::assertEqualsCanonicalizing(
            array_keys($expected),
            array_keys($actual),
            "Keys at {$path} differ from the contract fixture."
        );

        foreach ($expected as $key => $want) {
            $here = "{$path}.{$key}";
            $got = $actual[$key];

            if (is_array($want)) {
                Assert::assertIsArray($got, "{$here} must be an object.");
                self::assertShape($want, $got, $here);

                continue;
            }

            if (is_string($want) && preg_match('/^<(uuid|string|url|int|bool|list)>$/', $want, $match) === 1) {
                self::assertPlaceholder($match[1], $got, $here);

                continue;
            }

            Assert::assertSame($want, $got, "{$here} differs from the contract fixture.");
        }
    }

    private static function assertPlaceholder(string $type, mixed $value, string $path): void
    {
        match ($type) {
            'uuid' => Assert::assertTrue(is_string($value) && Str::isUuid($value), "{$path} must be a UUID."),
            'string' => Assert::assertTrue(is_string($value) && $value !== '', "{$path} must be a non-empty string."),
            'url' => Assert::assertTrue(is_string($value) && filter_var($value, FILTER_VALIDATE_URL) !== false, "{$path} must be a URL."),
            'int' => Assert::assertIsInt($value, "{$path} must be an integer."),
            'bool' => Assert::assertIsBool($value, "{$path} must be a boolean."),
            'list' => Assert::assertIsArray($value, "{$path} must be a list."),
            default => Assert::fail("Unknown contract placeholder <{$type}> at {$path}."),
        };
    }
}
