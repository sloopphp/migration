<?php

declare(strict_types=1);

namespace Sloop\Migration\Command;

use Closure;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use Sloop\Console\Project;
use Sloop\Terminal\Output;
use Throwable;

/**
 * Applies the migrations that have not run yet: `jib migrate`.
 */
#[Command('Apply the migrations that have not run yet')]
final readonly class MigrateCommand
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
     * Apply the migrations.
     *
     * @param  Output        $out     Output for a line per migration
     * @param  Project       $project Where the application is
     * @return CommandResult With the names of the migrations as "applied"
     * @throws Throwable     If the migrator cannot be created or a migration stops
     */
    public function run(Output $out, Project $project): CommandResult
    {
        $migrator = $this->migrators->create($project);
        $applied  = new Progress($out, 'Applying', 'applied')
            ->follow(static fn (Closure $onStart): array => $migrator->run($onStart));

        if ($applied === []) {
            $out->line('There is nothing to apply.');
        }

        return CommandResult::success(['applied' => $applied]);
    }
}
