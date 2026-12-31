<?php

declare(strict_types=1);

namespace Sloop\Migration\Command;

use Closure;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use Sloop\Console\Option;
use Sloop\Console\Project;
use Sloop\Terminal\Output;
use Throwable;

/**
 * Undoes the migrations of the last run, or a number of them: `jib migrate:rollback`.
 */
#[Command('Undo the migrations of the last run')]
final readonly class RollbackCommand
{
    /**
     * Take what creates the migrator.
     *
     * @param MigratorFactory $migrators Creates the migrator of the application
     */
    public function __construct(private MigratorFactory $migrators)
    {
    }

    /**
     * Undo the migrations.
     *
     * @param  Output        $out     Output for a line per migration
     * @param  Project       $project Where the application is
     * @param  int|null      $steps   Number of migrations to undo, or null for those of the last run
     * @param  bool          $force   Whether to undo them outside a development environment too
     * @return CommandResult With the names of the migrations as "rolled_back", or an error if --force is needed or the number is less than 1
     * @throws Throwable     If the migrator cannot be created or a migration stops
     */
    public function run(
        Output $out,
        Project $project,
        #[Option('steps', 'Undo this many migrations, the newest first, instead of those of the last run')]
        ?int $steps = null,
        #[Option('force', 'Undo them even if APP_ENV is not a development environment')]
        bool $force = false,
    ): CommandResult {
        if ($steps !== null && $steps < 1) {
            return CommandResult::error('--steps must be 1 or greater, got ' . $steps . '.');
        }

        $refusal = UndoGuard::refusal($force);
        if ($refusal !== null) {
            return $refusal;
        }

        $migrator   = $this->migrators->create($project);
        $rolledBack = new Progress($out, 'Undoing', 'undone')
            ->follow(static fn (Closure $onStart): array => $migrator->rollback($steps, $onStart));

        if ($rolledBack === []) {
            $out->line('There is nothing to undo.');
        }

        return CommandResult::success(['rolled_back' => $rolledBack]);
    }
}
