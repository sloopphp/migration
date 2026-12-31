<?php

declare(strict_types=1);

namespace Sloop\Migration\Command;

use RuntimeException;
use Sloop\Console\Argument;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use Sloop\Console\Project;
use Sloop\Migration\MigrationDirectory;
use Sloop\Migration\MigrationFile;
use Sloop\Terminal\Output;
use Throwable;

/**
 * Creates a migration file to write in: `jib make:migration`.
 *
 * It takes nothing from the application, so it works without a database.
 */
#[Command('Create a migration file')]
final readonly class MakeMigrationCommand
{
    /**
     * Create the file.
     *
     * A name the migrator could not load afterwards is refused.
     *
     * @param  Output        $out     Output for the path of the file
     * @param  Project       $project Where the application is
     * @param  string        $name    What the migration does, in snake_case
     * @return CommandResult With the path of the file, from the root of the application, as "files", or an error if the name cannot be used
     * @throws Throwable     If the other migrations cannot be read, or the file cannot be written
     */
    public function run(
        Output $out,
        Project $project,
        #[Argument('What the migration does in lowercase snake_case, such as create_users_table')]
        string $name,
    ): CommandResult {
        if (!MigrationFile::isDescription($name)) {
            return CommandResult::error(
                'The name of a migration must be lowercase snake_case and start with a letter, such as create_users_table, got "' . $name . '".',
            );
        }

        $directory = $project->basePath . \DIRECTORY_SEPARATOR . MigratorFactory::DIRECTORY;
        $others    = is_dir($directory) ? new MigrationDirectory($directory)->files() : [];
        $file      = MigrationFile::fromPath($directory . \DIRECTORY_SEPARATOR . self::version($others) . '_' . $name . '.php');
        $source    = self::source($file->className);
        $problem   = self::takenBy($file->className, $others) ?? new PhpSyntax(\PHP_BINARY)->error($source);
        if ($problem !== null) {
            return CommandResult::error('A migration cannot be named ' . $name . ': ' . $problem);
        }

        self::write($directory, $file->path, $source);
        $path = MigratorFactory::DIRECTORY . \DIRECTORY_SEPARATOR . $file->name . '.php';
        $out->line('Created: ', $path);

        return CommandResult::success(['files' => [$path]]);
    }

    /**
     * Write the source of a migration that does nothing yet.
     *
     * Both methods throw until they are written. An empty up() would be recorded
     * as applied and never run again, and an empty down() would drop the record
     * of a change that is still there.
     *
     * @param  string $className Name of the class
     * @return string
     */
    private static function source(string $className): string
    {
        return <<<PHP
            <?php

            declare(strict_types=1);

            use Sloop\\Database\\Connection;
            use Sloop\\Migration\\Migration;

            final class {$className} extends Migration
            {
                public function up(Connection \$db): void
                {
                    throw new LogicException('Write what this migration changes.');
                }

                public function down(Connection \$db): void
                {
                    throw new LogicException('Write how to undo this migration.');
                }
            }

            PHP;
    }

    /**
     * Find the time for the name of the file.
     *
     * It is the next second that no other migration has. Those with the same
     * time would run in the order of their descriptions, not as they were created.
     *
     * @param  list<MigrationFile> $others Files of the other migrations
     * @return string
     */
    private static function version(array $others): string
    {
        $taken = array_column($others, 'version');
        $time  = time();
        while (\in_array(date('YmdHis', $time), $taken, true)) {
            ++$time;
        }

        return date('YmdHis', $time);
    }

    /**
     * Find what already has the name of the class.
     *
     * @param  string              $className Name of the class
     * @param  list<MigrationFile> $others    Files of the other migrations
     * @return string|null         Null if nothing has it
     */
    private static function takenBy(string $className, array $others): ?string
    {
        // The migrator does not autoload either.
        if (class_exists($className, false) || interface_exists($className, false) || trait_exists($className, false)) {
            return 'PHP already has something called ' . $className . '.';
        }

        foreach ($others as $file) {
            // Names of classes are case-insensitive.
            if (strtolower($file->className) === strtolower($className)) {
                return $file->name . '.php already declares the class ' . $file->className . '.';
            }
        }

        return null;
    }

    /**
     * Write the file, and create the directory for the first one.
     *
     * A file that is written only in part is deleted, because it would stop the next migrate.
     *
     * @param  string           $directory Directory of the migrations
     * @param  string           $path      Path of the file
     * @param  string           $source    Source of the migration
     * @return void
     * @throws RuntimeException If the file cannot be written
     */
    private static function write(string $directory, string $path, string $source): void
    {
        // If this fails, writing the file fails too, unless another process has created the directory meanwhile.
        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }

        if (file_put_contents($path, $source) !== \strlen($source)) {
            if (is_file($path)) {
                unlink($path);
            }

            throw new RuntimeException('The file ' . $path . ' could not be written.');
        }
    }
}
