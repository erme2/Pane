<?php

namespace Tests\Feature\crud;

use App\Models\Maps\MapField;
use App\Models\Maps\MapTable;
use App\Models\Maps\MapVersion;
use App\Models\User;
use App\Services\MapStore;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pantry ownership (Pane#305): the owner rule in config/pane_access.php for Sweegly's
 * pantry_settings and pantry_sections, with two distinct ordinary members on synthetic fixtures.
 */
class PantryOwnershipTest extends TestCase
{
    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dropTables();
        Schema::create('pt_pantry_settings', function ($table): void {
            $table->increments('id');
            $table->string('membership_id');
            $table->boolean('enabled')->default(false);
        });
        Schema::create('pt_pantry_sections', function ($table): void {
            $table->increments('id');
            $table->string('membership_id');
            $table->string('name');
            $table->unsignedInteger('position')->default(0);
        });

        $this->clearAppMaps();
        $store = app(MapStore::class);
        $store->saveSource(['name' => 'install', 'kind' => 'install'], 'test');
        // The shipped rules, not a copy: TestCase clears the rules, so load config/pane_access.php for this test.
        config(['pane_access.tables' => (require base_path('config/pane_access.php'))['tables']]);
        // The access rules come from config/pane_access.php, not from the map, so these maps carry none.
        $store->saveTable('install', [
            'name' => 'pantry_settings', 'sql_name' => 'pt_pantry_settings',
            'fields' => [
                ['name' => 'id', 'type' => 'number', 'primary' => true],
                ['name' => 'membership_id', 'type' => 'string'],
                ['name' => 'enabled', 'type' => 'boolean'],
            ],
        ], 'test');
        $store->saveTable('install', [
            'name' => 'pantry_sections', 'sql_name' => 'pt_pantry_sections',
            'fields' => [
                ['name' => 'id', 'type' => 'number', 'primary' => true],
                ['name' => 'membership_id', 'type' => 'string'],
                ['name' => 'name', 'type' => 'string'],
                ['name' => 'position', 'type' => 'number'],
            ],
        ], 'test');

        $this->alice = $this->makePaneUser(2);
        $this->bob = $this->makePaneUser(2);
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        $this->clearAppMaps();
        User::query()->whereIn('user_id', [$this->alice->user_id, $this->bob->user_id])->delete();

        parent::tearDown();
    }

    public function test_a_member_creates_reads_updates_and_deletes_their_own_settings_and_sections(): void
    {
        $this->actingAs($this->alice);

        $this->withCsrfToken()->postJson('/crud/pantry_settings', ['membership_id' => $this->alice->uuid, 'enabled' => true])
            ->assertStatus(Response::HTTP_CREATED);
        $this->withCsrfToken()->postJson('/crud/pantry_sections', ['membership_id' => $this->alice->uuid, 'name' => 'Fridge', 'position' => 1])
            ->assertStatus(Response::HTTP_CREATED);

        $section = (int) DB::table('pt_pantry_sections')->value('id');
        $this->getJson("/crud/pantry_sections/$section")->assertOk()->assertJsonPath('data.0.name', 'Fridge');
        $this->withCsrfToken()->putJson("/crud/pantry_sections/$section", ['membership_id' => $this->alice->uuid, 'name' => 'Cold', 'position' => 2])->assertOk();
        $this->assertSame('Cold', DB::table('pt_pantry_sections')->where('id', $section)->value('name'));
        $this->withCsrfToken()->deleteJson("/crud/pantry_sections/$section")->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(0, DB::table('pt_pantry_sections')->count());
    }

    public function test_a_member_sees_and_changes_only_their_own_rows(): void
    {
        $mine = $this->sectionFor($this->alice, 'Fridge');
        $theirs = $this->sectionFor($this->bob, 'Shelf');
        $settingsTheirs = DB::table('pt_pantry_settings')->insertGetId(['membership_id' => $this->bob->uuid, 'enabled' => true]);
        $this->actingAs($this->alice);

        $this->getJson('/crud/pantry_sections')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Fridge');
        $this->getJson("/crud/pantry_sections/$theirs")->assertForbidden();
        $this->withCsrfToken()->putJson("/crud/pantry_sections/$theirs", ['membership_id' => $this->alice->uuid, 'name' => 'taken', 'position' => 0])->assertForbidden();
        $this->withCsrfToken()->deleteJson("/crud/pantry_sections/$theirs")->assertForbidden();
        $this->getJson('/crud/pantry_settings')->assertOk()->assertJsonCount(0, 'data');
        $this->withCsrfToken()->putJson("/crud/pantry_settings/$settingsTheirs", ['membership_id' => $this->alice->uuid, 'enabled' => false])->assertForbidden();

        $this->assertSame('Shelf', DB::table('pt_pantry_sections')->where('id', $theirs)->value('name'));
        $this->assertSame(true, (bool) DB::table('pt_pantry_settings')->where('id', $settingsTheirs)->value('enabled'));
        $this->assertSame('Fridge', DB::table('pt_pantry_sections')->where('id', $mine)->value('name'));
    }

    public function test_a_member_cannot_write_a_row_for_another_member_or_reassign_one(): void
    {
        $mine = $this->sectionFor($this->alice, 'Fridge');
        $this->actingAs($this->alice);

        $this->withCsrfToken()->postJson('/crud/pantry_sections', ['membership_id' => $this->bob->uuid, 'name' => 'x', 'position' => 0])->assertForbidden();
        $this->withCsrfToken()->postJson('/crud/pantry_settings', ['membership_id' => $this->bob->uuid, 'enabled' => true])->assertForbidden();
        $this->withCsrfToken()->putJson("/crud/pantry_sections/$mine", ['membership_id' => $this->bob->uuid, 'name' => 'Fridge', 'position' => 0])->assertForbidden();

        $this->assertSame(1, DB::table('pt_pantry_sections')->count());
        $this->assertSame(0, DB::table('pt_pantry_settings')->count());
        $this->assertSame($this->alice->uuid, DB::table('pt_pantry_sections')->where('id', $mine)->value('membership_id'));
    }

    public function test_the_default_deny_still_applies_to_a_pantry_table_without_a_rule(): void
    {
        Schema::create('pt_pantry_items', function ($table): void {
            $table->increments('id');
            $table->string('membership_id');
        });
        try {
            $store = app(MapStore::class);
            $store->saveTable('install', [
                'name' => 'pantry_items', 'sql_name' => 'pt_pantry_items',
                'fields' => [
                    ['name' => 'id', 'type' => 'number', 'primary' => true],
                    ['name' => 'membership_id', 'type' => 'string'],
                ],
            ], 'test');
            $this->actingAs($this->alice);

            $this->getJson('/crud/pantry_items')->assertForbidden();
        } finally {
            Schema::dropIfExists('pt_pantry_items');
        }
    }

    private function sectionFor(User $user, string $name): int
    {
        return DB::table('pt_pantry_sections')->insertGetId(['membership_id' => $user->uuid, 'name' => $name, 'position' => 0]);
    }

    private function dropTables(): void
    {
        Schema::dropIfExists('pt_pantry_settings');
        Schema::dropIfExists('pt_pantry_sections');
    }

    private function clearAppMaps(): void
    {
        foreach (MapTable::query()->get() as $table) {
            if (! $table->isSystem()) {
                MapVersion::query()->where('subject_type', 'table')->where('subject_id', $table->map_table_id)->delete();
                $table->fields()->get()->each(fn (MapField $field) => $field->delete());
                $table->delete();
            }
        }
    }
}
