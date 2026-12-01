<?php

namespace Tests\Unit\Support;

use App\Exceptions\Maps\InvalidMapException;
use App\Support\Maps\MapRules;
use Tests\TestCase;

class MapUiRulesTest extends TestCase
{
    /** @return array<string, mixed> */
    private function map(mixed $ui = null, mixed $fieldUi = null): array
    {
        return [
            'name' => 'products',
            'ui' => $ui,
            'queries' => [['name' => 'recent']],
            'fields' => [
                ['name' => 'title', 'type' => 'string', 'ui' => $fieldUi],
                ['name' => 'note', 'type' => 'text'],
                ['name' => 'created', 'type' => 'date'],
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
        $this->fail('Expected InvalidMapException');
    }

    public function test_a_map_with_every_ui_key_is_accepted(): void
    {
        $ui = [
            'label' => 'Products',
            'help' => 'What the shop sells',
            'admin' => false,
            'list' => [
                'columns' => ['title', 'created'],
                'search' => ['title', 'note'],
                'filters' => ['created'],
                'default_sort' => '-created',
                'page_size' => 25,
                'max_page_size' => 100,
            ],
            'groups' => [['label' => 'Basics', 'fields' => ['title']], ['label' => 'More', 'fields' => ['note']]],
            'dashboard' => ['title' => 'Overview', 'widgets' => [['type' => 'count', 'title' => 'All'], ['type' => 'list', 'title' => 'New', 'query' => 'recent']]],
        ];
        $fieldUi = ['label' => 'Title', 'help' => 'Shown first', 'hidden' => false, 'widget' => 'text'];

        $normalized = MapRules::normalizeTable($this->map($ui, $fieldUi));

        $this->assertSame($ui, $normalized['ui']);
        $this->assertSame($fieldUi, $normalized['fields'][0]['ui']);
    }

    public function test_maps_without_the_new_keys_keep_working(): void
    {
        $this->assertNull(MapRules::normalizeTable($this->map())['ui']);
        $this->assertSame(['label' => 'Lists', 'list' => ['columns' => ['title'], 'default_sort' => 'title']], MapRules::normalizeTable($this->map(['label' => 'Lists', 'list' => ['columns' => ['title'], 'default_sort' => 'title']]))['ui']);
        $this->assertSame(['hidden' => true], MapRules::normalizeTable($this->map(null, ['hidden' => true]))['fields'][0]['ui']);
    }

    public function test_an_unknown_key_is_refused_with_a_readable_error(): void
    {
        $errors = $this->errorsOf($this->map(['colour' => 'red', 'list' => ['rows' => 3]], ['sparkle' => true]));

        $this->assertSame('Unknown key "colour". Allowed: label, help, list, groups, dashboard, admin.', $errors['ui']);
        $this->assertStringContainsString('Unknown key "rows"', $errors['ui.list']);
        $this->assertStringContainsString('Unknown key "sparkle"', $errors['fields.0.ui']);
    }

    public function test_wrong_values_are_refused_with_their_path(): void
    {
        $errors = $this->errorsOf($this->map([
            'label' => '',
            'admin' => 'yes',
            'list' => ['columns' => ['title', 'nope', 'title'], 'default_sort' => '--title', 'page_size' => 500, 'search' => 'title'],
            'groups' => [['label' => 'A', 'fields' => ['title']], ['label' => 'B', 'fields' => ['title']], 'x'],
            'dashboard' => ['widgets' => [['type' => 'chart', 'title' => 'T']]],
        ], ['hidden' => 'no', 'widget' => 'Big Box']));

        foreach (['ui.label', 'ui.admin', 'ui.list.columns.1', 'ui.list.columns.2', 'ui.list.default_sort', 'ui.list.page_size', 'ui.list.search', 'ui.groups.1.fields', 'ui.groups.2', 'ui.dashboard.widgets.0.type', 'fields.0.ui.hidden', 'fields.0.ui.widget'] as $path) {
            $this->assertArrayHasKey($path, $errors, $path);
        }
    }

    public function test_ui_must_be_an_object(): void
    {
        $this->assertArrayHasKey('ui', $this->errorsOf($this->map(['a', 'b'])));
        $this->assertArrayHasKey('fields.0.ui', $this->errorsOf($this->map(null, 'wide')));
    }
}
