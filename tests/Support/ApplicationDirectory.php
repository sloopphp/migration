<?php

declare(strict_types=1);

namespace Sloop\Migration\Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * An application in a temporary directory, with migrations that a test writes.
 *
 * A class stays declared for the rest of the process, so no two tests that load
 * migrations in the process of PHPUnit may use one name.
 */
final readonly class ApplicationDirectory
{
    public string $path;

    public function __construct()
    {
        $path = sys_get_temp_dir() . '/sloop_test_migration_app_' . bin2hex(random_bytes(8));
        mkdir($path);
        $resolved = realpath($path);
        if ($resolved === false) {
            throw new RuntimeException('Could not create ' . $path . '.');
        }
        $this->path = $resolved;
    }

    public function remove(): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
        }
        rmdir($this->path);
    }

    public function write(string $file, string $source): void
    {
        $path = $this->path . '/' . $file;
        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), 0o777, true);
        }
        file_put_contents($path, $source);
    }

    public function writeMigration(string $name, string $className, string $up = '', string $down = ''): void
    {
        $this->write(
            'database/migrations/' . $name . '.php',
            '<?php' . "\n"
            . 'final class ' . $className . ' extends Sloop\Migration\Migration' . "\n"
            . '{' . "\n"
            . '    public function up(Sloop\Database\Connection $db): void' . "\n"
            . '    {' . "\n"
            . '        ' . $up . "\n"
            . '    }' . "\n"
            . '    public function down(Sloop\Database\Connection $db): void' . "\n"
            . '    {' . "\n"
            . '        ' . $down . "\n"
            . '    }' . "\n"
            . '}' . "\n",
        );
    }
}
