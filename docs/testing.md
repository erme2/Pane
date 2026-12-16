# Testing

Pane uses PHPUnit through Laravel's test runner. The suite is split by dependency type so failures point to application behavior instead of local machine state.

## Quick Commands

Run isolated unit tests when you only need pure PHP behavior and do not need the database:

```bash
php artisan test --env=testing --testsuite=Unit
```

Run a specific test file while iterating:

```bash
php artisan test --env=testing tests/Unit/Helpers/StringHelperTest.php
```

Run the full suite the same way CI does:

```bash
./bash/test.sh -o no -f no
```

PR CI also runs `composer analyse` and `composer audit --locked`. The audit fails the pull request when a locked package has a known security advisory, so run it locally after changing dependencies:

```bash
composer audit --locked
```

Use `-f yes` when you want the run to stop on the first failure. Use `-r no` only when the test database has already been refreshed and you intentionally want to reuse it during local iteration.

## Suite Boundaries

- `tests/Unit` is for isolated code that does not query the database, require migrated tables, use mapper-backed models, or depend on writable Laravel storage paths.
- `tests/Feature` is for HTTP behavior and integration tests that use Laravel, the test database, mapper metadata, seeded records, sessions, middleware stacks, or CRUD routes.
- Action, mapper, model, and helper tests that rely on mapped tables live under `tests/Feature` because they need the test schema and seed data.

A unit contract test checks that database-backed dependencies do not drift back into `tests/Unit`. If a new test needs `DB::`, mapped tables, `ActionHelper`, `CoreHelper`, `MapperHelper`, `ModelHelper`, `App\Models\Field`, or an `AbstractMapper` subclass, put it in `tests/Feature`.

## Testing Environment

The default testing environment is `.env.testing`:

- `APP_KEY=` stays blank in the committed template. Generate a local key after copying it to `.env`, or let CI generate an ephemeral key during the test workflow.
- `DB_CONNECTION=sqlite` keeps tests off a live MariaDB or MySQL service.
- `DB_DATABASE=database.sqlite` points Laravel at the local SQLite test database under `database/database.sqlite`.
- `CACHE_DRIVER=array` keeps Laravel cache state in memory during testing.
- `LOG_CHANNEL=stderr` avoids writing framework logs under `storage/logs` during test runs.

`phpunit.xml` also disables PHPUnit result caching with `cacheResult="false"`, so PHPUnit does not need to write a result cache file in the repository root.

## Full Suite Lifecycle

`./bash/test.sh` wraps the normal full-suite workflow:

1. Loads the selected environment, `testing` by default.
2. Calls `./bash/refresh.sh -c yes -t yes -s yes` unless `-r no` is provided.
3. Recreates the SQLite database from `.env.testing`.
4. Runs normal migrations plus `database/migrations/test`.
5. Seeds `TestTableSeeder` when `-s yes` is active.
6. Runs `php artisan test --env=testing --testdox`.
7. Rolls back test-only migrations after a successful run unless `-u no` is provided.

If tests fail, test-only migrations are left in place so the failing database state can be inspected.

## Writing Tests

Prefer the narrowest suite that proves the behavior:

- Put pure value objects, string helpers, response formatting, and config contract checks in `tests/Unit`.
- Put request handling, middleware behavior, auth/session behavior, CRUD stories, mapper-backed actions, and seeded table behavior in `tests/Feature`.
- Keep new tests deterministic: use `.env.testing`, avoid external services by default, and prefer Laravel fakes or HTTP fakes for integrations.
- When adding a new documentation or environment contract, add a small unit test that checks the document remains linked from `README.md` and mentions the operational command or setting people need.

## Shared Contract Fixtures

`tests/Fixtures/contract/*.json` hold the exact shape of the v1 exchanges Latte and Sweegly depend on: login intent, callback, session (`mode: latte`, user with role), CSRF cookie, and the error envelope (`code`, `message`, `request_id`) for 401, 400, 403 and 404. They carry no organization, membership or managed-database fields.

Each fixture has a `request` (documentation for the front ends) and a `response`. Fixed values are literal; values that change per call are placeholders: `<uuid>`, `<string>`, `<url>`, `<int>`, `<bool>`, `<list>`. Every key must be present and no extra key is allowed.

- Pane checks them in `tests/Feature/ContractFixturesTest.php` through `Tests\Support\ContractFixture`: it calls the real endpoint and compares the whole JSON body with the fixture. Adding, renaming or removing a field fails that test until the fixture is updated.
- The front ends read the same files (from a Pane checkout or a copy pinned to a Pane commit) and assert that their mocks and parsers accept every fixture response. Updating a fixture in Pane then fails their tests until they follow. Wiring the front-end side is tracked in the front-end repositories.

## Real-Database Integration Tests

`tests/Feature/Maps/Integration` runs the Pane#164 table move (one `RENAME TABLE`, data and foreign keys kept) on a real MySQL or MariaDB server.

`tests/Feature/crud/Integration/SweeglyCrudTest.php` is the step 2 gate (Pane#194): it installs the fixture data folder in `tests/Fixtures/sweegly-data` (a copy of the Sweegly migrations for lists, list_members, list_items, products and categories, plus a maps file) with `app:install`, then runs create, read, list (pagination, sort, order, filters), unknown columns refused with 422, update and delete over the CRUD route as an administrator and as users, the members access rule, and the map validations. Keep the fixture in step with Sweegly's `data/` folder when its tables change.

They skip unless `PANE_IT_DB_HOST` is set. CI runs them on every PR in the `integration` job, once on MySQL 8.4 and once on MariaDB 11.4, with `--fail-on-skipped`. To run them locally:

```bash
docker run -d --rm --name pane-it-mysql -e MYSQL_ROOT_PASSWORD=root -p 33061:3306 mysql:8.4
./bash/test.sh -o no -f no   # once, to prepare the SQLite database
PANE_IT_DB_ENGINE=mysql PANE_IT_DB_HOST=127.0.0.1 PANE_IT_DB_PORT=33061 PANE_IT_DB_ROOT_PASSWORD=root \
  php artisan test --env=testing --filter='RealPrefixUnprefixedTablesTest|SweeglyCrudTest'
```

Use `mariadb:11.4` and `PANE_IT_DB_ENGINE=mariadb` for MariaDB.

### Lock and race tests on MySQL

SQLite ignores `lockForUpdate`, so a removed lock or conditional update passes the normal run. The tests that cover the lock code (list members in `MemberRolesTest`, refresh-token rotation in `NativeAuthTest`, message claims in `MessageQueueTest`, setting versions in `AppSettingsApiTest`) carry `#[Group('locks')]`. On every PR the MySQL `integration` job runs `php artisan test --env=testing --group=locks` again, with the default connection pointed at the MySQL service. It is an extra step in the existing job, so there is no new job start-up, only about 1-2 minutes of test time. MariaDB keeps the prefix tests only. Tag a new test that depends on a lock with the same group. Locally:

```bash
docker run -d --rm --name pane-it-mysql -e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=pane_locks -p 33061:3306 mysql:8.4
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=33061 DB_DATABASE=pane_locks DB_USERNAME=root DB_PASSWORD=root
php artisan migrate --env=testing --force
php artisan migrate --env=testing --force --path=/database/migrations/test
php artisan db:seed --env=testing --force --class=TestTableSeeder
php artisan test --env=testing --group=locks
```

Each test creates its own database and drops it afterwards.

## Non-SQLite Runs

Use Docker or another database service only when you intentionally test a non-SQLite environment. In that case, copy the matching environment template, configure the database variables explicitly, and treat the run as an integration environment rather than the default unit path.
