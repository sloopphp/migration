<?php

declare(strict_types=1);

namespace Sloop\Migration\Tests\Unit\Command;

use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Sloop\Console\CommandResult;
use Sloop\Console\Project;
use Sloop\Migration\Command\MakeMigrationCommand;
use Sloop\Migration\Command\MigrateCommand;
use Sloop\Migration\Migrator;
use Sloop\Migration\Tests\Support\ThrowsAssertions;
use Sloop\Migration\Tests\Unit\Stub\FullDisk;

final class MakeMigrationCommandTest extends CommandTestCase
{
    use ThrowsAssertions;

    /**
     * @var list<string>
     */
    private array $autoloaded = [];

    private function make(string $name): CommandResult
    {
        return new MakeMigrationCommand()->run($this->out, $this->project, $name);
    }

    /**
     * @return list<string>
     */
    private function fileNames(): array
    {
        $paths = glob($this->application->path . '/database/migrations/*');

        return array_map(basename(...), $paths === false ? [] : $paths);
    }

    public function testCreatesTheFileAndTheDirectoryWithoutAConnection(): void
    {
        $result = $this->make('create_users_table');

        $this->assertNull($result->message);
        $fileNames = $this->fileNames();
        $this->assertCount(1, $fileNames);
        $this->assertMatchesRegularExpression('/\A\d{14}_create_users_table\.php\z/', $fileNames[0]);
        $path = 'database' . \DIRECTORY_SEPARATOR . 'migrations' . \DIRECTORY_SEPARATOR . $fileNames[0];
        $this->assertSame(['files' => [$path]], $result->data);
        $this->assertSame('Created: ' . $path . "\n", $this->written());
        $this->assertSame([], $this->connections->hosts);
        $this->assertSame(
            <<<'PHP'
                <?php

                declare(strict_types=1);

                use Sloop\Database\Connection;
                use Sloop\Migration\Migration;

                final class CreateUsersTable extends Migration
                {
                    public function up(Connection $db): void
                    {
                        throw new LogicException('Write what this migration changes.');
                    }

                    public function down(Connection $db): void
                    {
                        throw new LogicException('Write how to undo this migration.');
                    }
                }

                PHP,
            file_get_contents($this->application->path . '/' . $path),
        );
    }

