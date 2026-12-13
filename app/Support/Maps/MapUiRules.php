<?php

namespace App\Support\Maps;

/**
 * The `ui` part of a table map and of its fields (Pane#252): everything Latte
 * needs to draw the list, the form, the dashboard and the administration screens
 * without product-specific code. The keys are a closed list; an unknown key is an
 * error, so a typo never silently does nothing. A map without `ui` keys works as
 * before. The contract is written down in docs/map-ui.md.
 */
class MapUiRules
{
    public const array TABLE_KEYS = ['label', 'help', 'list', 'groups', 'dashboard', 'admin'];

    public const array LIST_KEYS = ['columns', 'default_sort', 'search', 'filters', 'page_size', 'max_page_size'];

    public const array FIELD_KEYS = ['label', 'help', 'hidden', 'widget', 'width', 'options', 'tones'];

    public const array FIELD_WIDTHS = ['full', 'half', 'third'];

    public const array TONES = ['success', 'warning', 'danger', 'neutral'];

    public const array GROUP_LAYOUTS = ['vertical', 'horizontal'];

    public const array DASHBOARD_KEYS = ['title', 'widgets'];

    public const array DASHBOARD_WIDGET_TYPES = ['count', 'list'];

    public const int PAGE_SIZE_MAX = 100;

    private const string NAME = '/\A[a-z][a-z0-9_]{0,63}\z/';

    private const int TEXT_MAX = 255;

    private const int GROUPS_MAX = 20;

    private const int WIDGETS_MAX = 12;

    private const int OPTIONS_MAX = 100;

    private const int TONES_MAX = 50;

    /**
     * Checks the table-level `ui` and returns it with only its known keys, or null.
     *
     * @param  array<string, string>  $errors
     * @return array<string, mixed>|null
     */
    public static function normalizeTable(mixed $ui, mixed $fields, mixed $queries, array &$errors): ?array
    {
        if ($ui === null) {
            return null;
        }
        if (! is_array($ui) || ($ui !== [] && array_is_list($ui))) {
            $errors['ui'] = 'Must be an object or null.';

            return null;
        }
        $names = array_column(is_array($fields) ? array_filter($fields, 'is_array') : [], 'name');
        self::unknownKeys($ui, self::TABLE_KEYS, 'ui', $errors);

        $out = [];
        foreach (['label', 'help'] as $key) {
            if (array_key_exists($key, $ui) && self::text($ui[$key], "ui.$key", $errors)) {
                $out[$key] = $ui[$key];
            }
        }
        if (array_key_exists('admin', $ui)) {
            if (is_bool($ui['admin'])) {
                $out['admin'] = $ui['admin'];
            } else {
                $errors['ui.admin'] = 'Must be true or false.';
            }
        }
        if (array_key_exists('list', $ui)) {
            $list = self::list($ui['list'], $names, $errors);
            if ($list !== null) {
                $out['list'] = $list;
            }
        }
        if (array_key_exists('groups', $ui)) {
            $groups = self::groups($ui['groups'], $names, $errors);
            if ($groups !== null) {
                $out['groups'] = $groups;
            }
        }
        if (array_key_exists('dashboard', $ui)) {
            $queryNames = array_column(is_array($queries) ? array_filter($queries, 'is_array') : [], 'name');
            $dashboard = self::dashboard($ui['dashboard'], $queryNames, $errors);
            if ($dashboard !== null) {
                $out['dashboard'] = $dashboard;
            }
        }

        return $out;
    }

    /**
     * Checks the `ui` of one field and returns it with only its known keys, or null.
     *
     * @param  array<string, string>  $errors
     * @return array<string, mixed>|null
     */
    public static function normalizeField(mixed $ui, string $prefix, array &$errors): ?array
    {
        if ($ui === null) {
            return null;
        }
        if (! is_array($ui) || ($ui !== [] && array_is_list($ui))) {
            $errors["$prefix.ui"] = 'Must be an object or null.';

            return null;
        }
        self::unknownKeys($ui, self::FIELD_KEYS, "$prefix.ui", $errors);

        $out = [];
        foreach (['label', 'help'] as $key) {
            if (array_key_exists($key, $ui) && self::text($ui[$key], "$prefix.ui.$key", $errors)) {
                $out[$key] = $ui[$key];
            }
        }
        if (array_key_exists('hidden', $ui)) {
            if (is_bool($ui['hidden'])) {
                $out['hidden'] = $ui['hidden'];
            } else {
                $errors["$prefix.ui.hidden"] = 'Must be true or false.';
            }
        }
        if (array_key_exists('widget', $ui)) {
            if (is_string($ui['widget']) && preg_match(self::NAME, $ui['widget'])) {
                $out['widget'] = $ui['widget'];
            } else {
                $errors["$prefix.ui.widget"] = 'Use 1-64 lowercase letters, digits or underscores, starting with a letter.';
            }
        }
        if (array_key_exists('width', $ui)) {
            if (in_array($ui['width'], self::FIELD_WIDTHS, true)) {
                $out['width'] = $ui['width'];
            } else {
                $errors["$prefix.ui.width"] = 'One of: '.implode(', ', self::FIELD_WIDTHS).'.';
            }
        }
        if (array_key_exists('options', $ui)) {
            $options = self::options($ui['options'], "$prefix.ui.options", $errors);
            if ($options !== null) {
                $out['options'] = $options;
            }
        }
        if (array_key_exists('tones', $ui)) {
            $tones = self::tones($ui['tones'], "$prefix.ui.tones", $errors);
            if ($tones !== null) {
                $out['tones'] = $tones;
            }
        }

        return $out;
    }

