<?php

declare(strict_types=1);

namespace Sloop\Migration\Command;

use RuntimeException;

/**
 * Asks PHP whether it accepts a source.
 *
 * It refuses words such as "list" as the name of a class. A list of them here would miss those of a later version.
 *
 * @internal Not part of the public API. It may change without notice.
 */
final readonly class PhpSyntax
{
    /**
     * Choose the PHP to ask.
     *
     * @param string $binary Path of the PHP executable
     */
    public function __construct(private string $binary)
    {
    }

    /**
     * Check a source without running it.
     *
     * @param  string           $source Source to check
     * @return string|null      What PHP says, or null if it accepts the source
     * @throws RuntimeException If PHP cannot be started
     */
    public function error(string $source): ?string
    {
        // Without php.ini, which could load an extension that writes something first.
        $process = proc_open([$this->binary, '-n', '-d', 'log_errors=0', '-l'], [['pipe', 'r'], ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('PHP could not be started to check the source: ' . $this->binary);
        }

        fwrite($pipes[0], $source);
        fclose($pipes[0]);
        $said = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return proc_close($process) === 0 ? null : explode("\n", trim($said, "\r\n"))[0];
    }
}
