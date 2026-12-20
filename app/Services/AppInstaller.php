<?php

namespace App\Services;

use App\Exceptions\AppInstall\AppInstallException;
use App\Exceptions\Maps\InvalidMapException;
use App\Exceptions\Maps\MapNotFoundException;
use App\Exceptions\Maps\SystemMapProtectedException;
use App\Models\Maps\MapSource;
use App\Models\Maps\MapTable;
use App\Support\Maps\MapProtection;
use App\Support\Maps\MapRules;
use App\Support\Maps\TablePrefixes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Installs an app's data folder (docs/app-install.md): its pending migrations
 * under APP_TABLE_PREFIX, then its maps. Everything that can be checked is
 * checked before the first write, so a bad prefix, migration file or maps file
 * changes nothing. The only tables written are the ones the migration files
 * create, the prefixed schema_migrations table and Pane's own maps tables.
 */
class AppInstaller
{
    public const string SOURCE = 'install';

    private const string AUTHOR = 'app:install';

    public function __construct(private readonly MapStore $maps) {}

    /**
     * Migrations in file order, each with whether it already ran.
     *
     * @return list<array{version: string, file: string, ran: bool}>
     *
     * @throws AppInstallException
     */
    public function status(string $folder): array
    {
        $ran = $this->ranVersions($this->prefix());

        return array_map(
            fn (array $migration): array => [
                'version' => $migration['version'],
                'file' => $migration['file'],
                'ran' => in_array($migration['version'], $ran, true),
            ],
            $this->migrations($folder),
        );
    }

    /**
     * @return array{migrations: list<string>, maps: array{created: list<string>, updated: list<string>, unchanged: list<string>}}
     *
     * @throws AppInstallException
     */
    public function install(string $folder): array
    {
        $prefix = $this->prefix();
        $migrations = $this->migrations($folder);
        $tables = $this->loadMaps($folder, $prefix);

        $ran = [];
        $already = $this->ranVersions($prefix);
        foreach ($migrations as $migration) {
            if (in_array($migration['version'], $already, true)) {
                continue;
            }
            $this->run($prefix, $migration);
            $ran[] = $migration['file'];
        }

        return ['migrations' => $ran, 'maps' => $this->saveMaps($tables)];
    }

    /** @throws AppInstallException */
    private function prefix(): string
    {
        $prefix = (string) config('database.app_table_prefix', '');
        if (preg_match('/\A[a-z0-9_]*_\z/', $prefix) !== 1 || $prefix === '_') {
            throw new AppInstallException('APP_TABLE_PREFIX is required and must be lowercase letters, digits and underscores, ending with _ (for example sweegly_).');
        }
        try {
            TablePrefixes::assertNoOverlap((string) config('database.table_prefix', ''), $prefix);
        } catch (RuntimeException $exception) {
            throw new AppInstallException($exception->getMessage());
        }

        return $prefix;
    }

    /** @return list<string> */
    private function ranVersions(string $prefix): array
    {
        $table = $prefix.'schema_migrations';
        if (! Schema::hasTable($table)) {
            return [];
        }

        return DB::table($table)->pluck('version')->map(fn ($version): string => (string) $version)->all();
    }

    /**
     * @return list<array{version: string, file: string, sql: string}>
     *
     * @throws AppInstallException
     */
    private function migrations(string $folder): array
    {
        if (! is_dir($folder)) {
            throw new AppInstallException("The data folder \"$folder\" does not exist.");
        }
        $files = glob(rtrim($folder, '/').'/migrations/*.sql') ?: [];
        sort($files);
        if ($files === []) {
            throw new AppInstallException("The data folder \"$folder\" has no migrations/*.sql files.");
        }

        $migrations = [];
        foreach ($files as $path) {
            $file = basename($path);
            $version = explode('_', $file, 2)[0];
            if (preg_match('/\A\d+\z/', $version) !== 1) {
                throw new AppInstallException("The migration \"$file\" must start with a numeric version, like 20261117100001_create_lists.sql.");
            }
            $content = (string) file_get_contents($path);
            if (preg_match('/^--\s*migrate:up\b[^\n]*\n(.*?)(?=^--\s*migrate:down\b|\z)/ms', $content, $match) !== 1 || trim($match[1]) === '') {
                throw new AppInstallException("The migration \"$file\" has no SQL after its \"-- migrate:up\" line.");
            }
            $migrations[] = ['version' => $version, 'file' => $file, 'sql' => $match[1]];
        }
        if (count(array_unique(array_column($migrations, 'version'))) !== count($migrations)) {
            throw new AppInstallException('Two migrations share the same version.');
        }

        return $migrations;
    }

