<?php

declare(strict_types=1);

namespace Sloop\Migration\Command;

use DateTimeInterface;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use Sloop\Console\Project;
use Sloop\Terminal\Output;
use Throwable;

/**
 * Shows which migrations have run: `jib migrate:status`.
 */
#[Command('Show which migrations have run')]
final readonly class StatusCommand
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
     * Show the migrations.
     *
     * It succeeds whether or not some of them have not run.
     *
     * @param  Output        $out     Output for the table
     * @param  Project       $project Where the application is
     * @return CommandResult With name, batch, applied_time and has_file of each migration as "migrations"
     * @throws Throwable     If the migrator cannot be created, or the directory or the history cannot be read
     */
    public function run(Output $out, Project $project): CommandResult
    {
        $migrations = [];
        $rows       = [];
        foreach ($this->migrators->create($project)->status() as $status) {
            $time         = $status->appliedTime?->format(DateTimeInterface::ATOM);
            $migrations[] = [
                'name'         => $status->name,
                'batch'        => $status->batch,
                'applied_time' => $time,
                'has_file'     => $status->hasFile,
            ];
            $rows[]       = [$status->name, (string) $status->batch, $time ?? 'not applied', $status->hasFile ? '' : 'missing'];
        }

        if ($rows === []) {
            $out->line('There are no migrations.');
        } else {
            $out->table(['Migration', 'Batch', 'Applied', 'File'], $rows);
        }

        return CommandResult::success(['migrations' => $migrations]);
    }
}
