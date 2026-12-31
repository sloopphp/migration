<?php

declare(strict_types=1);

namespace Sloop\Migration\Tests\Unit\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Sloop\Migration\Command\MigrateCommand;
use Sloop\Migration\Command\ResetCommand;
use Sloop\Migration\Command\RollbackCommand;
use Sloop\Migration\Tests\Support\ThrowsAssertions;
use Sloop\Support\Env;

final class UndoCommandsTest extends CommandTestCase
{
    use ThrowsAssertions;

    /**
     * @param array<string, string> $migrations
     */
    private function migrate(array $migrations): void
    {
        foreach ($migrations as $name => $className) {
            $this->application->writeMigration($name, $className);
            $this->migrators->create($this->project)->run();
        }
    }

    public function testRollbackUndoesTheMigrationsOfTheLastRun(): void
    {
        $this->migrate(['20260501000000_cr_first' => 'CrFirst']);
        $this->application->writeMigration('20260502000000_cr_second', 'CrSecond');
        $this->application->writeMigration('20260503000000_cr_third', 'CrThird');
        $this->migrators->create($this->project)->run();

        $result = Env::withEnv(
            ['APP_ENV' => 'development'],
            fn () => new RollbackCommand($this->migrators)->run($this->out, $this->project),
        );

        $this->assertNull($result->message);
        $this->assertSame(['rolled_back' => ['20260503000000_cr_third', '20260502000000_cr_second']], $result->data);
        $this->assertSame("Undoing: 20260503000000_cr_third\nUndoing: 20260502000000_cr_second\n", $this->written());
        $this->assertSame([['name' => '20260501000000_cr_first', 'batch' => 1]], $this->history());
    }

    public function testRollbackWithStepsUndoesThatMany(): void
    {
        $this->migrate(['20260501000000_cr_steps_a' => 'CrStepsA', '20260502000000_cr_steps_b' => 'CrStepsB', '20260503000000_cr_steps_c' => 'CrStepsC']);

        $result = Env::withEnv(
            ['APP_ENV' => 'testing'],
            fn () => new RollbackCommand($this->migrators)->run($this->out, $this->project, 2),
        );

        $this->assertSame(['rolled_back' => ['20260503000000_cr_steps_c', '20260502000000_cr_steps_b']], $result->data);
    }

    public function testRollbackRefusesStepsBelowOneBeforeItConnects(): void
    {
        $result = Env::withEnv(
            ['APP_ENV' => 'development'],
            fn () => new RollbackCommand($this->migrators)->run($this->out, $this->project, 0),
        );

        $this->assertSame('--steps must be 1 or greater, got 0.', $result->message);
        $this->assertSame([], $this->connections->hosts);
    }

    public function testRollbackAcceptsOneStep(): void
    {
        $this->migrate(['20260501000000_cr_one_step' => 'CrOneStep']);

        $result = Env::withEnv(
            ['APP_ENV' => 'development'],
            fn () => new RollbackCommand($this->migrators)->run($this->out, $this->project, 1),
        );

        $this->assertSame(['rolled_back' => ['20260501000000_cr_one_step']], $result->data);
    }

    public function testRollbackNamesTheMigrationThatStopped(): void
    {
        $this->application->writeMigration('20260501000000_cr_stays', 'CrStays', '', 'throw new LogicException(\'No way back.\');');
        $this->application->writeMigration('20260502000000_cr_goes', 'CrGoes');
        $this->migrators->create($this->project)->run();

        $thrown = $this->assertThrows(RuntimeException::class, fn () => new RollbackCommand($this->migrators)->run($this->out, $this->project, force: true));

        $this->assertSame('Stopped at migration 20260501000000_cr_stays after 1 undone: No way back.', $thrown->getMessage());
        $this->assertSame([['name' => '20260501000000_cr_stays', 'batch' => 1]], $this->history());
    }

    public function testResetUndoesEveryMigration(): void
    {
        $this->migrate(['20260501000000_cr_reset_a' => 'CrResetA', '20260502000000_cr_reset_b' => 'CrResetB']);

        $result = Env::withEnv(
            ['APP_ENV' => 'dev'],
            fn () => new ResetCommand($this->migrators)->run($this->out, $this->project),
        );

        $this->assertNull($result->message);
        $this->assertSame(['rolled_back' => ['20260502000000_cr_reset_b', '20260501000000_cr_reset_a']], $result->data);
        $this->assertSame("Undoing: 20260502000000_cr_reset_b\nUndoing: 20260501000000_cr_reset_a\n", $this->written());
        $this->assertSame([], $this->history());
    }

    public function testSaysWhenThereIsNothingToUndo(): void
    {
        $this->application->write('database/migrations/.gitkeep', '');

        $rollback = new RollbackCommand($this->migrators)->run($this->out, $this->project, force: true);
        $reset    = new ResetCommand($this->migrators)->run($this->out, $this->project, true);

        $this->assertSame(['rolled_back' => []], $rollback->data);
        $this->assertSame(['rolled_back' => []], $reset->data);
        $this->assertSame("There is nothing to undo.\nThere is nothing to undo.\n", $this->written());
    }

    #[DataProvider('environmentsWithoutForce')]
    public function testDevelopmentNeedsNoForce(string $environment): void
    {
        $this->application->write('database/migrations/.gitkeep', '');

        [$rollback, $reset] = Env::withEnv(['APP_ENV' => $environment], fn (): array => [
            new RollbackCommand($this->migrators)->run($this->out, $this->project),
            new ResetCommand($this->migrators)->run($this->out, $this->project),
        ]);

        $this->assertNull($rollback->message);
        $this->assertNull($reset->message);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function environmentsWithoutForce(): iterable
    {
        foreach (['development', 'dev', 'local', 'testing'] as $environment) {
            yield $environment => [$environment];
        }
    }

    #[DataProvider('environmentsWithForce')]
    public function testOtherEnvironmentsNeedForceAndNothingIsConnected(?string $environment, string $described): void
    {
        [$rollback, $reset] = Env::withEnv(['APP_ENV' => $environment], fn (): array => [
            new RollbackCommand($this->migrators)->run($this->out, $this->project),
            new ResetCommand($this->migrators)->run($this->out, $this->project),
        ]);

        foreach ([$rollback, $reset] as $result) {
            $this->assertSame(
                'Undoing migrations can delete data, and APP_ENV is ' . $described . '. Add --force to do it anyway. '
                . 'It is not needed when APP_ENV is one of: development, dev, local, testing.',
                $result->message,
            );
            $this->assertSame(['required_option' => 'force'], $result->data);
        }
        $this->assertSame([], $this->connections->hosts);
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function environmentsWithForce(): iterable
    {
        yield 'not set' => [null, 'not set'];
        yield 'empty' => ['', '""'];
        yield 'production' => ['production', '"production"'];
        yield 'staging' => ['staging', '"staging"'];
        yield 'test' => ['test', '"test"'];
        yield 'other case' => ['Development', '"Development"'];
    }

    public function testForceUndoesInProductionAndMigrateNeedsNone(): void
    {
        $this->application->writeMigration('20260501000000_cr_forced', 'CrForced');

        $result = Env::withEnv(['APP_ENV' => 'production'], function () {
            $this->assertNull(new MigrateCommand($this->migrators)->run($this->out, $this->project)->message);

            return new RollbackCommand($this->migrators)->run($this->out, $this->project, force: true);
        });

        $this->assertSame(['rolled_back' => ['20260501000000_cr_forced']], $result->data);
    }
}
