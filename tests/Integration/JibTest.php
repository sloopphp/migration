<?php

declare(strict_types=1);

namespace Sloop\Migration\Tests\Integration;

use Sloop\Migration\Tests\Support\ApplicationDirectory;
use Sloop\Migration\Tests\Support\MigrationIntegrationTestCase;

/**
 * Runs the commands in a process of their own, in an application with a configuration.
 */
final class JibTest extends MigrationIntegrationTestCase
{
    private const string USERS = '20260501000000_create_users_table';

    private const string POSTS = '20260502000000_create_posts_table';

    private ApplicationDirectory $application;

    protected function setUp(): void
    {
        parent::setUp();

        $this->application = new ApplicationDirectory();
        $this->application->write('config/database.php', <<<'PHP'
            <?php

            return [
                'default'     => 'main',
                'connections' => ['main' => [
                    'driver'   => 'mysql',
                    'host'     => getenv('DB_HOST') ?: '127.0.0.1',
                    'port'     => (int) (getenv('DB_PORT') ?: 3306),
                    'database' => getenv('DB_NAME') ?: 'sloop_test',
                    'username' => getenv('DB_USER') ?: 'sloop',
                    'password' => getenv('DB_PASS') ?: 'secret',
                    'prefix'   => 'test_migration_',
                    'options'  => [PDO::ATTR_STRINGIFY_FETCHES => getenv('SLOOP_TEST_STRINGIFY') === '1'],
                ]],
            ];
            PHP);
        $this->application->write('config/migration.php', '<?php return [\'table\' => \'jib_history\'];');
        $this->application->writeMigration(
            self::USERS,
            'CreateUsersTable',
            '$db->statement(\'CREATE TABLE \' . $db->quoteTable(\'users\') . \' (id INT UNSIGNED NOT NULL PRIMARY KEY)\');',
            '$db->statement(\'DROP TABLE \' . $db->quoteTable(\'users\'));',
        );
        $this->application->writeMigration(
            self::POSTS,
            'CreatePostsTable',
            '$db->statement(\'CREATE TABLE \' . $db->quoteTable(\'posts\') . \' (id INT UNSIGNED NOT NULL PRIMARY KEY)\');',
            '$db->statement(\'DROP TABLE \' . $db->quoteTable(\'posts\'));',
        );
    }

    protected function tearDown(): void
    {
        $this->application->remove();

        parent::tearDown();
    }

    /**
     * @param  list<string>               $words
     * @return array{int, string, string}
     */
    private function jib(array $words, ?string $environment = 'testing', bool $stringify = false): array
    {
        $variables = [...getenv(), 'SLOOP_TEST_APPLICATION' => $this->application->path, 'SLOOP_TEST_STRINGIFY' => $stringify ? '1' : '0'];
        unset($variables['APP_ENV']);
        if ($environment !== null) {
            $variables['APP_ENV'] = $environment;
        }
        $output  = $this->application->path . '/output.txt';
        $errors  = $this->application->path . '/errors.txt';
        $process = proc_open(
            [\PHP_BINARY, __DIR__ . '/../Fixtures/jib.php', ...$words],
            [1 => ['file', $output, 'w'], 2 => ['file', $errors, 'w']],
            $pipes,
            null,
            $variables,
        );
        $this->assertIsResource($process);

        return [proc_close($process), (string) file_get_contents($output), (string) file_get_contents($errors)];
    }