    /** @param array{version: string, file: string, sql: string} $migration */
    private function run(string $prefix, array $migration): void
    {
        $table = $prefix.'schema_migrations';
        if (! Schema::hasTable($table)) {
            // Same layout as dbmate's, so either tool can continue after the other.
            Schema::create($table, function (Blueprint $blueprint): void {
                $blueprint->string('version', 128)->primary();
            });
        }

        try {
            DB::unprepared(str_replace('{{prefix}}', $prefix, $migration['sql']));
        } catch (Throwable $exception) {
            throw new AppInstallException("The migration \"{$migration['file']}\" failed: {$exception->getMessage()}", 0, $exception);
        }
        DB::table($table)->insert(['version' => $migration['version']]);
    }

    /**
     * Reads and checks every maps file before anything is written.
     *
     * @return list<array<string, mixed>> normalized table maps
     *
     * @throws AppInstallException
     */
    private function loadMaps(string $folder, string $prefix): array
    {
        $files = glob(rtrim($folder, '/').'/maps/*.json') ?: [];
        sort($files);

        $tables = [];
        $names = [];
        foreach ($files as $path) {
            $file = basename($path);
            $json = json_decode((string) file_get_contents($path), true);
            if (! is_array($json) || ! isset($json['tables']) || ! is_array($json['tables']) || ! array_is_list($json['tables'])) {
                throw new AppInstallException("The maps file \"$file\" must be a JSON object with a \"tables\" list.");
            }
            if (($json['source'] ?? self::SOURCE) !== self::SOURCE) {
                throw new AppInstallException("The maps file \"$file\" can only map the \"".self::SOURCE.'" source.');
            }
            foreach ($json['tables'] as $i => $map) {
                try {
                    $table = MapRules::normalizeTable(is_array($map) ? $map : []);
                } catch (InvalidMapException $exception) {
                    throw new AppInstallException("The maps file \"$file\", table $i: {$exception->getMessage()}", 0, $exception);
                }
                $sqlName = $table['sql_name'];
                if ($sqlName !== null && MapProtection::isSystemTable($sqlName)) {
                    throw new AppInstallException("The maps file \"$file\" maps the system table \"$sqlName\", which can't be changed.");
                }
                if ($sqlName !== null && ! str_starts_with($sqlName, $prefix)) {
                    throw new AppInstallException("The maps file \"$file\" maps \"$sqlName\", which is outside APP_TABLE_PREFIX \"$prefix\".");
                }
                $existing = MapTable::query()
                    ->whereIn('map_source_id', MapSource::query()->where('name', self::SOURCE)->select('map_source_id'))
                    ->where('name', $table['name'])
                    ->first();
                if ($existing !== null && $existing->isSystem()) {
                    throw new AppInstallException("The maps file \"$file\" reuses the name \"{$table['name']}\" of a system map, which can't be changed.");
                }
                if (isset($names[$table['name']])) {
                    throw new AppInstallException("The map name \"{$table['name']}\" is used twice.");
                }
                $names[$table['name']] = true;
                $tables[] = $table;
            }
        }

        $this->checkAccessRules($tables);
        $this->checkQueryJoins($tables);

        return $tables;
    }

    /**
     * A members rule must point at a mapped table with the two columns it names
     * (Pane#185): a table in these files, or one already mapped.
     *
     * @param  list<array<string, mixed>>  $tables
     *
     * @throws AppInstallException
     */
    private function checkAccessRules(array $tables): void
    {
        $fieldsByTable = [];
        foreach ($tables as $table) {
            $fieldsByTable[$table['name']] = array_column($table['fields'], 'name');
        }
        foreach ($tables as $table) {
            $rule = $table['access']['members'] ?? null;
            if ($rule === null) {
                continue;
            }
            $members = $rule['table'];
            $fields = $fieldsByTable[$members] ?? MapTable::query()
                ->whereIn('map_source_id', MapSource::query()->where('name', self::SOURCE)->select('map_source_id'))
                ->where('name', $members)
                ->first()?->fields()->pluck('name')->all();
            if ($fields === null) {
                throw new AppInstallException("The map \"{$table['name']}\" has a members rule on \"$members\", which is not mapped.");
            }
            $named = ['members_key' => $rule['members_key'], 'members_user' => $rule['members_user']];
            if (isset($rule['role'])) {
                $named['role'] = $rule['role']['field'];
            }
            foreach ($named as $name) {
                if (! in_array($name, $fields, true)) {
                    throw new AppInstallException("The map \"{$table['name']}\" has a members rule that names \"{$name}\", which is not a field of \"$members\".");
                }
            }
        }
    }