    /**
     * @param  list<mixed>  $names
     * @param  array<string, string>  $errors
     * @return array<string, mixed>|null
     */
    private static function list(mixed $list, array $names, array &$errors): ?array
    {
        if (! is_array($list) || ($list !== [] && array_is_list($list))) {
            $errors['ui.list'] = 'Must be an object.';

            return null;
        }
        self::unknownKeys($list, self::LIST_KEYS, 'ui.list', $errors);

        $out = [];
        foreach (['columns', 'search', 'filters'] as $key) {
            if (array_key_exists($key, $list)) {
                $fields = self::fieldList($list[$key], $names, "ui.list.$key", $errors);
                if ($fields !== null) {
                    $out[$key] = $fields;
                }
            }
        }
        if (array_key_exists('default_sort', $list)) {
            $sort = $list['default_sort'];
            if (is_string($sort) && in_array(ltrim($sort, '-'), $names, true) && strlen($sort) - strlen(ltrim($sort, '-')) <= 1) {
                $out['default_sort'] = $sort;
            } else {
                $errors['ui.list.default_sort'] = 'Must be a field of this table, with a leading "-" for descending.';
            }
        }
        foreach (['page_size', 'max_page_size'] as $key) {
            if (array_key_exists($key, $list)) {
                if (is_int($list[$key]) && $list[$key] >= 1 && $list[$key] <= self::PAGE_SIZE_MAX) {
                    $out[$key] = $list[$key];
                } else {
                    $errors["ui.list.$key"] = 'Must be a whole number from 1 to '.self::PAGE_SIZE_MAX.'.';
                }
            }
        }
        if (isset($out['page_size'], $out['max_page_size']) && $out['page_size'] > $out['max_page_size']) {
            $errors['ui.list.page_size'] = 'Must not be more than max_page_size.';
        }

        return $out;
    }

    /**
     * Display options of a select or radio input and of a filter dropdown. Not a
     * data validation: use the field's validations for that.
     *
     * @param  array<string, string>  $errors
     * @return list<array{value: bool|int|float|string, label: string}>|null
     */
    private static function options(mixed $options, string $path, array &$errors): ?array
    {
        if (! is_array($options) || ! array_is_list($options) || count($options) > self::OPTIONS_MAX) {
            $errors[$path] = 'Must be a list of at most '.self::OPTIONS_MAX.' options.';

            return null;
        }
        $out = [];
        $seen = [];
        foreach ($options as $i => $option) {
            if (! is_array($option)) {
                $errors["$path.$i"] = 'Must be an object with a value and a label.';

                continue;
            }
            self::unknownKeys($option, ['value', 'label'], "$path.$i", $errors);
            $value = $option['value'] ?? null;
            $valueOk = is_scalar($value);
            if (! $valueOk) {
                $errors["$path.$i.value"] = 'Must be a text, number or true/false.';
            } elseif (isset($seen[gettype($value).':'.var_export($value, true)])) {
                $errors["$path.$i.value"] = 'Duplicate value.';
                $valueOk = false;
            } else {
                $seen[gettype($value).':'.var_export($value, true)] = true;
            }
            $labelOk = self::text($option['label'] ?? null, "$path.$i.label", $errors);
            if ($valueOk && $labelOk) {
                $out[] = ['value' => $value, 'label' => $option['label']];
            }
        }

        return $out;
    }

    /**
     * Colour of each value for the `status` widget.
     *
     * @param  array<string, string>  $errors
     * @return array<string, string>|null
     */
    private static function tones(mixed $tones, string $path, array &$errors): ?array
    {
        // No list check: PHP decodes the JSON object {"0": "success"} to [0 => 'success'], which is a list, and status
        // values may be numbers. A JSON list therefore reads as tones keyed 0, 1, ..., which is the same mapping.
        if (! is_array($tones) || count($tones) > self::TONES_MAX) {
            $errors[$path] = 'Must be an object of at most '.self::TONES_MAX.' values.';

            return null;
        }
        $out = [];
        foreach ($tones as $value => $tone) {
            if (in_array($tone, self::TONES, true)) {
                $out[(string) $value] = $tone;
            } else {
                $errors["$path.$value"] = 'One of: '.implode(', ', self::TONES).'.';
            }
        }

        return $out;
    }

    /**
     * @param  list<mixed>  $names
     * @param  array<string, string>  $errors
     * @return list<string>|null
     */
    private static function fieldList(mixed $value, array $names, string $path, array &$errors): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $errors[$path] = 'Must be a list of field names.';

