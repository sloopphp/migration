<?php

declare(strict_types=1);

namespace Sloop\Migration\Tests\Unit\Stub;

use Sloop\Database\Config\ValidatedConfig;
use Sloop\Database\Connection;
use Sloop\Database\Factory\ConnectionFactory;

/**
 * Hands out one connection and keeps the hosts it is asked for.
 */
final class SingleConnectionFactory implements ConnectionFactory
{
    /**
     * @var list<string>
     */
    public array $hosts = [];

    public function __construct(private readonly Connection $connection)
    {
    }

    public function make(ValidatedConfig $config, string $name, bool $persistent): Connection
    {
        $this->hosts[] = $config->host;

        return $this->connection;
    }
}
