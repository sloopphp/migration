<?php

declare(strict_types=1);

namespace Sloop\Migration;

use Sloop\Database\Exception\DatabaseException;

/**
 * Thrown when the work has finished, and only turning autocommit back off has failed.
 *
 * @internal Lets the commands tell it from a migration that stopped. Catch DatabaseException instead.
 */
final class AutocommitException extends DatabaseException
{
}