            return null;
        }
        $out = [];
        foreach ($value as $i => $name) {
            if (! is_string($name) || ! in_array($name, $names, true)) {
                $errors["$path.$i"] = 'Must be a field of this table.';
            } elseif (in_array($name, $out, true)) {
                $errors["$path.$i"] = 'Duplicate field.';
            } else {
                $out[] = $name;
            }
        }

        return $out;
    }

    /**
     * @param  list<mixed>  $names
     * @param  array<string, string>  $errors
     * @return list<array<string, mixed>>|null
     */
    private static function groups(mixed $groups, array $names, array &$errors): ?array
    {
        if (! is_array($groups) || ! array_is_list($groups) || count($groups) > self::GROUPS_MAX) {
            $errors['ui.groups'] = 'Must be a list of at most '.self::GROUPS_MAX.' groups.';

            return null;
        }
        $out = [];
        $used = [];
        foreach ($groups as $i => $group) {
            $path = "ui.groups.$i";
            if (! is_array($group)) {
                $errors[$path] = 'Must be an object with a label and fields.';

                continue;
            }
            self::unknownKeys($group, ['label', 'fields', 'description', 'layout'], $path, $errors);
            $labelOk = self::text($group['label'] ?? null, "$path.label", $errors);
            $fields = self::fieldList($group['fields'] ?? null, $names, "$path.fields", $errors);
            foreach ($fields ?? [] as $name) {
                if (isset($used[$name])) {
                    $errors["$path.fields"] = "Field \"$name\" is already in another group.";
                }
                $used[$name] = true;
            }
            $extra = [];
            if (array_key_exists('description', $group) && self::text($group['description'], "$path.description", $errors)) {
                $extra['description'] = $group['description'];
            }
            if (array_key_exists('layout', $group)) {
                if (in_array($group['layout'], self::GROUP_LAYOUTS, true)) {
                    $extra['layout'] = $group['layout'];
                } else {
                    $errors["$path.layout"] = 'One of: '.implode(', ', self::GROUP_LAYOUTS).'.';
                }
            }
            if ($labelOk && $fields !== null) {
                $out[] = ['label' => $group['label'], 'fields' => $fields] + $extra;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $errors
     * @return array<string, mixed>|null
     */
    private static function dashboard(mixed $dashboard, array $queryNames, array &$errors): ?array
    {
        if (! is_array($dashboard) || ($dashboard !== [] && array_is_list($dashboard))) {
            $errors['ui.dashboard'] = 'Must be an object.';

            return null;
        }
        self::unknownKeys($dashboard, self::DASHBOARD_KEYS, 'ui.dashboard', $errors);

        $out = [];
        if (array_key_exists('title', $dashboard) && self::text($dashboard['title'], 'ui.dashboard.title', $errors)) {
            $out['title'] = $dashboard['title'];
        }
        if (array_key_exists('widgets', $dashboard)) {
            $widgets = $dashboard['widgets'];
            if (! is_array($widgets) || ! array_is_list($widgets) || count($widgets) > self::WIDGETS_MAX) {
                $errors['ui.dashboard.widgets'] = 'Must be a list of at most '.self::WIDGETS_MAX.' widgets.';
            } else {
                $out['widgets'] = [];
                foreach ($widgets as $i => $widget) {
                    $path = "ui.dashboard.widgets.$i";
                    if (! is_array($widget)) {
                        $errors[$path] = 'Must be an object.';

                        continue;
                    }
                    self::unknownKeys($widget, ['type', 'title', 'query'], $path, $errors);
                    $ok = self::text($widget['title'] ?? null, "$path.title", $errors);
                    if (! in_array($widget['type'] ?? null, self::DASHBOARD_WIDGET_TYPES, true)) {
                        $errors["$path.type"] = 'One of: '.implode(', ', self::DASHBOARD_WIDGET_TYPES).'.';
                        $ok = false;
                    }
                    if (isset($widget['query']) && (! is_string($widget['query']) || ! in_array($widget['query'], $queryNames, true))) {
                        $errors["$path.query"] = 'Must be the name of a query of this table.';
                        $ok = false;
                    }
                    if ($ok) {
                        $out['widgets'][] = array_filter(
                            ['type' => $widget['type'], 'title' => $widget['title'], 'query' => $widget['query'] ?? null],
                            fn ($value) => $value !== null,
                        );
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $value
     * @param  list<string>  $allowed
     * @param  array<string, string>  $errors
     */
    private static function unknownKeys(array $value, array $allowed, string $path, array &$errors): void
    {
        $unknown = array_values(array_diff(array_map('strval', array_keys($value)), $allowed));
        if ($unknown !== []) {
            $errors[$path] = 'Unknown key '.implode(', ', array_map(fn ($k) => "\"$k\"", $unknown)).'. Allowed: '.implode(', ', $allowed).'.';
        }
    }

    /** @param  array<string, string>  $errors */
    private static function text(mixed $value, string $path, array &$errors): bool
    {
        if (is_string($value) && $value !== '' && mb_strlen($value) <= self::TEXT_MAX) {
            return true;
        }
        $errors[$path] = 'Must be text of 1-'.self::TEXT_MAX.' characters.';

        return false;
    }
}
