<?php

declare(strict_types=1);

namespace Sloop\Migration\Tests\Unit\Command;

use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Sloop\Config\Config;
use Sloop\Config\InvalidConfigException;
use Sloop\Database\Exception\DatabaseException;
use Sloop\Migration\AutocommitException;
use Sloop\Migration\Command\MigrateCommand;
use Sloop\Migration\Tests\Support\ThrowsAssertions;
use Sloop\Terminal\Output;
use TypeError;
use UnexpectedValueException;

final class MigrateCommandTest extends CommandTestCase
{
    use ThrowsAssertions;

    public function testAppliesPendingMigrationsWithALineForEach(): void
    {
        $this->application->writeMigration('20260501000000_cm_add_users', 'CmAddUsers', '$db->statement(\'CREATE TABLE users (id INTEGER)\');');
        $this->application->writeMigration('20260502000000_cm_add_posts', 'CmAddPosts', '$db->statement(\'CREATE TABLE posts (id INTEGER)\');');

        $result = new MigrateCommand($this->migrators)->run($this->out, $this->project);

        $this->assertNull($result->message);
        $this->assertSame(['applied' => ['20260501000000_cm_add_users', '20260502000000_cm_add_posts']], $result->data);
        $this->assertSame("Applying: 20260501000000_cm_add_users\nApplying: 20260502000000_cm_add_posts\n", $this->written());
        $this->assertCount(2, $this->history());
        $this->assertSame(['primary'], $this->connections->hosts);
    }

    public function testSaysWhenThereIsNothingToApply(): void
    {
        $this->application->write('database/migrations/.gitkeep', '');

        $result = new MigrateCommand($this->migrators)->run($this->out, $this->project);

        $this->assertNull($result->message);
        $this->assertSame(['applied' => []], $result->data);
        $this->assertSame("There is nothing to apply.\n", $this->written());
    }

    public function testNamesTheMigrationThatStoppedAndKeepsWhatStoppedIt(): void
    {
        $this->application->writeMigration('20260501000000_cm_before_failure', 'CmBeforeFailure');
        $this->application->writeMigration('20260502000000_cm_failure', 'CmFailure', 'throw new DomainException(\'Not today.\');');
        $this->application->writeMigration('20260503000000_cm_after_failure', 'CmAfterFailure');

        $thrown = $this->assertThrows(
            RuntimeException::class,
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        );

        $this->assertSame(RuntimeException::class, $thrown::class);
        $this->assertSame('Stopped at migration 20260502000000_cm_failure after 1 applied: Not today.', $thrown->getMessage());
        $this->assertInstanceOf(DomainException::class, $thrown->getPrevious());
        $this->assertSame("Applying: 20260501000000_cm_before_failure\nApplying: 20260502000000_cm_failure\n", $this->written());
        $this->assertSame([['name' => '20260501000000_cm_before_failure', 'batch' => 1]], $this->history());
    }

    public function testNamesTheMigrationWhoseFileCannotBeLoaded(): void
    {
        $this->application->write('database/migrations/20260501000000_cm_no_class.php', '<?php');

        $thrown = $this->assertThrows(
            RuntimeException::class,
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        );

        $this->assertStringStartsWith('Stopped at migration 20260501000000_cm_no_class after 0 applied: Migration file ', $thrown->getMessage());
        $this->assertInstanceOf(UnexpectedValueException::class, $thrown->getPrevious());
    }

    public function testNamesTheMigrationThatCouldNotBeRecorded(): void
    {
        $this->application->writeMigration('20260501000000_cm_drops_history', 'CmDropsHistory', '$db->statement(\'DROP TABLE migrations\');');

        $thrown = $this->assertThrows(
            RuntimeException::class,
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        );

        $this->assertStringStartsWith('Stopped at migration 20260501000000_cm_drops_history after 0 applied: ', $thrown->getMessage());
        $this->assertInstanceOf(DatabaseException::class, $thrown->getPrevious());
    }

    public function testPassesOnWhatHappensBeforeTheFirstMigration(): void
    {
        $this->application->write('database/migrations/create_things.php', '<?php');

        $thrown = $this->assertThrows(
            UnexpectedValueException::class,
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        );

        $this->assertStringStartsWith('Migration file name must be ', $thrown->getMessage());
    }

