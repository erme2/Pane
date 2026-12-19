# List sharing API contract (Pane#246)

The calls a client (Sweegly, erme2/sweegly#44) uses to share a list. All of them need a signed-in session with the CSRF
header; the CRUD calls use the `/crud` route (see `docs/crud-authentication.md`), the handover uses `/api/v1`.
Roles are `read` (reads only) and `edit` (reads and writes list contents). The **owner** is the list's creator
(`lists.created_by_membership_id`), a different thing from the `edit` role: the owner is always an editor, an editor is
not always the owner. Never infer ownership from `edit`: compare `created_by_membership_id` with the session's uuid.

Members row: `{"id": 7, "list_id": 3, "membership_id": "<user uuid>", "role": "read"|"edit", ...}`.

| Action | Call | Who | Success | Refused |
|---|---|---|---|---|
| List members | `GET /crud/list_members?list_id=3` (rows of the lists the user belongs to; each row carries `display_name`) | any member | `200` | `403` not a member |
| Add a member | `POST /crud/list_members` `{"list_id":3,"membership_id":"<uuid>","role":"read"}` | owner | `201` | `403` not the owner |
| Change a role | `PUT /crud/list_members/7` full row with the new `role` | owner | `200` | `403` not the owner; `409` it would leave the list without an editor |
| Remove a member | `DELETE /crud/list_members/7` | owner | `204` | `403` not the owner; `409` last editor |
| Leave | `DELETE /crud/list_members/<own row id>` | any member, `read` too | `204` | `409` the owner (hand over first) or the last editor |
| Hand over | `PUT /api/v1/members/list_members/3/owner` `{"owner":"<successor uuid>"}` | owner | `200` | see below |

Hand-over response (`200`): `{"data": {"key": "3", "owner": "<successor uuid>", "role": "edit"}, "meta": {"request_id": "..."}}`.
The successor must already be a member of the list; a `read` member is promoted to `edit` in the same transaction that
changes the creator. The previous owner then leaves with the normal "Leave" call.

Errors on the CRUD calls are Pane's usual envelope (`403` for a refused write, `409` for the last-editor and
owner-must-hand-over rules, data unchanged). The hand-over answers `{"error": {"code", "message", "request_id"}}`:

| Status | `error.code` | When |
|---|---|---|
| `403` | `forbidden` | the caller does not own the list, or the list does not exist (same answer) |
| `404` | `not_found` | the subject has no ownership rule |
| `422` | `validation_failed` | body is not exactly `{"owner": "<uuid>"}`, the successor is the current owner, or is not a member |
| `403` | `csrf_failed` | missing CSRF header |

Leaving a shared list as the last editor is `409` for everyone: promote another member first (owner) or hand over
(owner leaving). A list with no other members is removed through the normal list delete, never automatically.

Rollout order: install the Sweegly data ref that has the `list_members.role` migration and map (erme2/sweegly#89)
before serving this Pane release; a rule naming an unmapped column answers `500`.
