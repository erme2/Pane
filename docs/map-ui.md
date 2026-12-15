# The map `ui` contract

The `ui` part of a table map (and of each field) tells Latte how to draw every
screen, so Latte needs no product-specific code (Pane#252, Latte#101). Pane checks
it when a map is saved (`App\Support\Maps\MapUiRules`) and returns it unchanged in
`GET /api/v1/maps/{source}/{table}`. Every key is optional; a map without `ui`
keys works as before. An unknown key is refused with `422 validation_failed` and a
message such as `Unknown key "colour". Allowed: label, help, ...` at the path of
the object (`ui`, `ui.list`, `fields.0.ui`). Field names must be fields of the
table, spelled exactly as the field is (`createdAt`, not `createdat`): a field name
is the column name as it is in the database, 1 to 64 letters, digits or underscores,
starting with a letter, and capitals are allowed (Pane#287). Two names that differ
only in case are one column, so a map with both is refused as a duplicate. Table,
query and parameter names stay lowercase. Text values are 1 to 255 characters.

## Table `ui`

| Key | Type | Meaning |
|---|---|---|
| `label` | text | Name of the table in menus and titles |
| `help` | text | One-line help under the title |
| `admin` | boolean | `true` marks an administration screen: Latte shows it to administrators only |
| `list` | object | The list screen, below |
| `groups` | list | Sections of the record form, below |
| `dashboard` | object | The dashboard entry for this table, below |

### `list`

| Key | Type | Meaning |
|---|---|---|
| `columns` | list of fields | Columns, in order |
| `default_sort` | field | Sort when the user picks none; a leading `-` means descending |
| `search` | list of fields | Fields the search row looks in (Pane#249) |
| `filters` | list of fields | Fields offered as filters |
| `page_size` | 1 to 100 | Default page size |
| `max_page_size` | 1 to 100 | Largest page size Latte offers; not below `page_size` |

### `groups`

An ordered list of `{ "label": text, "fields": [field, ...] }` (at most 20). A
field is in one group at most; fields in no group are shown first (sweegly#70).
A group may also have:

| Key | Type | Meaning |
|---|---|---|
| `description` | text | One-line help under the group title |
| `layout` | `vertical` (default) \| `horizontal` | How the group's fields are laid out |

### `dashboard`

`{ "title": text, "widgets": [ { "type": "count" | "list", "title": text, "query": name } ] }`
with at most 12 widgets. `query` is the name of a named query of this table
(`queries` in the map); without it the widget uses the plain list.

## Field `ui`

| Key | Type | Meaning |
|---|---|---|
| `label` | text | Label of the field |
| `help` | text | Help under the input |
| `hidden` | boolean | `true` keeps the field out of the list and the form |
| `widget` | name | The input Latte uses (`text`, `textarea`, ...); Latte falls back to the type's default for a name it does not know |
| `width` | `full` \| `half` \| `third` | Width in the form, in vertical sections; phones always show `full` |
| `options` | list | `{ "value": scalar, "label": text }`, at most 100, values unique: the choices of `select` and `radio` widgets and of list filter dropdowns. Display only: enforce values with validations |
| `tones` | object | Value to `success` \| `warning` \| `danger` \| `neutral`, at most 50 entries: the colour of each value in the `status` widget. Values may be numbers (`{"0": "success"}`) |

New keys are added here and in `MapUiRules` together, with a test.
