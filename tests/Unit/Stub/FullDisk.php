<?php

declare(strict_types=1);

namespace Sloop\Migration\Tests\Unit\Stub;

/**
 * File system on which every file is created, but takes no data.
 */
final class FullDisk
{
    /**
     * Path of its root.
     *
     * @var string
     */
    public const string ROOT = 'sloop-full-disk://root';

    /**
     * Paths of the files that were opened to write.
     *
     * @var list<string>
     */
    public static array $written = [];

    /**
     * Paths of the files that were deleted.
     *
     * @var list<string>
     */
    public static array $deleted = [];

    /**
     * Set by PHP.
     *
     * @var resource|null
     */
    public mixed $context = null;

    public static function mount(): void
    {
        self::$written = [];
        self::$deleted = [];
        stream_wrapper_register('sloop-full-disk', self::class);
    }

    public static function unmount(): void
    {
        stream_wrapper_unregister('sloop-full-disk');
    }

    // phpcs:disable PSR1.Methods.CamelCapsMethodName -- PHP calls the methods by these names.

    public function mkdir(string $path): bool
    {
        return true;
    }

    public function stream_open(string $path): bool
    {
        self::$written[] = $path;

        return true;
    }

    public function stream_write(string $data): int
    {
        return 0;
    }

    public function stream_close(): void
    {
    }

    /**
     * @return array<string, int>|false
     */
    public function url_stat(string $path): array|false
    {
        return \in_array($path, self::$written, true) ? ['mode' => 0o100644, 'size' => 0] : false;
    }

    public function unlink(string $path): bool
    {
        self::$deleted[] = $path;

        return true;
    }
}
