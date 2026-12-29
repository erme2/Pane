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
 * pantry_settings, pantry_sections and pantry_items, with two distinct ordinary members on synthetic fixtures.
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

    public function test_pane_sets_the_owner_from_the_session_when_a_create_leaves_it_out(): void
    {
        $this->actingAs($this->alice);

        $this->withCsrfToken()->postJson('/crud/pantry_settings', ['enabled' => true])->assertStatus(Response::HTTP_CREATED);
        $this->withCsrfToken()->postJson('/crud/pantry_sections', ['name' => 'Larder', 'position' => 4])->assertStatus(Response::HTTP_CREATED);

        $this->assertSame([$this->alice->uuid], DB::table('pt_pantry_settings')->pluck('membership_id')->all());
        $this->assertSame([$this->alice->uuid], DB::table('pt_pantry_sections')->pluck('membership_id')->all());
        $this->getJson('/crud/pantry_sections')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Larder');

        $this->actingAs($this->bob);
        $this->getJson('/crud/pantry_sections')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/crud/pantry_settings')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_create_that_names_another_member_is_stored_as_the_signed_in_members(): void
    {
        $this->actingAs($this->alice);

        $this->withCsrfToken()->postJson('/crud/pantry_sections', ['membership_id' => $this->bob->uuid, 'name' => 'x', 'position' => 0])
            ->assertStatus(Response::HTTP_CREATED);
        $this->withCsrfToken()->postJson('/crud/pantry_settings', ['membership_id' => $this->bob->uuid, 'enabled' => true])
            ->assertStatus(Response::HTTP_CREATED);

        $this->assertSame(0, DB::table('pt_pantry_sections')->where('membership_id', $this->bob->uuid)->count());
        $this->assertSame(0, DB::table('pt_pantry_settings')->where('membership_id', $this->bob->uuid)->count());
        $this->assertSame(1, DB::table('pt_pantry_sections')->where('membership_id', $this->alice->uuid)->count());
        $this->assertSame(1, DB::table('pt_pantry_settings')->where('membership_id', $this->alice->uuid)->count());
    }

    public function test_a_member_cannot_reassign_a_row_and_their_own_update_keeps_the_owner(): void
    {
        $mine = $this->sectionFor($this->alice, 'Fridge');
        $settings = DB::table('pt_pantry_settings')->insertGetId(['membership_id' => $this->alice->uuid, 'enabled' => true]);
        $this->actingAs($this->alice);

        $this->withCsrfToken()->putJson("/crud/pantry_sections/$mine", ['membership_id' => $this->bob->uuid, 'name' => 'Fridge', 'position' => 0])->assertForbidden();
        $this->withCsrfToken()->putJson("/crud/pantry_settings/$settings", ['membership_id' => $this->bob->uuid, 'enabled' => false])->assertForbidden();
        $this->assertSame($this->alice->uuid, DB::table('pt_pantry_sections')->where('id', $mine)->value('membership_id'));
        $this->assertSame($this->alice->uuid, DB::table('pt_pantry_settings')->where('id', $settings)->value('membership_id'));
        $this->assertSame(true, (bool) DB::table('pt_pantry_settings')->where('id', $settings)->value('enabled'));

        // An update is a full row (as for every CRUD table): with Alice's own uuid it changes the row and keeps it hers.
        $this->withCsrfToken()->putJson("/crud/pantry_sections/$mine", ['membership_id' => $this->alice->uuid, 'name' => 'Cold', 'position' => 3])->assertOk();
        $this->withCsrfToken()->putJson("/crud/pantry_settings/$settings", ['membership_id' => $this->alice->uuid, 'enabled' => false])->assertOk();
        $this->assertSame(['Cold', $this->alice->uuid], array_values((array) DB::table('pt_pantry_sections')->where('id', $mine)->first(['name', 'membership_id'])));
        $this->assertSame(false, (bool) DB::table('pt_pantry_settings')->where('id', $settings)->value('enabled'));
        $this->assertSame($this->alice->uuid, DB::table('pt_pantry_settings')->where('id', $settings)->value('membership_id'));
    }

    public function test_an_owner_rule_without_stamp_still_needs_the_owner_on_create(): void
    {
        $this->pantryItemsTable(['key' => 'membership_id'], function (): void {
            $this->actingAs($this->alice);

            // Not stamped, so the owner is missing: the field is required.
            $this->withCsrfToken()->postJson('/crud/pantry_items', ['name' => 'Rice'])
                ->assertStatus(Response::HTTP_BAD_REQUEST)->assertJsonPath('data.errors.0.field_name', 'membership_id');
            $this->withCsrfToken()->postJson('/crud/pantry_items', ['membership_id' => $this->bob->uuid, 'name' => 'Rice'])->assertForbidden();
            $this->assertSame(0, DB::table('pt_pantry_items')->count());
            $this->withCsrfToken()->postJson('/crud/pantry_items', ['membership_id' => $this->alice->uuid, 'name' => 'Rice'])->assertStatus(Response::HTTP_CREATED);
        });
    }

    public function test_a_stamp_that_is_not_true_or_false_fails_closed(): void
    {
        $this->pantryItemsTable(['key' => 'membership_id', 'stamp' => 'yes'], function (): void {
            $this->actingAs($this->alice);

            $this->getJson('/crud/pantry_items')->assertStatus(Response::HTTP_INTERNAL_SERVER_ERROR);
            $this->withCsrfToken()->postJson('/crud/pantry_items', ['name' => 'Rice'])->assertStatus(Response::HTTP_INTERNAL_SERVER_ERROR);
            $this->assertSame(0, DB::table('pt_pantry_items')->count());
        });
    }

    public function test_members_manage_only_their_own_pantry_items(): void
    {
        $this->pantryItemsTable(null, function (): void {
            $this->actingAs($this->alice);
            $this->withCsrfToken()->postJson('/crud/pantry_items', ['name' => 'Rice'])->assertCreated();
            $this->actingAs($this->bob);
            $this->withCsrfToken()->postJson('/crud/pantry_items', ['name' => 'Oats', 'membership_id' => $this->alice->uuid])->assertCreated();

            $items = DB::table('pt_pantry_items')->pluck('id', 'name');
            foreach ([[$this->alice, 'Rice', $this->bob, 'Oats'], [$this->bob, 'Oats', $this->alice, 'Rice']] as [$member, $name, $other, $otherName]) {
                $this->actingAs($member);
                $mine = "/crud/pantry_items/{$items[$name]}";
                $theirs = "/crud/pantry_items/{$items[$otherName]}";
                $this->getJson('/crud/pantry_items')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', $name);
                $this->getJson($mine)->assertOk()->assertJsonPath('data.0.membership_id', $member->uuid);
                $this->getJson($theirs)->assertForbidden();
                $this->withCsrfToken()->putJson($theirs, ['membership_id' => $member->uuid, 'name' => 'Taken'])->assertForbidden();
                $this->withCsrfToken()->deleteJson($theirs)->assertForbidden();
                $this->withCsrfToken()->putJson($mine, ['membership_id' => $other->uuid, 'name' => 'Given'])->assertForbidden();
            }

            foreach ([[$this->alice, 'Rice'], [$this->bob, 'Oats']] as [$member, $name]) {
                $this->actingAs($member);
                $url = "/crud/pantry_items/{$items[$name]}";
                $row = ['id' => $items[$name], 'membership_id' => $member->uuid];
                $this->assertDatabaseHas('pt_pantry_items', $row + ['name' => $name]);
                $this->withCsrfToken()->putJson($url, ['membership_id' => $member->uuid, 'name' => 'Updated'])->assertOk();
                $this->assertDatabaseHas('pt_pantry_items', $row + ['name' => 'Updated']);
                $this->withCsrfToken()->deleteJson($url)->assertNoContent();
                $this->assertDatabaseMissing('pt_pantry_items', ['id' => $items[$name]]);
            }
        });
    }

    public function test_the_default_deny_still_applies_to_a_pantry_table_without_a_rule(): void
    {
        Schema::create('pt_pantry_unconfigured', function ($table): void {
            $table->increments('id');
            $table->string('membership_id');
        });
        try {
            $store = app(MapStore::class);
            $store->saveTable('install', [
                'name' => 'pantry_unconfigured', 'sql_name' => 'pt_pantry_unconfigured',
                'fields' => [
                    ['name' => 'id', 'type' => 'number', 'primary' => true],
                    ['name' => 'membership_id', 'type' => 'string'],
                ],
            ], 'test');
            $this->actingAs($this->alice);

            $this->getJson('/crud/pantry_unconfigured')->assertForbidden();
        } finally {
            Schema::dropIfExists('pt_pantry_unconfigured');
        }
    }

    /**
     * A null override exercises the shipped rule.
     *
     * @param  array<string, mixed>|null  $owner
     */
    private function pantryItemsTable(?array $owner, callable $test): void
    {
        Schema::create('pt_pantry_items', function ($table): void {
            $table->increments('id');
            $table->string('membership_id');
            $table->string('name');
        });
        try {
            app(MapStore::class)->saveTable('install', [
                'name' => 'pantry_items', 'sql_name' => 'pt_pantry_items',
                'fields' => [
                    ['name' => 'id', 'type' => 'number', 'primary' => true],
                    ['name' => 'membership_id', 'type' => 'string'],
                    ['name' => 'name', 'type' => 'string'],
                ],
            ], 'test');
            if ($owner !== null) {
                config(['pane_access.tables.pantry_items' => ['owner' => $owner]]);
            }
            $test();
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
