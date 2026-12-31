# sloopphp/migration

Migrations for applications on sloopphp/framework. `Migration`, `Migrator` and `MigrationStatus` are the public API, with the commands that `composer.json` registers for `jib`. Classes marked `@internal` may change at any time.

## Rules

- `Migrator` throws what the migration has thrown. Only the commands add which migration stopped.
- A mistake that could make migrations look as if they had not run, or run twice, is an exception: a file against the naming convention, an unknown key in `config/migration.php`.
- `migrate:rollback` and `migrate:reset` decide about `--force` before they connect. Without `APP_ENV` they need it.
- `make:migration` works without a database and without a configuration, and refuses a name that `Migrator` could not load.
- The keys of the JSON output and the names in the history table are used by scripts. The README lists them.
- `composer.json` and `tests/Fixtures/Commands.php` have the same commands.

## Working here

- Run `.claude/quality-gate.sh` before committing, with `--with-mutation` and `--with-integration` when `src/` changed.
- Infection runs the unit tests only, with SQLite. What MySQL and MariaDB do differently is in `tests/Integration`.
- A class of a migration stays declared for the rest of the process, so no two tests may use one name.
- Every class, method and property in `src/` has a PHPDoc with a description, `@param`, `@return` and `@throws`.
  Tests have none, except types PHPStan needs.
- Test methods are named `test` + a sentence in camelCase. No `#[Test]`.
- No `ignoreErrors` or baseline in `phpstan.neon`, no entry in `infection.json5` for a mutant a test could kill.
- Commit messages start with `feat`, `fix`, `docs`, `refactor`, `test`, `chore`, `style` or `ci`.
- Work on a branch and open a pull request; `main` is protected.
