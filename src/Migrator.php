<?php

declare(strict_types=1);

namespace Sloop\Migration;

use Closure;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use RuntimeException;
use Sloop\Database\Connection;
use Sloop\Database\Exception\DatabaseException;
use Throwable;
use UnexpectedValueException;

/**
 * Applies the migrations in a directory that have not run yet, undoes applied ones, and reports where each stands.
 *
 * Migrations run one at a time over the given connection, oldest first.
 * None of them is wrapped in a transaction: MySQL and MariaDB commit any open
 * transaction when a DDL statement runs, so a wrapper would protect nothing
 * the moment a migration changed the schema, and its commit would then fail.
 * A migration that only changes data and needs that protection opens a
 * transaction itself inside up().
 */
final readonly class Migrator
{
    /**
     * Directory the migration files are read from.
     *
     * @var MigrationDirectory
     */
    private MigrationDirectory $directory;

    /**
     * History table of the connection.
     *
     * @var MigrationHistory
     */
    private MigrationHistory $history;

    /**
     * Prepare to migrate a connection from a directory of migration files.
     *
     * @param  Connection               $connection Connection the migrations run over and are recorded on
     * @param  string                   $directory  Directory holding the migration files
     * @param  string                   $table      Name of the table that records which migrations have run, before the table prefix
     * @throws InvalidArgumentException If the directory path is empty or contains a NUL byte, or the name of the table is empty or has a character other than an ASCII letter, a digit or an underscore
     * @throws RuntimeException         If the directory does not exist
     */
    public function __construct(
        private Connection $connection,
        string $directory,
        string $table,
    ) {
        $this->directory = new MigrationDirectory($directory);
        $this->history   = new MigrationHistory($connection, $table);
    }

    /**
     * Apply every migration that has not run yet.
     *
     * The migrations applied by one call share a batch number, one higher than
     * the last. When a migration throws, any transaction it left open is rolled
     * back and the exception is passed on untouched: the ones before it stay
     * applied and recorded, and it and the ones after it run on the next call.
     *
     * @param  (Closure(string): void)|null $onStart Called with the name of each migration before its file is loaded; what it throws stops the run
     * @return list<string>                 Names of the migrations applied, in the order they ran
     * @throws LogicException               If the connection is inside a transaction, or a migration returns without committing or rolling back its own
     * @throws DatabaseException            If the history cannot be read or written, autocommit cannot be switched, or the server cannot be asked whether a transaction is open
     * @throws RuntimeException             If the directory cannot be read
     * @throws UnexpectedValueException     If a file breaks the naming convention, two files would declare the same class, or a file cannot be read or does not declare a usable migration class
     */
    public function run(?Closure $onStart = null): array
    {
        if ($this->inTransaction()) {
            throw new LogicException(
                'Cannot run migrations inside a transaction: the first schema change would commit it.',
            );
        }

        return $this->withAutocommit(fn (): array => $this->applyPending($onStart));
    }

    /**
     * Undo the most recent batch, or the given number of the most recent migrations.
     *
     * The migrations one call to run() applied form a batch. Without a count,
     * the most recent batch is undone. With one, that many migrations are
     * undone, counting back across batches. Either way down() is called from
     * the last applied back to the first. A count larger than the number
     * recorded undoes every migration.
     *
     * Every migration to undo must still have its file, declaring a usable
     * class, and all of them are checked before the first down() is called.
     * When a migration throws, any transaction it left open is rolled back and
     * the exception is passed on untouched: the ones undone before it stay out
     * of the history, and it and the ones after it remain recorded. The count
     * is taken from what is still recorded on each call, so after a failure
     * pass the number of migrations that are still to be undone.
     *
     * @param  int|null                     $steps   Number of migrations to undo, or null for the most recent batch
     * @param  (Closure(string): void)|null $onStart Called with the name of each migration before its down(); what it throws stops the rollback
     * @return list<string>                 Names of the migrations undone, in the order they were undone
     * @throws InvalidArgumentException     If the number of migrations is less than 1
     * @throws LogicException               If the connection is inside a transaction, or a migration returns without committing or rolling back its own
     * @throws DatabaseException            If the history cannot be read or written, autocommit cannot be switched, or the server cannot be asked whether a transaction is open
     * @throws RuntimeException             If the directory cannot be read
     * @throws UnexpectedValueException     If a file breaks the naming convention, two files would declare the same class, a migration to undo has no file, or its file cannot be read or does not declare a usable migration class
     */
    public function rollback(?int $steps = null, ?Closure $onStart = null): array
    {
        if ($steps !== null && $steps < 1) {
            throw new InvalidArgumentException('Rollback steps must be 1 or greater, got ' . $steps . '.');
        }

        return $this->undo(
            fn (): array => $steps === null ? $this->history->namesInLastBatch() : $this->history->lastNames($steps),
            $onStart,
        );
    }

    /**
     * Undo every migration that has been applied, newest first.
     *
     * Behaves as rollback() given a count of every recorded migration: the
     * same checks run before the first down(), and a failure leaves the ones
     * before it undone and the rest recorded. Every table the migrations
     * created is dropped along the way, so this is for development databases.
     *
     * @param  (Closure(string): void)|null $onStart Called with the name of each migration before its down(); what it throws stops the reset
     * @return list<string>                 Names of the migrations undone, in the order they were undone
     * @throws LogicException               If the connection is inside a transaction, or a migration returns without committing or rolling back its own
     * @throws DatabaseException            If the history cannot be read or written, autocommit cannot be switched, or the server cannot be asked whether a transaction is open
     * @throws RuntimeException             If the directory cannot be read
     * @throws UnexpectedValueException     If a file breaks the naming convention, two files would declare the same class, a migration to undo has no file, or its file cannot be read or does not declare a usable migration class
     */
    public function reset(?Closure $onStart = null): array
    {
        return $this->undo(fn (): array => array_reverse($this->history->appliedNames()), $onStart);
    }

    /**
     * List every migration in the directory or the history, and where it stands.
     *
     * Ordered by name. A migration recorded in the history whose file is gone
     * is listed too, with hasFile false. Nothing is written: when the history
     * table does not exist yet, every migration is listed as not applied and
     * the table is not created, so this can be called inside a transaction.
     *
     * @return list<MigrationStatus>
     * @throws DatabaseException        If the history cannot be read, autocommit cannot be switched, or the server cannot be asked whether a transaction is open
     * @throws RuntimeException         If the directory cannot be read
     * @throws UnexpectedValueException If a file breaks the naming convention, two files would declare the same class, or a history row cannot be read
     */
    public function status(): array
    {
        return $this->withAutocommit($this->readStatuses(...));
    }

    /**
     * Read the status of every migration in the directory or the history.
     *
     * @return list<MigrationStatus>
     * @throws DatabaseException        If the history cannot be read
     * @throws RuntimeException         If the directory cannot be read
     * @throws UnexpectedValueException If a file breaks the naming convention, two files would declare the same class, or a history row cannot be read
     */
    private function readStatuses(): array
    {
        $files    = array_column($this->directory->files(), null, 'name');
        $statuses = [];

        foreach ($this->history->exists() ? $this->history->records() : [] as $record) {
            $statuses[$record['name']] = new MigrationStatus(
                $record['name'],
                $record['batch'],
                $record['appliedTime'],
                isset($files[$record['name']]),
            );
        }

        foreach (array_keys($files) as $name) {
            $statuses[$name] ??= new MigrationStatus($name, null, null, true);
        }

        ksort($statuses, \SORT_STRING);

        return array_values($statuses);
    }

    /**
     * Apply and record every migration that has not run yet, as one batch.
     *
     * @param  (Closure(string): void)|null $onStart Called with the name of each migration before its file is loaded
     * @return list<string>                 Names of the migrations applied, in the order they ran
     * @throws DatabaseException            If the history cannot be read or written, autocommit cannot be switched, or the server cannot be asked whether a transaction is open
     * @throws LogicException               If a migration returns without committing or rolling back its transaction
     * @throws RuntimeException             If the directory cannot be read
     * @throws UnexpectedValueException     If a file breaks the naming convention, two files would declare the same class, or a file cannot be read or does not declare a usable migration class
     */
    private function applyPending(?Closure $onStart): array
    {
        $files = $this->directory->files();

        $this->history->createIfMissing();

        $applied = array_flip($this->history->appliedNames());
        $pending = [];

        foreach ($files as $file) {
            if (!isset($applied[$file->name])) {
                $pending[] = $file;
            }
        }

        $batch = $this->history->lastBatch() + 1;

        foreach ($pending as $file) {
            if ($onStart !== null) {
                $onStart($file->name);
            }

            $migration = $this->load($file);

            $this->perform(
                $file->name,
                fn () => $migration->up($this->connection),
                'up',
                'was not recorded',
            );

            $this->history->record($file->name, $batch);
        }

        return array_column($pending, 'name');
    }

    /**
     * Undo the migrations a caller picks from the history, in the order given.
     *
     * The names are read once the history table is known to exist, so the
     * callback runs after the checks that must come first.
     *
     * @param  Closure(): list<string>      $names   Reads the names of the migrations to undo, in the order to undo them
     * @param  (Closure(string): void)|null $onStart Called with the name of each migration before its down()
     * @return list<string>                 Names of the migrations undone, in the order they were undone
     * @throws LogicException               If the connection is inside a transaction, or a migration returns without committing or rolling back its own
     * @throws DatabaseException            If the history cannot be read or written, autocommit cannot be switched, or the server cannot be asked whether a transaction is open
     * @throws RuntimeException             If the directory cannot be read
     * @throws UnexpectedValueException     If a file breaks the naming convention, two files would declare the same class, a migration to undo has no file, or its file cannot be read or does not declare a usable migration class
     */
    private function undo(Closure $names, ?Closure $onStart): array
    {
        if ($this->inTransaction()) {
            throw new LogicException(
                'Cannot roll back migrations inside a transaction: the first schema change would commit it.',
            );
        }

        return $this->withAutocommit(fn (): array => $this->undoPicked($names, $onStart));
    }

    /**
     * Undo and remove from the history the migrations a caller picks.
     *
     * @param  Closure(): list<string>      $names   Reads the names of the migrations to undo, in the order to undo them
     * @param  (Closure(string): void)|null $onStart Called with the name of each migration before its down()
     * @return list<string>                 Names of the migrations undone, in the order they were undone
     * @throws DatabaseException            If the history cannot be read or written, autocommit cannot be switched, or the server cannot be asked whether a transaction is open
     * @throws LogicException               If a migration returns without committing or rolling back its transaction
     * @throws RuntimeException             If the directory cannot be read
     * @throws UnexpectedValueException     If a file breaks the naming convention, two files would declare the same class, a migration to undo has no file, or its file cannot be read or does not declare a usable migration class
     */
    private function undoPicked(Closure $names, ?Closure $onStart): array
    {
        $files = array_column($this->directory->files(), null, 'name');

        $this->history->createIfMissing();

        $names   = $names();
        $missing = array_diff($names, array_keys($files));

        if ($missing !== []) {
            throw new UnexpectedValueException(
                'Migrations recorded as applied have no file in the migration directory: ' . implode(', ', $missing) . '.',
            );
        }

        $migrations = [];

        foreach ($names as $name) {
            $migrations[$name] = $this->load($files[$name]);
        }

        foreach ($migrations as $name => $migration) {
            if ($onStart !== null) {
                $onStart($name);
            }

            $this->perform(
                $name,
                fn () => $migration->down($this->connection),
                'down',
                'was left in the history',
            );

            $this->history->delete($name);
        }

        return $names;
    }

    /**
     * Run an operation with autocommit on, and turn it back off afterwards if it was off.
     *
     * With autocommit off a statement stays uncommitted until something
     * commits it, so the history change after the last migration would be
     * lost when the session ends. The setting is read from the server: PDO
     * reports the value the connection was opened with, even when a persistent
     * connection carries another. Inside a transaction nothing is changed,
     * because turning autocommit on would commit that transaction.
     *
     * status() goes through here too: with autocommit off a read opens a
     * transaction, and a later run() on the connection would refuse to start.
     * When the operation throws, a failure to turn autocommit back off is
     * dropped, so the exception passed on is the operation's own.
     *
     * @template T
     * @param  Closure(): T        $operation Operation to run
     * @return T
     * @throws DatabaseException   If autocommit cannot be read or turned on, or the server cannot be asked whether a transaction is open
     * @throws AutocommitException If the operation has finished, but autocommit cannot be turned back off
     */
    private function withAutocommit(Closure $operation): mixed
    {
        if ($this->inTransaction() || !$this->autocommitIsOff()) {
            return $operation();
        }

        $this->connection->statement('SET autocommit = 1');

        try {
            $result = $operation();
        } catch (Throwable $e) {
            try {
                $this->connection->statement('SET autocommit = 0');
            } catch (DatabaseException) {
            }

            throw $e;
        }

        try {
            $this->connection->statement('SET autocommit = 0');
        } catch (DatabaseException $e) {
            throw new AutocommitException(
                'Everything else is done, but autocommit could not be turned back off: ' . $e->getMessage(),
                $e->connectionName,
                $e->sqlState,
                $e->driverCode,
                $e,
            );
        }

        return $result;
    }

    /**
     * Report whether the session has autocommit off.
     *
     * The value comes back as a string when the pool's options set
     * PDO::ATTR_STRINGIFY_FETCHES.
     *
     * @return bool
     * @throws DatabaseException If the setting cannot be read
     */
    private function autocommitIsOff(): bool
    {
        $row = $this->connection->query('SELECT @@autocommit AS autocommit')->first();

        return \in_array($row['autocommit'] ?? null, [0, '0'], true);
    }

    /**
     * Call up() or down() on a migration, and make sure it closed its transaction.
     *
     * A transaction left open is rolled back and refused, because the history
     * change that follows would join it and vanish with it if it never
     * committed. When the migration throws, a transaction it left open is
     * rolled back and the exception is passed on untouched. This holds too
     * for a transaction opened by a statement that then failed.
     *
     * A failed statement can also end the transaction: a schema change commits
     * it, a deadlock rolls it back. A migration that returns after that is
     * refused, because nothing tells the two apart, and recording it could
     * hide that its changes are lost. This goes unnoticed once the server has
     * reported a success since the transaction ended.
     *
     * If the migration has turned autocommit off, it is turned back on, also
     * when the migration fails: the history change, or what the application
     * writes later, would be lost when the session ends.
     *
     * @param  string            $name           Migration name, for the message
     * @param  Closure(): void   $call           Call to the migration's method
     * @param  string            $method         Name of the method called, for the message
     * @param  string            $historyOutcome What became of the history entry, for the message
     * @return void
     * @throws DatabaseException If autocommit cannot be switched, a transaction left open cannot be rolled back, or the server cannot be asked whether a transaction is open
     * @throws LogicException    If the migration returned without committing or rolling back its transaction
     */
    private function perform(string $name, Closure $call, string $method, string $historyOutcome): void
    {
        try {
            $call();
        } catch (Throwable $e) {
            $this->restoreAfterFailure();

            throw $e;
        }

        // The driver's answer, before the server is asked: still yes when a
        // failed statement has ended the transaction.
        $isUnclosed = $this->connection->inTransaction();

        if ($this->inTransaction()) {
            $this->connection->rollback();
            $this->turnAutocommitOn();

            throw new LogicException(
                'Migration ' . $name . ' left a transaction open: it was rolled back and the migration '
                . $historyOutcome . '. Commit or roll back inside ' . $method . '().',
            );
        }

        $this->turnAutocommitOn();

        if ($isUnclosed) {
            throw new LogicException(
                'Migration ' . $name . ' did not close its transaction: a statement failed and ended it, so what the '
                . 'migration changed may be kept or lost. The migration ' . $historyOutcome . '. Check the database '
                . 'before you try again. If ' . $method . '() catches an exception, let it throw that instead. A '
                . 'procedure that fails after returning rows throws none.',
            );
        }
    }

    /**
     * Roll back a transaction a failing migration left open, and turn autocommit back on.
     *
     * Runs while the migration's exception is on its way out, so a failure
     * here is dropped rather than thrown in its place: the caller needs the
     * exception that stopped the migration. After a failed rollback autocommit
     * is left alone, because turning it on would commit the transaction.
     *
     * @return void
     */
    private function restoreAfterFailure(): void
    {
        try {
            if ($this->inTransaction()) {
                $this->connection->rollback();
            }

            $this->turnAutocommitOn();
        } catch (DatabaseException) {
        }
    }

    /**
     * Report whether the connection is inside a transaction.
     *
     * The driver answers from the last reply of the server that was not an
     * error. A statement that fails may have opened a transaction, as a CALL
     * can, or ended one, as a schema change does, and the driver does not
     * know until another statement has succeeded, so one is sent first. When
     * that fails, as on a lost connection, a transaction the driver knows of
     * counts as open, so that the caller still tries to roll it back.
     *
     * @return bool
     * @throws DatabaseException If the server cannot be asked and the driver knows of no transaction
     */
    private function inTransaction(): bool
    {
        $wasOpen = $this->connection->inTransaction();

        try {
            $this->connection->query('SELECT 1');
        } catch (DatabaseException $e) {
            if ($wasOpen) {
                return true;
            }

            throw $e;
        }

        return $this->connection->inTransaction();
    }

    /**
     * Turn autocommit on if a migration has turned it off.
     *
     * @return void
     * @throws DatabaseException If the setting cannot be read or changed
     */
    private function turnAutocommitOn(): void
    {
        if ($this->autocommitIsOff()) {
            $this->connection->statement('SET autocommit = 1');
        }
    }

    /**
     * Load a migration file and create the migration it declares.
     *
     * The file is required from a static closure so it sees none of this
     * object's scope. Its class is looked up without autoloading, and must be
     * declared by that very file: a class of the same name declared elsewhere
     * would otherwise run in its place.
     *
     * @param  MigrationFile            $file File to load
     * @return Migration
     * @throws UnexpectedValueException If the file cannot be read or does not declare its class, the class is declared in another file, or it is not a concrete Migration that takes no constructor arguments
     */
    private function load(MigrationFile $file): Migration
    {
        $className = $file->className;

        if (!class_exists($className, false)) {
            if (!is_readable($file->path)) {
                throw new UnexpectedValueException('Migration file ' . $file->path . ' cannot be read.');
            }

            (static function (string $path): void {
                require_once $path;
            })($file->path);
        }

        if (!class_exists($className, false)) {
            throw new UnexpectedValueException(
                'Migration file ' . $file->path . ' must declare class ' . $className . ', without a namespace.',
            );
        }

        $class      = new ReflectionClass($className);
        $declaredIn = $class->getFileName();

        if ($declaredIn !== realpath($file->path)) {
            throw new UnexpectedValueException(
                'Class ' . $className . ' of migration file ' . $file->path . ' is already declared in '
                . ($declaredIn === false ? 'a built-in extension' : $declaredIn) . '.',
            );
        }

        if (!is_subclass_of($className, Migration::class)) {
            throw new UnexpectedValueException(
                'Class ' . $className . ' in migration file ' . $file->path . ' must extend ' . Migration::class . '.',
            );
        }

        $constructor = $class->getConstructor();

        if (!$class->isInstantiable() || ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0)) {
            throw new UnexpectedValueException(
                'Class ' . $className . ' in migration file ' . $file->path
                . ' must be a concrete class whose constructor takes no required arguments.',
            );
        }

        return new $className();
    }
}
