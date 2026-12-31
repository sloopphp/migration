<?php

declare(strict_types=1);

namespace Sloop\Migration\Command;

use Closure;
use RuntimeException;
use Sloop\Terminal\Output;
use Sloop\Terminal\WriteException;
use Throwable;
use TypeError;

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
     * @throws Throwable    Whatever it throws, or what the output throws when it does not take a line
     */
    public function during(Closure $task): mixed
    {
        $level = ob_get_level();
        ob_start($this->take(...), 1);
        try {
            return $task();
        } finally {
            // The task can have closed the buffer, or left others open in it.
            foreach (\array_slice(ob_get_status(true), $level) as $ignored) {
                ob_end_flush();
            }
        }
    }

    /**
     * Write what has been printed since the last line feed.
     *
     * @return void
     * @throws RuntimeException If PCRE fails on the text
     * @throws TypeError        If the output has been closed
     * @throws WriteException   If the output does not take the line
     */
    public function endLine(): void
    {
        if ($this->pending !== '') {
            $line          = $this->pending;
            $this->pending = '';
            $this->out->line($line);
        }
    }

    /**
     * Take a piece of printed text, and write the lines that it ends.
     *
     * PHP closes the buffer after a fatal error too, so the last line is not lost then.
     *
     * @param  string           $printed Text that was printed
     * @param  int              $phase   What PHP does with the buffer, as PHP_OUTPUT_HANDLER_* flags
     * @return string           Nothing, so that PHP prints nothing itself
     * @throws RuntimeException If PCRE fails on the text
     * @throws TypeError        If the output has been closed
     * @throws WriteException   If the output does not take a line
     */
    private function take(string $printed, int $phase): string
    {
        $lines         = explode("\n", $this->pending . $printed);
        $this->pending = array_pop($lines);
        foreach ($lines as $line) {
            $this->out->line(rtrim($line, "\r"));
        }
        if (($phase & \PHP_OUTPUT_HANDLER_FINAL) !== 0) {
            $this->endLine();
        }

        return '';
    }
}
