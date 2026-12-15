<?php

namespace Tests\Unit\Support;

use App\Exceptions\Maps\InvalidMapException;
use App\Support\Maps\MapRules;
use Tests\TestCase;

/**
 * Field names are column names as they are in the database, so they may have capitals
 * (Pane#287). Table, query and parameter names stay lowercase.
 */
class MapFieldNamesTest extends TestCase
{
    /** @return array<string, mixed> */
    private function map(array $extra = [], array $fields = []): array
    {
        return $extra + [
            'name' => 'contacts',
            'fields' => $fields ?: [
                ['name' => 'contact_id', 'type' => 'number', 'primary' => true],
                ['name' => 'createdAt', 'type' => 'date'],
                ['name' => 'Phone_2', 'type' => 'string', 'nullable' => true],
                ['name' => 'ownerId', 'type' => 'string'],
            ],
        ];
    }

    /** @return array<string, string> */
    private function errorsOf(array $map): array
    {
        try {
            MapRules::normalizeTable($map);
        } catch (InvalidMapException $e) {
            return $e->errors;
        }

        return [];
    }

    public function test_fields_with_capitals_are_kept_as_they_are(): void
    {
        $normalized = MapRules::normalizeTable($this->map());

        $this->assertSame(['contact_id', 'createdAt', 'Phone_2', 'ownerId'], array_column($normalized['fields'], 'name'));
    }

    public function test_access_rules_and_cascades_may_name_such_fields(): void
    {
        $this->assertSame([], $this->errorsOf($this->map(['access' => ['owner' => ['key' => 'ownerId']]])));
        $this->assertSame([], $this->errorsOf($this->map(['access' => ['members' => [
            'table' => 'contact_members', 'key' => 'contact_id', 'members_key' => 'contactId', 'members_user' => 'userUuid', 'creator' => 'ownerId',
        ]]])));
    }

    public function test_the_ui_may_point_at_such_fields_but_only_as_spelled(): void
    {
        $ui = ['list' => ['columns' => ['createdAt', 'Phone_2'], 'default_sort' => '-createdAt', 'search' => ['Phone_2'], 'filters' => ['ownerId']]];
        $this->assertSame([], $this->errorsOf($this->map(['ui' => $ui])));

        $ui['list']['columns'] = ['createdat'];
        $this->assertNotSame([], $this->errorsOf($this->map(['ui' => $ui])));
    }

    public function test_the_table_and_its_members_table_stay_lowercase(): void
    {
        $this->assertArrayHasKey('name', $this->errorsOf($this->map(['name' => 'Contacts'])));
        $this->assertArrayHasKey('access.members.table', $this->errorsOf($this->map(['access' => ['members' => [
            'table' => 'Contact_members', 'key' => 'contact_id', 'members_key' => 'contactId', 'members_user' => 'userUuid',
        ]]])));
    }

    public function test_bad_characters_are_still_refused(): void
    {
        foreach (['2fast', 'a-b', 'a b', 'a`b', 'a;b', 'é', '', str_repeat('A', 65)] as $name) {
            $errors = $this->errorsOf($this->map([], [['name' => $name, 'type' => 'string']]));
            $this->assertArrayHasKey('fields.0.name', $errors, "name [$name]");
        }
    }

    public function test_two_names_that_differ_only_in_case_are_one_column(): void
    {
        $errors = $this->errorsOf($this->map([], [
            ['name' => 'createdAt', 'type' => 'date'],
            ['name' => 'createdat', 'type' => 'date'],
        ]));

        $this->assertSame('Duplicate field name.', $errors['fields.1.name'] ?? null);
    }
}