    #[DataProvider('timezones')]
    public function testNamesTheFileAfterTheTimeInTheTimezoneOfPhp(string $timezone): void
    {
        $before = date_default_timezone_get();
        date_default_timezone_set($timezone);

        try {
            $from = new DateTimeImmutable();
            $this->make('timed');
            $to = new DateTimeImmutable();
        } finally {
            date_default_timezone_set($before);
        }

        $version = substr($this->fileNames()[0], 0, 14);
        $this->assertGreaterThanOrEqual($from->format('YmdHis'), $version);
        $this->assertLessThanOrEqual($to->format('YmdHis'), $version);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function timezones(): iterable
    {
        yield 'ahead of UTC' => ['Pacific/Kiritimati'];
        yield 'behind UTC' => ['Pacific/Pago_Pago'];
    }

    public function testTheMigrationStopsUntilItIsWritten(): void
    {
        $this->make('make_not_written_yet');

        $thrown = $this->assertThrows(
            RuntimeException::class,
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        );

        $this->assertInstanceOf(LogicException::class, $thrown->getPrevious());
        $this->assertStringEndsWith('_make_not_written_yet after 0 applied: Write what this migration changes.', $thrown->getMessage());
        $this->assertSame([], $this->history());
    }

    public function testDownStopsUntilItIsWritten(): void
    {
        $this->make('make_no_down_yet');
        $path   = $this->application->path . '/database/migrations/' . $this->fileNames()[0];
        $source = str_replace("throw new LogicException('Write what this migration changes.');", '', (string) file_get_contents($path));
        file_put_contents($path, $source);
        $migrator = new Migrator($this->connection, \dirname($path), 'migrations');
        $migrator->run();

        $thrown = $this->assertThrows(LogicException::class, static fn () => $migrator->rollback());

        $this->assertSame('Write how to undo this migration.', $thrown->getMessage());
        $this->assertCount(1, $this->history());
    }

    #[DataProvider('namesAgainstTheConvention')]
    public function testRefusesANameAgainstTheConvention(string $name): void
    {
        $result = $this->make($name);

        $this->assertSame(
            'The name of a migration must be lowercase snake_case and start with a letter, such as create_users_table, got "' . $name . '".',
            $result->message,
        );
        $this->assertDirectoryDoesNotExist($this->application->path . '/database');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesAgainstTheConvention(): iterable
    {
        yield 'empty' => [''];
        yield 'StudlyCase' => ['CreateUsersTable'];
        yield 'hyphens' => ['create-users-table'];
        yield 'parent directory' => ['../create_users_table'];
        yield 'another directory' => ['a/20260501000000_create_users_table'];
        yield 'backslash' => ['a\\create_users_table'];
        yield 'extension' => ['create_users_table.php'];
        yield 'digit first' => ['2_users'];
        yield 'line feed at the end' => ["create_users_table\n"];
        yield 'two underscores' => ['create__users'];
    }

    #[DataProvider('namesPhpHas')]
    public function testRefusesTheNameOfSomethingPhpHas(string $name, string $className): void
    {
        $result = $this->make($name);

        $this->assertSame('A migration cannot be named ' . $name . ': PHP already has something called ' . $className . '.', $result->message);
        $this->assertDirectoryDoesNotExist($this->application->path . '/database');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function namesPhpHas(): iterable
    {
        yield 'class' => ['exception', 'Exception'];
        yield 'class of two words' => ['date_time', 'DateTime'];
        yield 'interface' => ['countable', 'Countable'];
        yield 'enum' => ['rounding_mode', 'RoundingMode'];
    }

    public function testRefusesTheNameOfATrait(): void
    {
        if (!trait_exists('MakeTakenByTrait', false)) {
            $this->application->write('trait.php', '<?php trait MakeTakenByTrait {}');
            require $this->application->path . '/trait.php';
        }

        $this->assertSame(
            'A migration cannot be named make_taken_by_trait: PHP already has something called MakeTakenByTrait.',
            $this->make('make_taken_by_trait')->message,
        );
    }

    #[DataProvider('namesPhpDoesNotAccept')]
    public function testRefusesANameThatPhpDoesNotAcceptForAClass(string $name): void
    {
        $result = $this->make($name);

        $this->assertNotNull($result->message);
        $this->assertMatchesRegularExpression('/\AA migration cannot be named ' . $name . ': [A-Z][a-z ]+ error: .+ on line 8\z/', $result->message);
        $this->assertDirectoryDoesNotExist($this->application->path . '/database');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesPhpDoesNotAccept(): iterable
    {
        yield 'keyword' => ['list'];
        yield 'type' => ['string'];
        yield 'class that the file imports' => ['connection'];
        yield 'base class' => ['migration'];
    }

    public function testRefusesAClassThatAnotherMigrationDeclares(): void
    {
        $this->application->writeMigration('20260501000000_add_col1', 'AddCol1');

        $this->assertSame(
            'A migration cannot be named add_col1: 20260501000000_add_col1.php already declares the class AddCol1.',
            $this->make('add_col1')->message,
        );
        $this->assertSame(
            'A migration cannot be named addcol1: 20260501000000_add_col1.php already declares the class AddCol1.',
            $this->make('addcol1')->message,
        );
        $this->assertCount(1, $this->fileNames());
    }

    public function testNamesTheOtherMigrationAlsoForANameThatPhpDoesNotAccept(): void
    {
        $this->application->write('database/migrations/20260501000000_list.php', '<?php');

        $this->assertSame(
            'A migration cannot be named list: 20260501000000_list.php already declares the class List.',
            $this->make('list')->message,
        );
    }

    public function testDoesNotAutoloadTheClass(): void
    {
        $autoloader = function (string $className): void {
            $this->autoloaded[] = $className;
        };
        spl_autoload_register($autoloader);

        try {
            $this->make('make_not_autoloaded');
        } finally {
            spl_autoload_unregister($autoloader);
        }

        $this->assertNotContains('MakeNotAutoloaded', $this->autoloaded);
    }

    public function testCreatesADirectoryWithThePermissionsThatTheUmaskLeaves(): void
    {
        $before = umask(0);

        try {
            $this->make('make_open_directory');
        } finally {
            umask($before);
        }

        $this->assertSame(0o777, fileperms($this->application->path . '/database/migrations') & 0o777);
    }

    public function testSaysWhichFileCouldNotBeWritten(): void
    {
        $this->application->write('database/migrations', 'A file in the place of the directory.');
        set_error_handler(static fn (): bool => true);

        try {
            $thrown = $this->assertThrows(RuntimeException::class, fn () => $this->make('make_not_writable'));
        } finally {
            restore_error_handler();
        }

        $this->assertMatchesRegularExpression(
            '/\AThe file ' . preg_quote($this->application->path . \DIRECTORY_SEPARATOR . 'database' . \DIRECTORY_SEPARATOR . 'migrations' . \DIRECTORY_SEPARATOR, '/')
            . '\d{14}_make_not_writable\.php could not be written\.\z/',
            $thrown->getMessage(),
        );
    }

    public function testAddsAMigrationToOthers(): void
    {
        $this->application->writeMigration('20260501000000_add_first', 'AddFirst');

        $this->assertNull($this->make('add_second')->message);
        $this->assertCount(2, $this->fileNames());
    }

    public function testTakesTheNextSecondThatNoOtherMigrationHas(): void
    {
        // Longer than the test takes, so that the current second is one of them.
        $now = time();
        for ($second = 0; $second < 30; ++$second) {
            $this->application->writeMigration(date('YmdHis', $now + $second) . '_taken_' . $second, 'Taken' . $second);
        }

        $this->make('after_the_others');

        $this->assertContains(date('YmdHis', $now + 30) . '_after_the_others.php', $this->fileNames());
    }

    public function testDeletesAFileThatCouldNotBeWritten(): void
    {
        FullDisk::mount();
        set_error_handler(static fn (): bool => true);

        try {
            $this->assertThrows(
                RuntimeException::class,
                fn () => new MakeMigrationCommand()->run($this->out, new Project(FullDisk::ROOT), 'make_on_a_full_disk'),
            );
        } finally {
            restore_error_handler();
            FullDisk::unmount();
        }

        $this->assertCount(1, FullDisk::$written);
        $this->assertSame(FullDisk::$written, FullDisk::$deleted);
    }
}