    /**
     * @return array<mixed>
     */
    private function decode(string $json): array
    {
        $decoded = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    public function testMigrationsAreAppliedListedAndUndone(): void
    {
        $this->assertSame([0, 'Applying: ' . self::USERS . "\nApplying: " . self::POSTS . "\n", ''], $this->jib(['migrate']));
        $this->assertSame(['test_migration_jib_history', 'test_migration_posts', 'test_migration_users'], $this->migrationTableNames());
        $this->assertSame([0, "There is nothing to apply.\n", ''], $this->jib(['migrate']));

        [$code, $output] = $this->jib(['migrate:status', '--json']);
        $this->assertSame(0, $code);
        $data = $this->decode($output)['data'];
        $this->assertIsArray($data);
        $this->assertIsArray($data['migrations']);
        $this->assertSame([self::USERS, self::POSTS], array_column($data['migrations'], 'name'));
        $this->assertSame([1, 1], array_column($data['migrations'], 'batch'));
        $this->assertSame([true, true], array_column($data['migrations'], 'has_file'));
        foreach (array_column($data['migrations'], 'applied_time') as $time) {
            $this->assertIsString($time);
            $this->assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d\z/', $time);
        }

        $this->assertSame([0, 'Undoing: ' . self::POSTS . "\n", ''], $this->jib(['migrate:rollback', '--steps=1']));
        $this->assertSame(['test_migration_jib_history', 'test_migration_users'], $this->migrationTableNames());

        $this->assertSame(
            [0, '{"data":{"rolled_back":["' . self::USERS . '"]}}' . "\n", 'Undoing: ' . self::USERS . "\n"],
            $this->jib(['migrate:reset', '--json']),
        );
        $this->assertSame(['test_migration_jib_history'], $this->migrationTableNames());
    }

    public function testFailureNamesTheMigrationAndItsLine(): void
    {
        $this->application->writeMigration('20260503000000_break_things', 'BreakThings', '$db->statement(\'ALTER TABLE test_migration_missing ADD COLUMN x INT\');');

        [$code, $output, $errors] = $this->jib(['migrate', '--json']);

        $this->assertSame(1, $code);
        $this->assertStringStartsWith('Applying: ' . self::USERS . "\nApplying: " . self::POSTS . "\nApplying: 20260503000000_break_things\n", $errors);
        $error = $this->decode($output)['error'];
        $this->assertIsArray($error);
        $this->assertIsString($error['message']);
        $this->assertStringStartsWith('Stopped at migration 20260503000000_break_things after 2 applied: ', $error['message']);
        $this->assertStringContainsString('20260503000000_break_things.php:6', stripslashes($output));
    }

    public function testUndoingNeedsForceWithoutAnEnvironment(): void
    {
        $this->jib(['migrate']);

        foreach (['migrate:rollback', 'migrate:reset'] as $command) {
            [$code, $output] = $this->jib([$command, '--json'], null);
            $this->assertSame(1, $code);
            $error = $this->decode($output)['error'];
            $this->assertIsArray($error);
            $this->assertSame(['required_option' => 'force'], $error['errors']);
        }
        $this->assertCount(3, $this->migrationTableNames());

        $this->assertSame(0, $this->jib(['migrate:reset', '--force'], null)[0]);
        $this->assertCount(1, $this->migrationTableNames());
    }

    public function testMakeMigrationWorksInAnApplicationThatCannotStart(): void
    {
        $this->application->write('config/database.php', '<?php return 1;');

        [$code, $output] = $this->jib(['make:migration', 'add_email_to_users', '--json']);

        $this->assertSame(0, $code);
        $data = $this->decode($output)['data'];
        $this->assertIsArray($data);
        $this->assertIsArray($data['files']);
        $this->assertCount(1, $data['files']);
        $this->assertIsString($data['files'][0]);
        $this->assertFileExists($this->application->path . '/' . $data['files'][0]);
        $this->assertSame(1, $this->jib(['migrate'])[0]);
    }

    public function testWhatAMigrationPrintsStaysOutOfTheJson(): void
    {
        $this->application->writeMigration('20260503000000_say_things', 'SayThings', 'echo "3 rows moved\n";', 'echo \'undone\';');

        [$code, $output, $errors] = $this->jib(['migrate', '--json']);
        $this->assertSame(0, $code);
        $this->assertSame(['data' => ['applied' => [self::USERS, self::POSTS, '20260503000000_say_things']]], $this->decode($output));
        $this->assertStringEndsWith("Applying: 20260503000000_say_things\n3 rows moved\n", $errors);

        $this->assertSame(
            [0, '{"data":{"rolled_back":["20260503000000_say_things"]}}' . "\n", "Undoing: 20260503000000_say_things\nundone\n"],
            $this->jib(['migrate:rollback', '--steps=1', '--json']),
        );
    }

    public function testWhatAMigrationPrintsBeforeAFatalErrorStaysOutOfTheJson(): void
    {
        $this->application->writeMigration('20260503000000_die_halfway', 'DieHalfway', 'echo \'Half way\'; require __DIR__ . \'/../../broken.php\';');
        $this->application->write('broken.php', '<?php final class CannotBeExtended {} class ExtendsIt extends CannotBeExtended {}');

        [$code, $output, $errors] = $this->jib(['migrate', '--json']);

        $this->assertNotSame(0, $code);
        $this->assertArrayHasKey('error', $this->decode($output));
        $this->assertStringContainsString("Applying: 20260503000000_die_halfway\n", $errors);
        $this->assertStringContainsString('Half way', $errors);
    }

    public function testWorksOnAConnectionThatReturnsNumbersAsStrings(): void
    {
        $this->assertSame(0, $this->jib(['migrate'], stringify: true)[0]);
        $this->assertSame([0, "There is nothing to apply.\n", ''], $this->jib(['migrate'], stringify: true));

        [$code, $output] = $this->jib(['migrate:status', '--json'], stringify: true);
        $this->assertSame(0, $code);
        $data = $this->decode($output)['data'];
        $this->assertIsArray($data);
        $this->assertIsArray($data['migrations']);
        $this->assertSame([1, 1], array_column($data['migrations'], 'batch'));

        $this->assertSame(0, $this->jib(['migrate:rollback'], stringify: true)[0]);
        $this->assertSame(['test_migration_jib_history'], $this->migrationTableNames());
    }

    public function testAMissingDownIsReportedWithTheNameOfTheFile(): void
    {
        $this->jib(['migrate']);
        $this->application->write('database/migrations/' . self::POSTS . '.php', '<?php final class CreatePostsTable extends Sloop\Migration\Migration { public function up(Sloop\Database\Connection $db): void {} }');

        foreach (['migrate:rollback', 'migrate:reset'] as $command) {
            [$code, $output, $errors] = $this->jib([$command, '--json']);

            $this->assertNotSame(0, $code);
            $this->assertArrayHasKey('error', $this->decode($output));
            $this->assertStringContainsString(self::POSTS . '.php', $errors);
        }
        $this->assertCount(3, $this->migrationTableNames());
    }

    public function testAMigrationThatClosesEveryBufferLeavesTheJsonOfTheNextOneAlone(): void
    {
        $this->application->writeMigration('20260503000000_close_all', 'CloseAll', 'while (ob_get_level() > 0) { ob_end_clean(); }');
        $this->application->writeMigration('20260504000000_say_two', 'SayTwo', 'echo "two\n";');

        [$code, $output, $errors] = $this->jib(['migrate', '--json']);

        $this->assertSame(0, $code);
        $this->assertArrayHasKey('data', $this->decode($output));
        $this->assertStringEndsWith("Applying: 20260504000000_say_two\ntwo\n", $errors);
    }
}
