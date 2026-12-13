<?php

namespace App\Support\Maps;

use App\Exceptions\SystemException;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * The members rule of one table for one signed-in user (Pane#185): a row is
 * visible and writable only when the user has a row in the members table for
 * the row's key. One hop; every value goes through parameter bindings and every
 * column name comes from a map that was checked when the request started.
 */
final class MemberScope implements RowScope
{
    public function __construct(
        /** Field of the table that holds the key (also its map field name). */
        public readonly string $keyField,
        /** True when the key is the table's own primary key (a parent table such as lists). */
        public readonly bool $keyIsPrimary,
        /** True when the members table has a rule of its own, so a creator row can be added. */
        public readonly bool $membersTableHasRule,
        private readonly string $membersTable,
        private readonly string $membersKey,
        private readonly string $membersUser,
        private readonly string $userUuid,
        /** Members column that holds the role (Pane#195), or null when every member has full access. */
        private readonly ?string $membersRole = null,
        /** Role value that lets a member read only. */
        private readonly ?string $readValue = null,
        /** Role value that lets a member read and write. */
        private readonly ?string $editValue = null,
        /** Field of the table that holds the creator's user uuid (set by Pane, never by the client), or null. */
        public readonly ?string $creatorField = null,
        /** True for an administrator: no row is hidden or refused, but the creator is still set by Pane. */
        public readonly bool $unrestricted = false,
        /**
         * Hides, from a read, the rows written by a member the user blocked in that list (Pane#245):
         * the author column of this table and the blocks table's name and columns. Null for no hiding.
         *
         * @var array{author: string, table: string, list: string, blocker: string, blocked: string}|null
         */
        private readonly ?array $hideBlocked = null,
        /** True when the table is the members table itself (list_members), so a list can be left without an editor. */
        private readonly bool $isMembersTable = false,
        /**
         * On the members table: the key a read adds to every row with the member's display name (Pane#260),
         * and the field of the row that holds the member's user uuid. Null for no names.
         *
         * @var array{key: string, user: string}|null
         */
        private readonly ?array $displayName = null,
    ) {}

    /**
     * The same rule for an administrator: it keeps the creator handling and
     * lets every row through.
     */
    public function asUnrestricted(): self
    {
        return new self(
            $this->keyField, $this->keyIsPrimary, $this->membersTableHasRule, $this->membersTable,
            $this->membersKey, $this->membersUser, $this->userUuid, $this->membersRole,
            $this->readValue, $this->editValue, $this->creatorField, true, null, $this->isMembersTable, $this->displayName,
        );
    }

    /**
     * Stamps the signed-in user as the creator of a new row and drops any
     * creator value the client sent. Only a parent table (a new list) has one.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function withCreator(array $data): array
    {
        if ($this->creatorField === null) {
            return $data;
        }
        $data[$this->creatorField] = $this->userUuid;

        return $data;
    }

    /**
     * On update the creator never changes: a creator value sent by the client is dropped.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function withoutCreator(array $data): array
    {
        if ($this->creatorField !== null) {
            unset($data[$this->creatorField]);
        }

        return $data;
    }

    /**
     * Adds the display name of each member to the rows of a read (Pane#260). The rows are already limited to the
     * lists the user belongs to, so a name is shown only to members of the same list. A member who has no
     * name gets null; a row without a user uuid is left as it is.
     *
     * @param  list<array<string, mixed>|object>  $rows
     * @return list<array<string, mixed>|object>
     */
    public function withDisplayNames(array $rows): array
    {
        if ($this->displayName === null || $rows === []) {
            return $rows;
        }
        $field = $this->displayName['user'];
        $uuidOf = fn (array|object $row): mixed => is_array($row) ? ($row[$field] ?? null) : ($row->{$field} ?? null);
        $uuids = array_values(array_unique(array_filter(
            array_map($uuidOf, $rows),
            fn (mixed $uuid): bool => is_string($uuid) && $uuid !== ''
        )));
        $names = $uuids === [] ? [] : User::query()->whereIn('uuid', $uuids)->pluck('name', 'uuid')->all();
        foreach ($rows as $index => $row) {
            $uuid = $uuidOf($row);
            if (! is_string($uuid) || $uuid === '') {
                continue;
            }
            $name = $names[$uuid] ?? null;
            if (is_array($row)) {
                $rows[$index][$this->displayName['key']] = $name;
            } else {
                $row->{$this->displayName['key']} = $name;
            }
        }

        return $rows;
    }

    /**
     * Narrows a members query to the rows that count: any member for a read, and
     * with a role rule only the members whose role allows it (an unknown role
     * value gives no access).
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     */
    private function forRole($query, bool $write): void
    {
        if ($this->membersRole === null) {
            return;
        }
        $write
            ? $query->where($this->membersRole, $this->editValue)
            : $query->whereIn($this->membersRole, [$this->readValue, $this->editValue]);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function restrict(Builder $query, bool $write = false): Builder
    {
        if ($this->unrestricted) {
            return $query;
        }

        $query->whereIn(
            $this->keyField,
            function ($sub) use ($write): void {
                $sub->from($this->membersTable)->select($this->membersKey)->where($this->membersUser, $this->userUuid);
                $this->forRole($sub, $write);
            }
        );

        return $write ? $query : $this->withoutBlocked($query);
    }

    /**
     * A block hides the blocked member's rows for the blocker only, in the list the block was made for.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function withoutBlocked(Builder $query): Builder
    {
        if ($this->hideBlocked === null) {
            return $query;
        }
        $rule = $this->hideBlocked;
        $table = $query->getModel()->getTable();

        return $query->whereNotExists(function ($sub) use ($rule, $table): void {
            $sub->from($rule['table'])
                ->selectRaw('1')
                ->where($rule['table'].'.'.$rule['blocker'], $this->userUuid)
                ->whereColumn($rule['table'].'.'.$rule['list'], $table.'.'.$this->keyField)
                ->whereColumn($rule['table'].'.'.$rule['blocked'], $table.'.'.$rule['author']);
        });
    }

    /**
     * @param  bool  $write  true when the user needs rights to write, not just to read
     */
    public function isMemberOf(mixed $key, bool $write = false): bool
    {
        if (! is_scalar($key) || $key === '') {
            return false;
        }

        $query = DB::table($this->membersTable)
            ->where($this->membersKey, $key)
            ->where($this->membersUser, $this->userUuid);
        $this->forRole($query, $write);

        return $query->exists();
    }

    /**
     * Adds the signed-in user as a member of a row they just created.
     */
    public function addCreator(mixed $key): void
    {
        if ($this->unrestricted && ! $this->membersTableHasRule) {
            return;
        }
        DB::table($this->membersTable)->insert([
            $this->membersKey => $key,
            $this->membersUser => $this->userUuid,
        ] + ($this->membersRole === null ? [] : [$this->membersRole => $this->editValue]));
    }

    /**
     * What a member may send on create: a new row in a parent table (the creator
     * becomes its member), or a row for a key the user already belongs to.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws SystemException
     */
    public function assertCanCreate(array $data): void
    {
        if ($this->unrestricted) {
            return;
        }
        if ($this->keyIsPrimary) {
            if (! $this->membersTableHasRule) {
                throw $this->forbidden('The members table has no rule, so a creator row cannot be added');
            }

            return;
        }
        if (! $this->isMemberOf($data[$this->keyField] ?? null, true)) {
            throw $this->forbidden('You are not a member of that row');
        }
    }

    /**
     * Moving a row to another key is allowed only into a key the user belongs to.
     *
     * @param  array<string, mixed>  $data
     * @param  mixed  $current  the key value the row has now
     *
     * @throws SystemException
     */
    public function assertCanUpdate(array $data, mixed $current): void
    {
        if ($this->unrestricted) {
            return;
        }
        if ($this->keyIsPrimary || ! array_key_exists($this->keyField, $data)) {
            return;
        }
        if ((string) $data[$this->keyField] !== (string) $current && ! $this->isMemberOf($data[$this->keyField], true)) {
            throw $this->forbidden('You are not a member of that row');
        }
    }

    /**
     * Before a change to a members row (Pane#246): who the row names and whether it gave edit rights.
     * Null when the rule does not apply (no role, not the members table, an administrator).
     *
     * @return array{key: mixed, editor: bool, id: mixed, idName: string}|null
     */
    public function editorSnapshot(Model $row): ?array
    {
        if ($this->unrestricted || ! $this->isMembersTable || $this->membersRole === null) {
            return null;
        }

        return [
            'key' => $row->getAttribute($this->membersKey),
            'editor' => (string) $row->getAttribute($this->membersRole) === $this->editValue,
            'id' => $row->getKey(),
            'idName' => $row->getKeyName(),
        ];
    }

    /**
     * First thing inside the transaction of a change to a members row: lock the list's member rows,
     * so two changes to the same list run one after the other and the check below sees the other's result.
     * The row is then read again under the lock: the snapshot taken before the transaction can be stale
     * (a member promoted to editor in the meantime), so the returned snapshot is the one to check against.
     *
     * @param  array{key: mixed, editor: bool, id: mixed, idName: string}|null  $before  from editorSnapshot()
     * @return array{key: mixed, editor: bool, id: mixed, idName: string}|null
     */
    public function lockList(?array $before): ?array
    {
        if ($before === null) {
            return null;
        }
        // The row may have moved to another list since the snapshot: lock the list it is in, then lock the row
        // itself and check it is still in the list that was locked. Once the row is locked it cannot move again.
        $locked = $before['key'];
        for ($attempt = 0; $attempt < 5; $attempt++) {
            DB::table($this->membersTable)
                ->where($this->membersKey, $locked)
                ->lockForUpdate()
                ->get();
            $fresh = DB::table($this->membersTable)
                ->where($before['idName'], $before['id'])
                ->lockForUpdate()
                ->first();
            if ($fresh === null) {
                return $before;
            }
            $current = $fresh->{$this->membersKey};
            if ((string) $current === (string) $locked) {
                return [
                    'key' => $current,
                    'editor' => (string) $fresh->{(string) $this->membersRole} === $this->editValue,
                    'id' => $before['id'],
                    'idName' => $before['idName'],
                ];
            }
            $locked = $current;
        }

        throw new SystemException('The membership keeps changing, try again', Response::HTTP_CONFLICT);
    }

    /**
     * After a change inside its transaction: the last member with edit rights cannot leave a list
     * (deleted, demoted or moved to another list), or nobody could change it again.
     *
     * @param  array{key: mixed, editor: bool, id: mixed, idName: string}|null  $before  from lockList()
     *
     * @throws SystemException
     */
    public function assertKeptAnEditor(?array $before): void
    {
        if ($before === null || ! $before['editor']) {
            return;
        }
        $stillEdited = DB::table($this->membersTable)
            ->where($this->membersKey, $before['key'])
            ->where((string) $this->membersRole, $this->editValue)
            ->lockForUpdate()
            ->exists();
        if (! $stillEdited) {
            throw new SystemException('The last member with edit rights cannot leave the list', Response::HTTP_CONFLICT);
        }
    }

    public function forbidden(string $reason = ''): SystemException
    {
        return new SystemException($reason !== '' ? $reason : 'You are not a member of that row', Response::HTTP_FORBIDDEN);
    }
}
