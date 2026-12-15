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
 * A table whose columns have capitals (createdAt, Phone_2, ownerId) is read and written through the
 * CRUD route under those names, with the owner rule on a mixed-case key (Pane#287).
 */
class MixedCaseColumnsTest extends TestCase
{
    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('mc_contacts');
        Schema::create('mc_contacts', function ($table): void {
            $table->increments('contact_id');
            $table->string('ownerId');
            $table->string('createdAt')->nullable();
            $table->string('Phone_2')->nullable();
        });

        $this->clearAppMaps();
        $store = app(MapStore::class);
        $store->saveSource(['name' => 'install', 'kind' => 'install'], 'test');
        $store->saveTable('install', [
            'name' => 'contacts', 'sql_name' => 'mc_contacts',
            'access' => ['owner' => ['key' => 'ownerId']],
            'fields' => [
                ['name' => 'contact_id', 'type' => 'number', 'primary' => true],
                ['name' => 'ownerId', 'type' => 'string'],
                ['name' => 'createdAt', 'type' => 'string', 'nullable' => true, 'sortable' => true],
                ['name' => 'Phone_2', 'type' => 'string', 'nullable' => true],
            ],
        ], 'test');

        $this->owner = $this->makePaneUser(2);
        $this->other = $this->makePaneUser(2);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('mc_contacts');
        $this->clearAppMaps();
        User::query()->whereIn('user_id', [$this->owner->user_id, $this->other->user_id])->delete();

        parent::tearDown();
    }

    public function test_a_row_is_written_read_filtered_sorted_updated_and_deleted_under_its_capitals(): void
    {
        $this->actingAs($this->owner);

        $this->withCsrfToken()->postJson('/crud/contacts', ['ownerId' => $this->owner->uuid, 'createdAt' => '2026-01-02', 'Phone_2' => '555-1'])
            ->assertStatus(Response::HTTP_CREATED);
        $this->withCsrfToken()->postJson('/crud/contacts', ['ownerId' => $this->owner->uuid, 'createdAt' => '2026-01-01', 'Phone_2' => '555-2'])
            ->assertStatus(Response::HTTP_CREATED);
        $this->assertSame(['555-1', '555-2'], DB::table('mc_contacts')->orderBy('contact_id')->pluck('Phone_2')->all());

        $this->getJson('/crud/contacts?sort=createdAt')->assertOk()
            ->assertJsonPath('data.0.Phone_2', '555-2')
            ->assertJsonPath('data.1.Phone_2', '555-1');
        $this->getJson('/crud/contacts?filter[Phone_2]=555-1')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.createdAt', '2026-01-02');

        $id = (int) DB::table('mc_contacts')->where('Phone_2', '555-1')->value('contact_id');
        $this->withCsrfToken()->putJson("/crud/contacts/$id", ['ownerId' => $this->owner->uuid, 'createdAt' => '2026-02-02', 'Phone_2' => null])->assertOk();
        $row = DB::table('mc_contacts')->where('contact_id', $id)->first();
        $this->assertSame('2026-02-02', $row->createdAt);
        $this->assertNull($row->Phone_2);

        $this->withCsrfToken()->deleteJson("/crud/contacts/$id")->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(1, DB::table('mc_contacts')->count());
    }

    public function test_the_owner_rule_on_a_mixed_case_key_still_keeps_rows_apart(): void
    {
        $theirs = DB::table('mc_contacts')->insertGetId(['ownerId' => $this->other->uuid, 'Phone_2' => 'theirs']);
        $this->actingAs($this->owner);

        $this->getJson('/crud/contacts')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/crud/contacts/$theirs")->assertForbidden();
        $this->withCsrfToken()->postJson('/crud/contacts', ['ownerId' => $this->other->uuid, 'Phone_2' => 'x'])->assertForbidden();
        $this->withCsrfToken()->deleteJson("/crud/contacts/$theirs")->assertForbidden();
        $this->assertSame(1, DB::table('mc_contacts')->count());
    }

    public function test_a_name_that_only_differs_in_case_is_an_unknown_field(): void
    {
        $this->actingAs($this->owner);

        $this->withCsrfToken()->postJson('/crud/contacts', ['ownerId' => $this->owner->uuid, 'phone_2' => 'x'])
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame(0, DB::table('mc_contacts')->count());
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
