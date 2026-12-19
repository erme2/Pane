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
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Owner-only membership changes, leaving a list and the ownership handover (Pane#246),
 * with the rules of config/pane_access.php (`managed_by` on the members table).
 */
#[Group('locks')]
class ListOwnershipTest extends TestCase
{
    private User $owner;

    private User $editor;

    private User $reader;

    private User $outsider;

    private int $listId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dropTables();
        Schema::create('own_lists', function ($table): void {
            $table->increments('list_id');
            $table->string('title');
            $table->string('created_by')->nullable();
        });
        Schema::create('own_list_members', function ($table): void {
            $table->increments('list_member_id');
            $table->unsignedInteger('list_id');
            $table->string('user_uuid');
            $table->string('role')->default('read');
        });

        $this->clearAppMaps();
        $store = app(MapStore::class);
        $store->saveSource(['name' => 'install', 'kind' => 'install'], 'test');
        $store->saveTable('install', [
            'name' => 'lists', 'sql_name' => 'own_lists',
            'fields' => [
                ['name' => 'list_id', 'type' => 'number', 'primary' => true],
                ['name' => 'title', 'type' => 'string'],
                ['name' => 'created_by', 'type' => 'string', 'nullable' => true],
            ],
        ], 'test');
        $store->saveTable('install', [
            'name' => 'list_members', 'sql_name' => 'own_list_members',
            'fields' => [
                ['name' => 'list_member_id', 'type' => 'number', 'primary' => true],
                ['name' => 'list_id', 'type' => 'number'],
                ['name' => 'user_uuid', 'type' => 'string'],
                ['name' => 'role', 'type' => 'string'],
            ],
        ], 'test');
        $role = ['field' => 'role', 'read' => 'read', 'edit' => 'edit'];
        config(['pane_access.tables' => [
            'lists' => ['members' => [
                'table' => 'list_members', 'key' => 'list_id', 'members_key' => 'list_id', 'members_user' => 'user_uuid',
                'creator' => 'created_by', 'role' => $role,
            ]],
            'list_members' => ['members' => [
                'table' => 'list_members', 'key' => 'list_id', 'members_key' => 'list_id', 'members_user' => 'user_uuid',
                'role' => $role,
                'managed_by' => ['table' => 'lists', 'key' => 'list_id', 'creator' => 'created_by'],
            ]],
        ]]);

        $this->owner = $this->makePaneUser(2);
        $this->editor = $this->makePaneUser(2);
        $this->reader = $this->makePaneUser(2);
        $this->outsider = $this->makePaneUser(2);

        $this->listId = DB::table('own_lists')->insertGetId(['title' => 'Groceries', 'created_by' => $this->owner->uuid]);
        foreach ([[$this->owner, 'edit'], [$this->editor, 'edit'], [$this->reader, 'read']] as [$user, $role]) {
            DB::table('own_list_members')->insert(['list_id' => $this->listId, 'user_uuid' => $user->uuid, 'role' => $role]);
        }
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        $this->clearAppMaps();
        User::query()->whereIn('user_id', [$this->owner->user_id, $this->editor->user_id, $this->reader->user_id, $this->outsider->user_id])->delete();

        parent::tearDown();
    }

    public function test_only_the_owner_adds_changes_and_removes_other_members(): void
    {
        $readerRow = $this->rowOf($this->reader);
        $before = DB::table('own_list_members')->orderBy('list_member_id')->get()->all();

        foreach ([$this->editor, $this->reader] as $member) {
            $this->actingAs($member);
            $this->withCsrfToken()->postJson('/crud/list_members', ['list_id' => $this->listId, 'user_uuid' => $this->outsider->uuid, 'role' => 'read'])->assertForbidden();
            $this->withCsrfToken()->putJson("/crud/list_members/$readerRow", ['list_id' => $this->listId, 'user_uuid' => $this->reader->uuid, 'role' => 'edit'])->assertForbidden();
            $this->withCsrfToken()->deleteJson('/crud/list_members/'.$this->rowOf($this->owner))->assertForbidden();
        }
        $this->actingAs($this->editor);
        $this->withCsrfToken()->deleteJson("/crud/list_members/$readerRow")->assertForbidden();

        $this->assertEquals($before, DB::table('own_list_members')->orderBy('list_member_id')->get()->all());
    }

    public function test_the_owner_manages_the_members(): void
    {
        $readerRow = $this->rowOf($this->reader);
        $this->actingAs($this->owner);

        $this->withCsrfToken()->postJson('/crud/list_members', ['list_id' => $this->listId, 'user_uuid' => $this->outsider->uuid, 'role' => 'read'])
            ->assertStatus(Response::HTTP_CREATED);
        $this->withCsrfToken()->putJson("/crud/list_members/$readerRow", ['list_id' => $this->listId, 'user_uuid' => $this->reader->uuid, 'role' => 'edit'])->assertOk();
        $this->assertSame('edit', DB::table('own_list_members')->where('list_member_id', $readerRow)->value('role'));
        $this->withCsrfToken()->deleteJson('/crud/list_members/'.$this->rowOf($this->outsider))->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(3, DB::table('own_list_members')->count());
    }

    public function test_a_list_created_through_the_api_is_owned_by_its_creator(): void
    {
        $this->actingAs($this->outsider);
        $this->withCsrfToken()->postJson('/crud/lists', ['title' => 'Mine'])->assertStatus(Response::HTTP_CREATED);
        $newId = (int) DB::table('own_lists')->where('title', 'Mine')->value('list_id');
        $this->assertSame($this->outsider->uuid, DB::table('own_lists')->where('list_id', $newId)->value('created_by'));

        $this->withCsrfToken()->postJson('/crud/list_members', ['list_id' => $newId, 'user_uuid' => $this->reader->uuid, 'role' => 'read'])
            ->assertStatus(Response::HTTP_CREATED);
    }

    public function test_any_member_may_leave_their_own_membership_and_nothing_else(): void
    {
        $this->actingAs($this->reader);
        $this->withCsrfToken()->deleteJson('/crud/list_members/'.$this->rowOf($this->editor))->assertForbidden();
        $this->withCsrfToken()->deleteJson('/crud/list_members/'.$this->rowOf($this->reader))->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(2, DB::table('own_list_members')->count());

        // An editor leaves too while the owner stays an editor.
        $this->actingAs($this->editor);
        $this->withCsrfToken()->deleteJson('/crud/list_members/'.$this->rowOf($this->editor))->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(1, DB::table('own_list_members')->count());
    }

    public function test_the_owner_cannot_leave_without_a_handover(): void
    {
        $this->actingAs($this->owner);

        $this->withCsrfToken()->deleteJson('/crud/list_members/'.$this->rowOf($this->owner))->assertStatus(Response::HTTP_CONFLICT);
        $this->assertSame(3, DB::table('own_list_members')->count());
        $this->assertSame($this->owner->uuid, DB::table('own_lists')->value('created_by'));
    }

    public function test_a_handover_promotes_the_successor_and_the_previous_owner_can_leave(): void
    {
        $this->actingAs($this->owner);

        $this->asLatte()->withCsrfToken()->putJson("/api/v1/members/list_members/{$this->listId}/owner", ['owner' => $this->reader->uuid])
            ->assertOk()
            ->assertJsonPath('data.owner', $this->reader->uuid)
            ->assertJsonPath('data.role', 'edit');
        $this->assertSame($this->reader->uuid, DB::table('own_lists')->value('created_by'));
        $this->assertSame('edit', DB::table('own_list_members')->where('user_uuid', $this->reader->uuid)->value('role'));

        $this->withCsrfToken()->deleteJson('/crud/list_members/'.$this->rowOf($this->owner))->assertStatus(Response::HTTP_NO_CONTENT);
        $this->actingAs($this->reader);
        $this->withCsrfToken()->putJson("/crud/lists/{$this->listId}", ['title' => 'Weekly'])->assertOk();
        $this->assertSame('Weekly', DB::table('own_lists')->value('title'));
        $this->assertSame($this->reader->uuid, DB::table('own_lists')->value('created_by'));
    }

    public function test_the_creator_cannot_be_changed_through_the_generic_route(): void
    {
        $this->actingAs($this->owner);

        $this->withCsrfToken()->putJson("/crud/lists/{$this->listId}", ['title' => 'Weekly', 'created_by' => $this->reader->uuid])->assertOk();
        $this->assertSame($this->owner->uuid, DB::table('own_lists')->value('created_by'));
    }

    public function test_a_handover_by_someone_else_or_to_a_stranger_changes_nothing(): void
    {
        $url = "/api/v1/members/list_members/{$this->listId}/owner";
        $this->actingAs($this->editor);
        $this->asLatte()->withCsrfToken()->putJson($url, ['owner' => $this->editor->uuid])->assertForbidden();
        $this->actingAs($this->outsider);
        $this->asLatte()->withCsrfToken()->putJson($url, ['owner' => $this->outsider->uuid])->assertForbidden();

        $this->actingAs($this->owner);
        $this->asLatte()->withCsrfToken()->putJson($url, ['owner' => $this->outsider->uuid])->assertUnprocessable();
        $this->asLatte()->withCsrfToken()->putJson($url, ['owner' => $this->owner->uuid])->assertUnprocessable();
        $this->asLatte()->withCsrfToken()->putJson($url, [])->assertUnprocessable();
        $this->asLatte()->withCsrfToken()->putJson('/api/v1/members/lists/'.$this->listId.'/owner', ['owner' => $this->editor->uuid])->assertNotFound();

        $this->assertSame($this->owner->uuid, DB::table('own_lists')->value('created_by'));
        $this->assertSame('read', DB::table('own_list_members')->where('user_uuid', $this->reader->uuid)->value('role'));
    }

    private function asLatte(): static
    {
        return $this->withHeader('Origin', 'https://latte.localhost')->withV1ApplicationSession();
    }

    private function rowOf(User $user): int
    {
        return (int) DB::table('own_list_members')->where('user_uuid', $user->uuid)->value('list_member_id');
    }

    private function dropTables(): void
    {
        foreach (['own_list_members', 'own_lists'] as $table) {
            Schema::dropIfExists($table);
        }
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
