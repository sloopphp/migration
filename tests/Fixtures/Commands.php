<?php

declare(strict_types=1);

namespace Sloop\Migration\Tests\Fixtures;

use Sloop\Migration\Command\MakeMigrationCommand;
use Sloop\Migration\Command\MigrateCommand;
use Sloop\Migration\Command\ResetCommand;
use Sloop\Migration\Command\RollbackCommand;
use Sloop\Migration\Command\StatusCommand;

/**
 * The same as extra.sloop.jib of composer.json, which RegistrationTest compares.
 */
final class Commands
{
    public const array REGISTERED = [
        'make:migration'   => MakeMigrationCommand::class,
        'migrate'          => MigrateCommand::class,
        'migrate:reset'    => ResetCommand::class,
        'migrate:rollback' => RollbackCommand::class,
        'migrate:status'   => StatusCommand::class,
    ];
}
