<?php

declare(strict_types=1);

namespace Sloop\Migration;

use DateTimeImmutable;
use InvalidArgumentException;
use Sloop\Database\CastMode;
use Sloop\Database\Connection;
use Sloop\Database\Exception\DatabaseException;
use UnexpectedValueException;

/**
 * The table that records which migrations have run, and in which batch.
 *
 * The table carries the table prefix of the connection like any other table.
 * Each row is one migration, identified by its file name without the
 * extension; the migrations applied by one run share a batch number, which is
 * what a rollback undoes together.
 *
 * @internal Read and written by the migrator; applications do not touch the table directly.
 */
final readonly class MigrationHistory
{
    /**
     * Point at the history table of a connection.
     *
     * The name may hold only what a table prefix may, so that quoting adds
     * nothing but the backticks that exists() takes off.
     *
     * @param  Connection               $connection Connection the table lives on
     * @param  string                   $table      Name of the table, before the table prefix
     * @throws InvalidArgumentException If the name is empty or has a character other than an ASCII letter, a digit or an underscore
     */
    public function __construct(
        private Connection $connection,
        private string $table,
    ) {
        if (preg_match('/\A[a-zA-Z0-9_]+\z/', $table) !== 1) {
            throw new InvalidArgumentException(
                'Migration history table must be one or more letters, digits and underscores, got "' . $table . '".',
            );
        }
    }

    /**
     * Whether the table exists in the connection's current database.
     *
     * Asks information_schema rather than creating the table or reading it and
     * catching the failure: creating commits any open transaction, and a failed
     * read is logged as an error by the connection.
     *
     * The name asked for is the quoted, prefixed name with its backticks taken
     * off. The grammar accepts only letters, digits and underscores in a prefix,
     * and the constructor holds the name to the same.
     *
     * @return bool
     * @throws DatabaseException If the server cannot be asked
     */
    public function exists(): bool
    {
        $quoted = $this->connection->quoteTable($this->table);

        return !$this->connection->query(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [substr($quoted, 1, -1)],
        )->isEmpty();
    }

    /**
     * Create the table unless it already exists.
     *
     * @return void
     * @throws DatabaseException If the table cannot be created
     */
    public function createIfMissing(): void
    {
        $this->connection->statement(
            'CREATE TABLE IF NOT EXISTS ' . $this->connection->quoteTable($this->table) . ' ('
            . '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, '
            . '`name` VARCHAR(255) NOT NULL, '
            . '`batch` INT UNSIGNED NOT NULL, '
            . '`applied_time` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
            . 'PRIMARY KEY (`id`), '
            . 'UNIQUE KEY `uk_migrations_name` (`name`)'
            . ')',
        );
    }

    /**
     * List the names of the migrations that have run, in the order they ran.
     *
     * Ordered by batch, then by the order the rows were recorded. Not by name:
     * the server sorts names by collation, and under MySQL 8.0's default one
     * `_` comes before a digit, while the migrator applies files in byte order,
     * where the digit comes first.
     *
     * @return list<string>
     * @throws DatabaseException        If the history cannot be read
     * @throws UnexpectedValueException If a name comes back as anything but a string
     */
    public function appliedNames(): array
    {
        $values = $this->connection->select()
            ->from($this->table)
            ->orderBy('batch')
            ->orderBy('id')
            ->pluck('name');

        $names = [];

        foreach ($values as $value) {
            $names[] = $this->name($value);
        }

        return $names;
    }

    /**
     * Read every recorded migration with its batch and the time it was recorded.
     *
     * The time is read as the server writes the column, rather than under the
     * pool's CastMode, so it comes back the same way whatever the pool is
     * configured with, and is read as a time in PHP's default timezone.
     *
     * @return list<array{name: string, batch: int, appliedTime: DateTimeImmutable}> In the order the rows were recorded
     * @throws DatabaseException                                                     If the history cannot be read
     * @throws UnexpectedValueException                                              If a name is not a string, a batch not an integer, or a time cannot be read
     */
    public function records(): array
    {
        $rows = $this->connection->select('name', 'batch', 'applied_time')
            ->from($this->table)
            ->orderBy('id')
            ->castMode(CastMode::Off)
            ->get();

        $records = [];

        foreach ($rows as $row) {
            $records[] = [
                'name'        => $this->name($row['name'] ?? null),
                'batch'       => $this->batch($row['batch'] ?? null),
                'appliedTime' => $this->appliedTime($row['applied_time'] ?? null),
            ];
        }

        return $records;
    }

    /**
     * List the names of the migrations in the most recent batch, newest first.
     *
     * The most recent batch is the highest batch number in the table. Within
     * it the migrations come in the reverse of the order they were recorded,
     * the order in which they can be undone.
     *
     * @return list<string>
     * @throws DatabaseException        If the history cannot be read
     * @throws UnexpectedValueException If a name comes back as anything but a string, or a batch as anything but an integer
     */
    public function namesInLastBatch(): array
    {
        return $this->namesByBatchNewestFirst()[0] ?? [];
    }

    /**
     * List the names of the most recently applied migrations, newest first.
     *
     * Counted across batches: the most recent batch first, and within a batch
     * in the reverse of the order they were recorded.
     *
     * @param  int                      $count How many migrations to list at most
     * @return list<string>
     * @throws DatabaseException        If the history cannot be read
     * @throws UnexpectedValueException If a name comes back as anything but a string, or a batch as anything but an integer
     */
    public function lastNames(int $count): array
    {
        return \array_slice(array_merge(...$this->namesByBatchNewestFirst()), 0, $count);
    }

    /**
     * Read the number of the most recent batch.
     *
     * @return int                      The highest batch number, or 0 when no migration has run
     * @throws DatabaseException        If the history cannot be read
     * @throws UnexpectedValueException If the batch comes back as anything but an integer
     */
    public function lastBatch(): int
    {
        $batch = $this->connection->select()
            ->from($this->table)
            ->max('batch');

        if ($batch === null) {
            return 0;
        }

        return $this->batch($batch);
    }

    /**
     * Record that a migration has run.
     *
     * @param  string                   $name  Migration name: the file name without the extension
     * @param  int                      $batch Batch the migration ran in, starting at 1
     * @return void
     * @throws DatabaseException        If the row cannot be written
     * @throws InvalidArgumentException If the batch is less than 1
     */
    public function record(string $name, int $batch): void
    {
        if ($batch < 1) {
            throw new InvalidArgumentException('Migration batch must be 1 or greater, got ' . $batch . '.');
        }

        $this->connection->insert($this->table)
            ->set(['name' => $name, 'batch' => $batch])
            ->execute();
    }

    /**
     * Remove the record of a migration, once it has been undone.
     *
     * @param  string            $name Migration name: the file name without the extension
     * @return void
     * @throws DatabaseException If the row cannot be deleted
     */
    public function delete(string $name): void
    {
        $this->connection->delete($this->table)
            ->where('name', $name)
            ->execute();
    }

    /**
     * Read every name, grouped by batch, the most recent batch first.
     *
     * Ordered by id within a batch rather than by name, for the reason
     * appliedNames() gives.
     *
     * @return list<list<string>>       Names of each batch, newest first
     * @throws DatabaseException        If the history cannot be read
     * @throws UnexpectedValueException If a name comes back as anything but a string, or a batch as anything but an integer
     */
    private function namesByBatchNewestFirst(): array
    {
        $rows = $this->connection->select('name', 'batch')
            ->from($this->table)
            ->orderBy('batch', 'DESC')
            ->orderBy('id', 'DESC')
            ->get();

        $namesByBatch = [];

        foreach ($rows as $row) {
            $namesByBatch[$this->batch($row['batch'] ?? null)][] = $this->name($row['name'] ?? null);
        }

        return array_values($namesByBatch);
    }

    /**
     * Check a name read from the table.
     *
     * @param  mixed                    $value Value read from the name column
     * @return string
     * @throws UnexpectedValueException If the value is not a string
     */
    private function name(mixed $value): string
    {
        if (!\is_string($value)) {
            throw new UnexpectedValueException(
                'Migration history name must be a string, got ' . get_debug_type($value) . '.',
            );
        }

        return $value;
    }

    /**
     * Read a time from the table.
     *
     * The value must have the shape the server writes the column in, and must
     * be a real date: a day PHP would roll into the next month, such as the
     * 30th of February, is refused. A wall-clock time that PHP's default
     * timezone skips when it moves to summer time is still accepted, since the
     * server may have written it under a timezone that does not skip it.
     *
     * @param  mixed                    $value Value read from the applied_time column
     * @return DateTimeImmutable
     * @throws UnexpectedValueException If the value is not a string written as Y-m-d H:i:s, or not a real date, or
     *                                  the pattern that checks the shape could not run
     */
    private function appliedTime(mixed $value): DateTimeImmutable
    {
        if (!\is_string($value)) {
            throw new UnexpectedValueException(
                'Migration history applied_time must be a time written as Y-m-d H:i:s, got ' . get_debug_type($value) . '.',
            );
        }

        $shaped = preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $value);

        // A pattern that did not run says nothing about the value, so it is
        // not reported as a malformed one.
        if ($shaped === false) {
            throw new UnexpectedValueException(
                'Migration history applied_time could not be checked (' . preg_last_error_msg() . ').',
            );
        }

        $time = $shaped === 1 ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value) : false;

        if ($time === false || DateTimeImmutable::getLastErrors() !== false) {
            throw new UnexpectedValueException(
                'Migration history applied_time must be a time written as Y-m-d H:i:s, got string \'' . $value . '\'.',
            );
        }

        return $time;
    }

    /**
     * Check a batch number read from the table.
     *
     * It comes back as a string when the pool's options set PDO::ATTR_STRINGIFY_FETCHES.
     *
     * @param  mixed                    $value Value read from the batch column
     * @return int
     * @throws UnexpectedValueException If the value is not an integer
     */
    private function batch(mixed $value): int
    {
        if (\is_string($value) && preg_match('/\A\d+\z/', $value) === 1) {
            return (int) $value;
        }

        if (!\is_int($value)) {
            throw new UnexpectedValueException(
                'Migration history batch must be an integer, got ' . get_debug_type($value) . '.',
            );
        }

        return $value;
    }
}
