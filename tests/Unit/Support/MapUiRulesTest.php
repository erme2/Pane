<?php

namespace Tests\Unit\Support;

use App\Exceptions\Maps\InvalidMapException;
use App\Support\Maps\MapRules;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_the_records_design_keys_are_accepted(): void
    {
        $ui = ['groups' => [['label' => 'Basics', 'fields' => ['title'], 'description' => 'The essentials', 'layout' => 'horizontal']]];
        $fieldUi = [
            'width' => 'half',
            'options' => [['value' => 'a', 'label' => 'Active'], ['value' => 1, 'label' => 'One'], ['value' => true, 'label' => 'Yes']],
            'tones' => ['a' => 'success', 'b' => 'danger'],
        ];

        $normalized = MapRules::normalizeTable($this->map($ui, $fieldUi));

        $this->assertSame($ui, $normalized['ui']);
        $this->assertSame($fieldUi, $normalized['fields'][0]['ui']);
    }

    public function test_tones_accept_numeric_status_values(): void
    {
        // PHP decodes these JSON objects to arrays with integer keys; {"0": ...} even looks like a list.
        foreach (['{"0":"success"}', '{"0":"success","1":"danger"}', '{"0":"neutral","2":"warning","a":"danger"}'] as $json) {
            $tones = json_decode($json, true);

            $normalized = MapRules::normalizeTable($this->map(null, ['widget' => 'status', 'tones' => $tones]));

            $this->assertSame($tones, $normalized['fields'][0]['ui']['tones'], $json);
        }
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function badFieldKeys(): array
    {
        $many = fn (int $n) => array_map(fn ($i) => ['value' => $i, 'label' => "L$i"], range(1, $n));

        return [
            'width' => [['width' => 'wide'], 'fields.0.ui.width'],
            'options not a list' => [['options' => 'a'], 'fields.0.ui.options'],
            'too many options' => [['options' => $many(101)], 'fields.0.ui.options'],
            'option not an object' => [['options' => ['a']], 'fields.0.ui.options.0'],
            'option without label' => [['options' => [['value' => 'a']]], 'fields.0.ui.options.0.label'],
            'option without value' => [['options' => [['label' => 'A']]], 'fields.0.ui.options.0.value'],
            'option value not scalar' => [['options' => [['value' => ['x'], 'label' => 'A']]], 'fields.0.ui.options.0.value'],
            'duplicate option value' => [['options' => [['value' => 'a', 'label' => 'A'], ['value' => 'a', 'label' => 'B']]], 'fields.0.ui.options.1.value'],
            'unknown option key' => [['options' => [['value' => 'a', 'label' => 'A', 'icon' => 'x']]], 'fields.0.ui.options.0'],
            'tones not an object' => [['tones' => 'success'], 'fields.0.ui.tones'],
            'unknown tone' => [['tones' => ['a' => 'purple']], 'fields.0.ui.tones.a'],
            'too many tones' => [['tones' => array_fill_keys(array_map(fn ($i) => "v$i", range(1, 51)), 'neutral')], 'fields.0.ui.tones'],
        ];
    }

    /** @param  array<string, mixed>  $fieldUi */
    #[DataProvider('badFieldKeys')]
    public function test_bad_field_keys_are_refused_at_their_path(array $fieldUi, string $path): void
    {
        $this->assertArrayHasKey($path, $this->errorsOf($this->map(null, $fieldUi)));
    }

    public function test_options_allow_100_entries_and_same_looking_values_of_different_types(): void
    {
        $options = array_map(fn ($i) => ['value' => $i, 'label' => "L$i"], range(1, 100));
        $mixed = [['value' => 1, 'label' => 'int'], ['value' => '1', 'label' => 'text']];

        $this->assertCount(100, MapRules::normalizeTable($this->map(null, ['options' => $options]))['fields'][0]['ui']['options']);
        $this->assertCount(2, MapRules::normalizeTable($this->map(null, ['options' => $mixed]))['fields'][0]['ui']['options']);
    }

    public function test_bad_group_description_and_layout_are_refused(): void
    {
        $errors = $this->errorsOf($this->map(['groups' => [['label' => 'A', 'fields' => ['title'], 'description' => '', 'layout' => 'grid']]]));

        $this->assertArrayHasKey('ui.groups.0.description', $errors);
        $this->assertArrayHasKey('ui.groups.0.layout', $errors);
    }
}