    public function testPassesOnTheFailureToWriteALineAndStartsNothingAfterIt(): void
    {
        $this->application->writeMigration('20260501000000_cm_closes_output', 'CmClosesOutput', 'Sloop\Migration\Tests\Unit\Stub\OpenStream::close();');
        $this->application->writeMigration('20260502000000_cm_after_closed_output', 'CmAfterClosedOutput');

        $this->assertThrows(
            TypeError::class,
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        );

        $this->assertSame([['name' => '20260501000000_cm_closes_output', 'batch' => 1]], $this->history());
    }

    public function testRefusesAnApplicationWithoutTheDirectory(): void
    {
        $thrown = $this->assertThrows(
            RuntimeException::class,
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        );

        $this->assertSame(
            'Migration directory does not exist: ' . $this->application->path . \DIRECTORY_SEPARATOR . 'database' . \DIRECTORY_SEPARATOR . 'migrations',
            $thrown->getMessage(),
        );
    }

    public function testRecordsInTheTableOfTheConfiguration(): void
    {
        $this->application->writeMigration('20260501000000_cm_other_table', 'CmOtherTable');

        Config::withConfig(
            ['migration' => ['table' => 'schema_history']],
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        );

        $this->assertSame([['name' => '20260501000000_cm_other_table', 'batch' => 1]], $this->history('schema_history'));
    }

    public function testRefusesAConfigurationWithAnUnknownKeyBeforeItConnects(): void
    {
        $thrown = $this->assertThrows(InvalidConfigException::class, fn () => Config::withConfig(
            ['migration' => ['table' => 'schema_history', 'tables' => 'migrations']],
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        ));

        $this->assertSame('Config migration has an unknown key "tables". The only key is "table".', $thrown->getMessage());
        $this->assertSame([], $this->connections->hosts);
    }

    public function testRefusesAConfigurationThatIsNoArray(): void
    {
        $thrown = $this->assertThrows(InvalidConfigException::class, fn () => Config::withConfig(
            ['migration' => 'migrations'],
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        ));

        $this->assertSame('Config migration must be an array, string given.', $thrown->getMessage());
    }

    public function testRefusesATableNameThatWouldNeedQuoting(): void
    {
        $this->application->write('database/migrations/.gitkeep', '');

        $thrown = $this->assertThrows(InvalidArgumentException::class, fn () => Config::withConfig(
            ['migration' => ['table' => 'app.migrations']],
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        ));

        $this->assertSame('Migration history table must be one or more letters, digits and underscores, got "app.migrations".', $thrown->getMessage());
    }

    public function testOutputThatTakesNothingStopsBeforeTheFirstMigration(): void
    {
        $this->application->writeMigration('20260501000000_cm_read_only_output', 'CmReadOnlyOutput');
        $stream = fopen('php://memory', 'r');
        $this->assertIsResource($stream);
        $out = new Output($stream, false);
        fclose($stream);

        $this->assertThrows(TypeError::class, fn () => new MigrateCommand($this->migrators)->run($out, $this->project));

        $this->assertSame([], $this->history());
    }

    public function testRefusesAConfigurationWhoseTableIsNull(): void
    {
        $thrown = $this->assertThrows(InvalidConfigException::class, fn () => Config::withConfig(
            ['migration' => ['table' => null]],
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        ));

        $this->assertSame('Config migration.table must be a string, null given.', $thrown->getMessage());
        $this->assertSame([], $this->connections->hosts);
    }

    public function testDoesNotNameAMigrationWhenAllHaveFinishedAndAutocommitStaysOn(): void
    {
        $this->application->writeMigration('20260501000000_cm_autocommit_stays_on', 'CmAutocommitStaysOn');
        $this->server->autocommit               = 0;
        $this->server->failTurningAutocommitOff = true;

        $thrown = $this->assertThrows(
            AutocommitException::class,
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        );

        $this->assertStringStartsWith('Everything else is done, but autocommit could not be turned back off: ', $thrown->getMessage());
        $this->assertCount(1, $this->history());
    }

    public function testWritesWhatMigrationsPrintAfterTheirLine(): void
    {
        $this->application->writeMigration('20260501000000_cm_prints', 'CmPrints', 'echo \'1 \'; echo "row\r\n2 rows\n\n3"; echo \'!\';');
        $this->application->writeMigration('20260502000000_cm_prints_more', 'CmPrintsMore', 'echo "done\n";');

        $this->expectOutputString('');
        new MigrateCommand($this->migrators)->run($this->out, $this->project);

        $this->assertSame(
            "Applying: 20260501000000_cm_prints\n1 row\n2 rows\n\n3!\nApplying: 20260502000000_cm_prints_more\ndone\n",
            $this->written(),
        );
    }

