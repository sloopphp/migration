# Sloop Migration

Changes the schema of a database step by step, with PHP files that are kept with the code. For applications on [sloopphp/framework](https://github.com/sloopphp/framework) with MySQL or MariaDB.

> **Status**: Early development

## Requirements

- PHP 8.5+ and what [sloopphp/framework](https://github.com/sloopphp/framework) requires
- Composer 2
- An application with a `jib` file, as described in [sloopphp/console](https://github.com/sloopphp/console)

## Installation

The package is not on Packagist. Add the repositories to your `composer.json`:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/sloopphp/console" },
        { "type": "vcs", "url": "https://github.com/sloopphp/framework" },
        { "type": "vcs", "url": "https://github.com/sloopphp/migration" },
        { "type": "vcs", "url": "https://github.com/sloopphp/terminal" }
    ],
    "require": {
        "sloopphp/console": "dev-main",
        "sloopphp/framework": "dev-main",
        "sloopphp/migration": "dev-main",
        "sloopphp/terminal": "dev-main"
    }
}
```

`php jib` lists the commands as soon as the package is installed.

## Usage

```console
$ php jib make:migration create_users_table
Created: database/migrations/20260501093000_create_users_table.php
```

Write what the migration changes in `up()`, and how to undo it in `down()`:

```php
<?php

declare(strict_types=1);

use Sloop\Database\Connection;
use Sloop\Migration\Migration;

final class CreateUsersTable extends Migration
{
    public function up(Connection $db): void
    {
        $db->statement('CREATE TABLE users (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY)');
    }

    public function down(Connection $db): void
    {
        $db->statement('DROP TABLE users');
    }
}
```

```console
$ php jib migrate
Applying: 20260501093000_create_users_table
```

### Commands

| Command | What it does | Data with `--json` |
|---|---|---|
| `make:migration <name>` | Creates a file in `database/migrations`. It needs no database | `{"files": [path]}` |
| `migrate` | Applies the migrations that have not run yet | `{"applied": [name]}` |
| `migrate:rollback` | Undoes those of the last `migrate`, the newest first. `--steps=N` undoes N of them instead | `{"rolled_back": [name]}` |
| `migrate:reset` | Undoes all of them | `{"rolled_back": [name]}` |
| `migrate:status` | Shows which have run. The exit code is 0 also when some have not | `{"migrations": [{"name", "batch", "applied_time", "has_file"}]}` |

They use the primary of the default connection. What a migration prints, such as with `echo`, goes with the lines like `Applying: …`: to the error output with `--json`, to the output without it. Control characters in it, such as those for colors, are made visible. What a migration writes to `STDOUT` itself, or prints after it has closed the output buffer, stays in the output, also with `--json`.

`migrate:rollback` and `migrate:reset` need `--force`, unless the environment variable `APP_ENV` is `development`, `dev`, `local` or `testing`. This is about the name only: with `APP_ENV=development` and the settings of a production database, they delete its data.

### Files

- A file is named with 14 digits, an underscore and a description in lowercase snake_case. The class has the name of the description in StudlyCase, and no namespace.
- Migrations run in the order of the file names. `make:migration` uses the current time in the timezone of PHP for the digits, or the next second that no other file has.
- A file that is added later runs with the next `migrate`, also if its name comes before those that have run.

### up() and down()

A new file throws in both methods until you write them, so that a migration that is not written yet is not recorded as applied.

- If the change cannot be undone, leave the `throw` in `down()` and write why. `migrate:rollback` then stops there.
- If there is nothing to undo, such as after an `UPDATE` that may stay, remove the `throw` and leave `down()` empty.

Migrations do not run in a transaction, because MySQL and MariaDB commit one at each change of the schema. If a migration stops halfway, what it did before stays. A migration that only changes data can open a transaction itself.

### If a migration stops

The migrations before it stay applied, and `migrate` starts with it the next time. The message says which one it was and how many were finished:

```console
$ php jib migrate --json 2>/dev/null
{"error":{"message":"Stopped at migration 20260502101500_add_email_to_users after 1 applied: …","errors":{"exception":[…]}}}
```

A fatal error of PHP, such as for a missing `down()`, is reported in the words of PHP, without the number. The file is in the error output.

After `migrate:rollback --steps=3` has stopped with `after 1 undone`, two are left to undo.

### Configuration

The names of the migrations that have run are kept in the table `migrations`, with the table prefix of the connection. Its columns are `id`, `name`, `batch` and `applied_time`. To name the table otherwise, create `config/migration.php`:

```php
<?php

return [
    'table' => 'schema_history',
];
```

### Without the commands

`Migrator` does the same in PHP. It does not ask for `--force`, does not read `config/migration.php`, and throws what the migration has thrown:

```php
use Sloop\Migration\Migrator;

$migrator = new Migrator($connection, __DIR__ . '/database/migrations', 'migrations');
$applied  = $migrator->run(static fn (string $name) => error_log('Applying ' . $name));
```

## Development

```bash
composer install
git config core.hooksPath .githooks         # check commit messages, scan for secrets
.claude/quality-gate.sh                     # static checks and unit tests
.claude/quality-gate.sh --with-integration  # also run the tests with MySQL and MariaDB, needs Docker
.claude/quality-gate.sh --with-mutation     # also run mutation testing
```

The hooks run from the branch you have checked out, so read the changes to `.githooks/` before you check out a branch from a fork.

## License

MIT License. See [LICENSE](LICENSE) for details.
