<?php

declare(strict_types=1);

namespace Sloop\Migration\Command;

use InvalidArgumentException;
use RuntimeException;
use Sloop\Config\Config;
use Sloop\Config\InvalidConfigException;
use Sloop\Console\Project;
use Sloop\Database\ConnectionManager;
use Sloop\Migration\Migrator;

/**
 * Creates the migrator of the application for the commands.
 *
 * @internal Applications that run migrations themselves create a Migrator.
 */
final readonly class MigratorFactory
{
    /**
     * Directory of the migration files, from the root of the application.
     *
     * @var string
     */
    public const string DIRECTORY = 'database' . \DIRECTORY_SEPARATOR . 'migrations';

    /**
     * Take the connections of the application.
     *
     * @param ConnectionManager $connections Connections of the application
     */
    public function __construct(private ConnectionManager $connections)
    {
    }

    /**
     * Connect to the primary of the default pool and prepare to migrate it.
     *
     * The keys and types of the settings are checked before the connection is
     * made. A key that config/migration.php does not know is refused: with a
     * misspelled "table" every migration would look as if it had not run. The
     * same goes for null, which an environment variable that is not set gives.
     *
     * @param  Project                  $project Where the application is
     * @return Migrator
     * @throws InvalidArgumentException If migration.table is empty or has a character other than an ASCII letter, a digit or an underscore
     * @throws InvalidConfigException   If config/migration.php has an unknown key, or a table that is not a string
     * @throws RuntimeException         If database/migrations does not exist, or the connection cannot be made
     */
    public function create(Project $project): Migrator
    {
        $table = self::table();

        return new Migrator(
            $this->connections->connection(true),
            $project->basePath . \DIRECTORY_SEPARATOR . self::DIRECTORY,
            $table,
        );
    }

    /**
     * Read the name of the history table.
     *
     * @return string
     * @throws InvalidConfigException If config/migration.php has an unknown key, or a table that is not a string
     */
    private static function table(): string
    {
        $config = Config::get('migration', []);
        if (!\is_array($config)) {
            throw new InvalidConfigException('Config migration must be an array, ' . get_debug_type($config) . ' given.');
        }

        foreach (array_keys($config) as $key) {
            if ($key !== 'table') {
                throw new InvalidConfigException('Config migration has an unknown key "' . $key . '". The only key is "table".');
            }
        }

        if (!\array_key_exists('table', $config)) {
            return 'migrations';
        }
        if (!\is_string($config['table'])) {
            throw new InvalidConfigException('Config migration.table must be a string, ' . get_debug_type($config['table']) . ' given.');
        }

        return $config['table'];
    }
}
