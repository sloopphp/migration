<?php

declare(strict_types=1);

namespace Sloop\Migration\Command;

use Sloop\Console\CommandResult;
use Sloop\Support\Env;

/**
 * Keeps the commands that undo migrations from running by accident where the data matters.
 *
 * @internal Used by the commands. A Migrator that is called directly is not guarded.
 */
final readonly class UndoGuard
{
    /**
     * Values of APP_ENV under which migrations are undone without --force.
     *
     * @var list<string>
     */
    private const array DEVELOPMENT = ['development', 'dev', 'local', 'testing'];

    /**
     * Refuse to undo migrations unless this is a development environment or it is forced.
     *
     * Without APP_ENV it is refused too: production with a forgotten APP_ENV looks the same.
     *
     * @param  bool               $force Whether --force was given
     * @return CommandResult|null The refusal, or null if the command may go on
     */
    public static function refusal(bool $force): ?CommandResult
    {
        $environment = Env::get('APP_ENV');
        if ($force || \in_array($environment, self::DEVELOPMENT, true)) {
            return null;
        }

        return CommandResult::error(
            'Undoing migrations can delete data, and APP_ENV is ' . ($environment === null ? 'not set' : '"' . $environment . '"')
            . '. Add --force to do it anyway. It is not needed when APP_ENV is one of: ' . implode(', ', self::DEVELOPMENT) . '.',
            ['required_option' => 'force'],
        );
    }
}
