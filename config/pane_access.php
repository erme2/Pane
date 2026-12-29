<?php

/*
 | Row access rules set by Pane itself (Pane#232), keyed by table name. They
 | win over the `access` rules a map may still carry, and they cannot be changed
 | through a map or the API: only a deploy changes this file.
 |
 | A non-administrator reaches a table only when it has a rule, here or (until
 | the maps drop it) in its map; a table with no rule is refused, reads included.
 |
 | Rule kinds:
 |  - `members`: one hop through a members table, as the map's `access.members`
 |    (table, key, members_key, members_user, optional role and creator).
 |  - `owner`: ['key' => column] holds the signed-in user's uuid.
 |  - `read`: true; any signed-in user reads every row, only administrators write.
 |  - `reports` (Pane#245): everyone files a report for a list they belong to, only administrators
 |    read it and change its status (reporter, list, status, targets, members).
 |
 | Options extend the rules above. An `owner` rule may carry `member_of` (Pane#245: the new row names a
 | list the user belongs to, and optionally `other`, another member), and a `members` rule may carry
 | `hide_blocked` (author, table, list, blocker, blocked): a read leaves out the rows written by a member
 | the user blocked in that list. An `owner` rule may also carry `stamp` (Pane#305, true or false,
 | default false): Pane sets the owner column of a new row from the session, whatever the client sent.
 | `member_of` does the same. Without either, a create must send the user's own uuid in the owner column.
 | An update never changes the owner.
 */
return [
    'tables' => [
        // Sweegly's shared catalogue: everyone signed in reads, only an administrator writes.
        'categories' => ['read' => true],
        'products' => ['read' => true],
        'chains' => ['read' => true],
        'shops' => ['read' => true],
        'offers' => ['read' => true],
        // Sweegly's lists: the one-hop members rules of data/maps/sweegly.json.
        // Read and edit roles (Pane#246): list_members.role is `read` or `edit`. Needs the Sweegly data ref with
        // erme2/sweegly#89 (the role column and map) installed first, or these tables answer 500.
        'lists' => ['members' => [
            'table' => 'list_members', 'key' => 'id', 'members_key' => 'list_id',
            'members_user' => 'membership_id', 'creator' => 'created_by_membership_id',
            'role' => ['field' => 'role', 'read' => 'read', 'edit' => 'edit'],
        ]],
        'list_members' => ['members' => [
            'table' => 'list_members', 'key' => 'list_id', 'members_key' => 'list_id', 'members_user' => 'membership_id',
            'role' => ['field' => 'role', 'read' => 'read', 'edit' => 'edit'],
            // Only the list owner (lists.created_by_membership_id) adds, changes or removes other members.
            'managed_by' => ['table' => 'lists', 'key' => 'id', 'creator' => 'created_by_membership_id'],
            // Adds each member's name to a read, for the block screen (Pane#260).
            'display_name' => 'display_name',
        ]],
        'list_items' => ['members' => [
            'table' => 'list_members', 'key' => 'list_id', 'members_key' => 'list_id', 'members_user' => 'membership_id',
            'role' => ['field' => 'role', 'read' => 'read', 'edit' => 'edit'],
            // Pane sets the author from the signed-in member (Pane#260); ignored until the map has the column.
            'creator' => 'author_membership_id',
            // TODO(erme2/sweegly#41): add `hide_blocked` (author author_membership_id, table member_blocks, list list_id,
            // blocker blocker_membership_id, blocked blocked_membership_id) once erme2/sweegly's author column (Pane#260) is loaded into the install's maps: before that Pane answers 500 on list_items reads.
        ]],
        // Reports and blocks (Pane#245); their maps live in erme2/sweegly data/ and must use these columns.
        'content_reports' => ['reports' => [
            'reporter' => 'reporter_membership_id', 'list' => 'list_id', 'status' => 'status',
            'reason' => 'reason',
            'reasons' => ['Spam', 'Abusive or hateful', 'Sexual content', 'Personal information', 'Illegal content', 'Other'],
            'targets' => ['list_item_id', 'message_id'],
            'members' => ['table' => 'list_members', 'members_key' => 'list_id', 'members_user' => 'membership_id'],
        ]],
        // Sweegly's pantry (Pane#305): each member reads and writes only their own settings, sections and items.
        // The owner column is membership_id: `stamp` makes Pane set it from the session on create, and an
        // update that gives a row to another member is refused.
        'pantry_settings' => ['owner' => ['key' => 'membership_id', 'stamp' => true]],
        'pantry_sections' => ['owner' => ['key' => 'membership_id', 'stamp' => true]],
        'pantry_items' => ['owner' => ['key' => 'membership_id', 'stamp' => true]],
        'member_blocks' => ['owner' => [
            'key' => 'blocker_membership_id',
            'member_of' => [
                'list' => 'list_id', 'table' => 'list_members', 'members_key' => 'list_id', 'members_user' => 'membership_id',
                'other' => 'blocked_membership_id',
            ],
        ]],
    ],
];
