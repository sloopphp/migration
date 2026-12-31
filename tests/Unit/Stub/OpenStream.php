<?php

declare(strict_types=1);

namespace Sloop\Migration\Tests\Unit\Stub;

/**
 * The stream a command writes to, for a migration that closes it.
 */
final class OpenStream
{
    /**
     * @var resource|null
     */
    private static mixed $stream = null;

    /**
     * @param resource $stream
     */
    public static function remember(mixed $stream): void
    {
        self::$stream = $stream;
    }

    public static function close(): void
    {
        if (self::$stream !== null) {
            fclose(self::$stream);
            self::$stream = null;
        }
    }
}