    /**
     * A named query that joins must join to a mapped table, and what it filters or sorts on in that
     * table must be readable there (Pane#238). The target is a table in these files or one already
     * mapped. A missing target refuses the save: the run route would only answer HTTP 400 for it.
     *
     * @param  list<array<string, mixed>>  $tables
     *
     * @throws AppInstallException
     */
    private function checkQueryJoins(array $tables): void
    {
        $incoming = [];
        foreach ($tables as $table) {
            $incoming[$table['name']] = $table['fields'];
            if ($table['sql_name'] !== null) {
                $incoming[$table['sql_name']] ??= $table['fields'];
            }
        }
        foreach ($tables as $table) {
            $own = array_column($table['fields'], null, 'name');
            foreach ($table['queries'] ?? [] as $query) {
                $where = "The map \"{$table['name']}\", query \"{$query['name']}\"";
                $targets = [];
                foreach (array_filter(explode(',', (string) $query['join'])) as $joinField) {
                    $targets[$joinField] = $this->joinTarget($own[$joinField] ?? [], $incoming);
                    if ($targets[$joinField] === null) {
                        throw new AppInstallException("$where joins \"$joinField\", which does not reference a mapped table with a primary key.");
                    }
                }
                $used = array_column($query['filter'], 'field');
                foreach (array_filter(explode(',', (string) $query['sort'])) as $sortField) {
                    $used[] = ltrim($sortField, '-');
                }
                foreach (array_unique($used) as $field) {
                    if (! str_contains($field, '.')) {
                        continue;
                    }
                    [$joinField, $column] = explode('.', $field, 2);
                    $joined = array_column($targets[$joinField] ?? [], null, 'name')[$column] ?? null;
                    if ($joined === null || $joined['type'] === 'password') {
                        throw new AppInstallException("$where uses \"$field\", but \"$column\" is not a readable field of the joined table.");
                    }
                }
                foreach (array_filter(explode(',', (string) $query['sort'])) as $sortField) {
                    $field = ltrim($sortField, '-');
                    if (! str_contains($field, '.')) {
                        continue;
                    }
                    [$joinField, $column] = explode('.', $field, 2);
                    $joined = array_column($targets[$joinField], null, 'name')[$column];
                    $rules = array_column($joined['validations'] ?? [], 'rule');
                    if (empty($joined['index']) && empty($joined['primary']) && empty($joined['sortable']) && ! in_array('unique', $rules, true)) {
                        throw new AppInstallException("$where sorts on \"$field\", but \"$column\" is not a sortable field of the joined table.");
                    }
                }
            }
        }
    }

    /**
     * The fields of the table a field references through its `exists` rule, as ReadAction resolves a
     * join: the target needs a primary key, and the rule may only name that key.
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, list<array<string, mixed>>>  $incoming  fields of the tables in these files, by map name and SQL name
     * @return list<array<string, mixed>>|null
     */
    private function joinTarget(array $field, array $incoming): ?array
    {
        if (($field['type'] ?? null) === 'password') {
            return null;
        }
        foreach ($field['validations'] ?? [] as $validation) {
            if (($validation['rule'] ?? null) !== 'exists' || ! is_string($validation['value'] ?? null)) {
                continue;
            }
            [$name, $key] = array_pad(explode(',', $validation['value'], 2), 2, null);
            $fields = $incoming[$name] ?? $this->installedFields($name);
            $primary = collect($fields)->firstWhere('primary', true);
            if ($fields !== null && $primary !== null && ($key === null || $key === $primary['name'])) {
                return $fields;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>>|null the fields of a table already mapped, by map name or SQL name */
    private function installedFields(string $name): ?array
    {
        $sources = MapSource::query()->where('name', self::SOURCE)->select('map_source_id');
        $table = MapTable::query()->whereIn('map_source_id', $sources)
            ->where(fn ($query) => $query->where('name', $name)->orWhere('sql_name', $name))
            ->first();

        return $table?->fields()->get()->map(fn ($field): array => [
            'name' => $field->name,
            'type' => $field->type,
            'primary' => (bool) $field->primary,
            'index' => (bool) $field->index,
            'sortable' => (bool) $field->sortable,
            'validations' => $field->validations ?? [],
        ])->all();
    }

    /**
     * Creates or updates each map; a map that already matches is left alone, so
     * a second run adds no version.
     *
     * @param  list<array<string, mixed>>  $tables
     * @return array{created: list<string>, updated: list<string>, unchanged: list<string>}
     */
    private function saveMaps(array $tables): array
    {
        $result = ['created' => [], 'updated' => [], 'unchanged' => []];
        if ($tables === []) {
            return $result;
        }

        if (MapSource::query()->where('name', self::SOURCE)->doesntExist()) {
            $this->maps->saveSource(['name' => self::SOURCE, 'kind' => 'install', 'description' => "The install's own database"], self::AUTHOR);
        }

        foreach ($tables as $table) {
            $name = (string) $table['name'];
            try {
                $current = $this->maps->tableMap(self::SOURCE, $name);
            } catch (MapNotFoundException) {
                $current = null;
            }
            if ($current !== null && $current == ['source' => self::SOURCE, ...$table]) {
                $result['unchanged'][] = $name;

                continue;
            }
            try {
                $this->maps->saveTable(self::SOURCE, $table, self::AUTHOR);
            } catch (SystemMapProtectedException $exception) {
                throw new AppInstallException($exception->getMessage(), 0, $exception);
            }
            $result[$current === null ? 'created' : 'updated'][] = $name;
        }

        return $result;
    }
}