    public function testWritesWhatTheMigrationPrintedThatStopped(): void
    {
        $this->application->writeMigration('20260501000000_cm_prints_and_stops', 'CmPrintsAndStops', 'echo \'Half way\'; throw new DomainException(\'Not today.\');');

        $this->expectOutputString('');
        $this->assertThrows(
            RuntimeException::class,
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        );

        $this->assertSame("Applying: 20260501000000_cm_prints_and_stops\nHalf way\n", $this->written());
    }

    public function testClosesTheOutputBuffersThatAMigrationLeavesOpen(): void
    {
        $this->application->writeMigration('20260501000000_cm_leaves_buffers', 'CmLeavesBuffers', 'ob_start(); ob_start(); echo \'In a buffer\';');
        $level = ob_get_level();

        $this->expectOutputString('');
        new MigrateCommand($this->migrators)->run($this->out, $this->project);

        $this->assertSame($level, ob_get_level());
        $this->assertSame("Applying: 20260501000000_cm_leaves_buffers\nIn a buffer\n", $this->written());
    }

    public function testDoesNotNameAMigrationWhenTheTextAfterTheLastOneCannotBeWritten(): void
    {
        $this->application->writeMigration('20260501000000_cm_last_text', 'CmLastText', 'echo \'Lost\'; Sloop\Migration\Tests\Unit\Stub\OpenStream::close();');

        $this->assertThrows(
            TypeError::class,
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        );

        $this->assertCount(1, $this->history());
    }

    public function testStopsAfterTheMigrationWhoseTextCannotBeWritten(): void
    {
        $this->application->writeMigration('20260501000000_cm_text_is_lost', 'CmTextIsLost', 'Sloop\Migration\Tests\Unit\Stub\OpenStream::close(); echo "Lost\nLost, too\n";');
        $this->application->writeMigration('20260502000000_cm_after_lost_text', 'CmAfterLostText');

        $this->expectOutputString('');
        $this->assertThrows(
            TypeError::class,
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        );

        $this->assertSame([['name' => '20260501000000_cm_text_is_lost', 'batch' => 1]], $this->history());
    }

    public function testNamesTheMigrationThatStoppedAlsoIfItsTextCannotBeWritten(): void
    {
        $this->application->writeMigration('20260501000000_cm_text_is_lost_and_stops', 'CmTextIsLostAndStops', 'Sloop\Migration\Tests\Unit\Stub\OpenStream::close(); echo "Lost\n"; throw new DomainException(\'Not today.\');');

        $this->expectOutputString('');
        $thrown = $this->assertThrows(
            RuntimeException::class,
            fn () => new MigrateCommand($this->migrators)->run($this->out, $this->project),
        );

        $this->assertSame('Stopped at migration 20260501000000_cm_text_is_lost_and_stops after 0 applied: Not today.', $thrown->getMessage());
    }

    public function testWritesTheTextOfAMigrationBeforeTheLineOfTheNextOne(): void
    {
        $this->application->writeMigration('20260501000000_cm_leaves_one_buffer', 'CmLeavesOneBuffer', 'ob_start(); echo "One\n";');
        $this->application->writeMigration('20260502000000_cm_after_open_buffer', 'CmAfterOpenBuffer', 'echo "Two\n";');

        $this->expectOutputString('');
        new MigrateCommand($this->migrators)->run($this->out, $this->project);

        $this->assertSame(
            "Applying: 20260501000000_cm_leaves_one_buffer\nOne\nApplying: 20260502000000_cm_after_open_buffer\nTwo\n",
            $this->written(),
        );
    }

    public function testWritesTheTextAfterAMigrationThatClosesTheBuffer(): void
    {
        $this->application->writeMigration('20260501000000_cm_closes_the_buffer', 'CmClosesTheBuffer', 'ob_end_clean();');
        $this->application->writeMigration('20260502000000_cm_after_closed_buffer', 'CmAfterClosedBuffer', 'echo "Two\n";');

        $this->expectOutputString('');
        new MigrateCommand($this->migrators)->run($this->out, $this->project);

        $this->assertSame(
            "Applying: 20260501000000_cm_closes_the_buffer\nApplying: 20260502000000_cm_after_closed_buffer\nTwo\n",
            $this->written(),
        );
    }
}
