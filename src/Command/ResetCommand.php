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
 * Undoes every migration: `jib migrate:reset`.
 */
#[Command('Undo every migration')]
final readonly class ResetCommand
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
     * @param  bool          $force   Whether to undo them outside a development environment too
     * @return CommandResult With the names of the migrations as "rolled_back", or an error if --force is needed
     * @throws Throwable     If the migrator cannot be created or a migration stops
     */
    public function run(
        Output $out,
        Project $project,
        #[Option('force', 'Undo them even if APP_ENV is not a development environment')]
        bool $force = false,
    ): CommandResult {
        $refusal = UndoGuard::refusal($force);
        if ($refusal !== null) {
            return $refusal;
        }

        $migrator   = $this->migrators->create($project);
        $rolledBack = new Progress($out, 'Undoing', 'undone')
            ->follow(static fn (Closure $onStart): array => $migrator->reset($onStart));

        if ($rolledBack === []) {
            $out->line('There is nothing to undo.');
        }

        return CommandResult::success(['rolled_back' => $rolledBack]);
    }
}
