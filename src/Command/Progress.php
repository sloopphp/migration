<?php

declare(strict_types=1);

namespace Sloop\Migration\Command;

use Closure;
use RuntimeException;
use Sloop\Migration\AutocommitException;
use Sloop\Terminal\Output;
use Sloop\Terminal\WriteException;
use Throwable;
use TypeError;

/**
 * Writes a line for each migration that starts and what it prints, and says where a run stopped.
 *
 * @internal Used by the commands.
 */
final class Progress
{
    /**
     * What the migrations print.
     *
     * @var PrintedText
     */
    private readonly PrintedText $printed;

    /**
     * Name of the migration that has started last, or null while none has, its line is being written, or all have finished.
     *
     * @var string|null
     */
    private ?string $current = null;

    /**
     * Number of migrations that have started.
     *
     * @var int
     */
    private int $started = 0;

    /**
     * Name what is done to the migrations.
     *
     * @param Output $out   Output for the lines
     * @param string $doing Word before the name of each migration, such as "Applying"
     * @param string $done  Word for the ones that are finished, such as "applied"
     */
    public function __construct(
        private readonly Output $out,
        private readonly string $doing,
        private readonly string $done,
    ) {
        $this->printed = new PrintedText($out);
    }

    /**
     * Run migrations, and add to a failure which one stopped and how many were finished before it.
     *
     * What is thrown before the first migration starts is passed on untouched,
     * and so is what the output throws when it does not take the line of a
     * migration or what the one before it printed, and what is thrown after
     * the last one has finished: no migration has stopped then.
     *
     * @param  Closure(Closure(string): void): list<string> $task Runs the migrations and calls what it is given before each one
     * @return list<string>                                 Names of the migrations
     * @throws RuntimeException                             If a migration stops. The previous exception is the one that stopped it
     * @throws Throwable                                    Whatever else the task throws
     */
    public function follow(Closure $task): array
    {
        try {
            return $this->printed->during(function () use ($task): array {
                $names         = $task($this->start(...));
                $this->current = null;

                return $names;
            });
        } catch (AutocommitException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            if ($this->current === null) {
                throw $exception;
            }

            throw new RuntimeException(
                'Stopped at migration ' . $this->current . ' after ' . ($this->started - 1) . ' ' . $this->done
                . ': ' . $exception->getMessage(),
                previous: $exception,
            );
        }
    }

    /**
     * Write the line of a migration.
     *
     * @param  string           $name Name of the migration
     * @return void
     * @throws RuntimeException If PCRE fails on the name
     * @throws TypeError        If the output has been closed
     * @throws WriteException   If the output does not take the line
     */
    private function start(string $name): void
    {
        $this->current = null;
        $this->printed->startAgain();
        $this->out->line($this->doing . ': ', $name);
        $this->current = $name;
        ++$this->started;
    }
}
