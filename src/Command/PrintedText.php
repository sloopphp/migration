<?php

declare(strict_types=1);

namespace Sloop\Migration\Command;

use Closure;
use Sloop\Terminal\Output;
use Throwable;

/**
 * Writes what migrations print, such as with echo, to the output of the command.
 *
 * Otherwise it would get into the JSON document that --json prints.
 *
 * @internal Used by the commands.
 */
final class PrintedText
{
    /**
     * Text after the last line feed.
     *
     * @var string
     */
    private string $pending = '';

    /**
     * Number of output buffers that were open before the own one.
     *
     * @var int
     */
    private int $level = 0;

    /**
     * What the output threw when it did not take a line, or null while it takes them.
     *
     * @var Throwable|null
     */
    private ?Throwable $failure = null;

    /**
     * Take the output of the command.
     *
     * @param Output $out Output for the lines
     */
    public function __construct(private readonly Output $out)
    {
    }

    /**
     * Do something, and write each line that is printed meanwhile.
     *
     * @template T
     * @param  Closure(): T $task What to do
     * @return T            What it returned
     * @throws Throwable    Whatever it throws, or else what the output threw when it did not take a line
     */
    public function during(Closure $task): mixed
    {
        $this->open();
        try {
            $result = $task();
        } finally {
            $this->close();
        }
        $this->reportFailure();

        return $result;
    }

    /**
     * Write what is left of the text until now, and start again for what is printed next.
     *
     * Buffers that were left open or closed no longer change where the text goes.
     *
     * @return void
     * @throws Throwable What the output threw when it did not take a line
     */
    public function startAgain(): void
    {
        $this->close();
        $this->reportFailure();
        $this->open();
    }

    /**
     * Start to take what is printed.
     *
     * @return void
     */
    private function open(): void
    {
        $this->level = ob_get_level();
        ob_start($this->take(...), 1);
    }

    /**
     * Stop taking what is printed, and write what is left of it.
     *
     * @return void
     */
    private function close(): void
    {
        // A migration can have closed the buffer, or left others open in it.
        foreach (\array_slice(ob_get_status(true), $this->level) as $ignored) {
            ob_end_flush();
        }
    }

    /**
     * Throw what the output threw, if it did not take a line.
     *
     * @return void
     * @throws Throwable What the output threw
     */
    private function reportFailure(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    /**
     * Take a piece of printed text, and write the lines that it ends.
     *
     * PHP closes the buffer after a fatal error too, so the last line is not
     * lost then, unless memory has run out.
     *
     * @param  string $printed Text that was printed
     * @param  int    $phase   What PHP does with the buffer, as PHP_OUTPUT_HANDLER_* flags
     * @return string Nothing, so that PHP prints nothing itself
     */
    private function take(string $printed, int $phase): string
    {
        // Only appended while the line goes on: it can come in many small pieces.
        $this->pending .= $printed;
        if (str_contains($printed, "\n")) {
            $lines = explode("\n", $this->pending);
            $last  = array_pop($lines);
            foreach ($lines as $line) {
                $this->write(rtrim($line, "\r"));
            }
            $this->pending = $last;
        }
        if (($phase & \PHP_OUTPUT_HANDLER_FINAL) !== 0) {
            $this->writePending();
        }

        return '';
    }

    /**
     * Write what has been printed since the last line feed as a line, if there is something.
     *
     * @return void
     */
    private function writePending(): void
    {
        if ($this->pending !== '') {
            $line          = $this->pending;
            $this->pending = '';
            $this->write($line);
        }
    }

    /**
     * Write a line.
     *
     * The failure is kept for later: thrown from here, it would come out of
     * the echo and stop the migration halfway, and PHP would print the text
     * itself.
     *
     * @param  string $line Line to write
     * @return void
     */
    private function write(string $line): void
    {
        try {
            $this->out->line($line);
        } catch (Throwable $exception) {
            $this->failure = $exception;
        }
    }
}
