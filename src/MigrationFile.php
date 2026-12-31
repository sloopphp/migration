<?php

declare(strict_types=1);

namespace Sloop\Migration;

use Sloop\Support\Str;
use UnexpectedValueException;

/**
 * One migration file, read from its name.
 *
 * The name carries everything needed before the file is loaded: a 14-digit
 * timestamp, then an underscore, then a lowercase snake_case description
 * (`20260501000000_create_users_table.php`), whose StudlyCase form is the
 * class the file declares.
 *
 * @internal Applications follow the naming convention rather than use this class.
 */
final readonly class MigrationFile
{
    /**
     * Convention for the description: it starts with a letter and its words are joined by single underscores.
     *
     * @var string
     */
    private const string DESCRIPTION = '[a-z][a-z0-9]*(?:_[a-z0-9]+)*';

    /**
     * File name convention: timestamp, underscore, snake_case description.
     *
     * @var string
     */
    private const string PATTERN = '/\A(\d{14})_(' . self::DESCRIPTION . ')\.php\z/';

    /**
     * Describe one migration file.
     *
     * @param string $path      Path the file was found at
     * @param string $version   14-digit timestamp at the start of the name
     * @param string $name      File name without the extension, which identifies the migration
     * @param string $className Class the file is expected to declare
     */
    private function __construct(
        public string $path,
        public string $version,
        public string $name,
        public string $className,
    ) {
    }

    /**
     * Whether a text can be the description in the name of a migration file.
     *
     * @param  string $text Text to look at
     * @return bool
     */
    public static function isDescription(string $text): bool
    {
        return preg_match('/\A' . self::DESCRIPTION . '\z/', $text) === 1;
    }

    /**
     * Read a migration file from its path.
     *
     * @param  string                   $path Path to the file; only the last segment is read
     * @return self
     * @throws UnexpectedValueException If the file name does not follow the convention
     */
    public static function fromPath(string $path): self
    {
        $fileName = basename($path);

        if (preg_match(self::PATTERN, $fileName, $matches) !== 1) {
            throw new UnexpectedValueException(
                'Migration file name must be a 14-digit timestamp, an underscore and a lowercase '
                . 'snake_case description ending in .php (e.g. 20260501000000_create_users_table.php), got: '
                . $fileName,
            );
        }

        return new self(
            $path,
            $matches[1],
            $matches[1] . '_' . $matches[2],
            Str::studly($matches[2]),
        );
    }
}
