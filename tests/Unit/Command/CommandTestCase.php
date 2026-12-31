<?php

declare(strict_types=1);

namespace Sloop\Migration\Tests\Unit\Command;

use PDO;
use PHPUnit\Framework\TestCase;
use Sloop\Console\Project;
use Sloop\Database\Connection;
use Sloop\Database\ConnectionManager;
use Sloop\Database\Replica\InMemoryDeadReplicaCache;
use Sloop\Database\Replica\RandomReplicaSelector;
use Sloop\Database\Replica\ReplicaSelectorRegistry;
use Sloop\Migration\Command\MigratorFactory;
use Sloop\Migration\Tests\Support\ApplicationDirectory;
use Sloop\Migration\Tests\Unit\Stub\MigrationSqlite;
use Sloop\Migration\Tests\Unit\Stub\OpenStream;
use Sloop\Migration\Tests\Unit\Stub\SingleConnectionFactory;
use Sloop\Terminal\Output;

abstract class CommandTestCase extends TestCase
{
    protected ApplicationDirectory $application;

    protected Project $project;

    protected MigrationSqlite $server;

    protected Connection $connection;

    protected SingleConnectionFactory $connections;

    protected MigratorFactory $migrators;

    protected Output $out;

    /**
     * @var resource
     */
    private mixed $stream;

    protected function setUp(): void
    {
        $this->application = new ApplicationDirectory();
        $this->project     = new Project($this->application->path);
        $this->server      = new MigrationSqlite('sqlite::memory:', null, null, [
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->connection  = new Connection($this->server, 'command_test');
        $this->connections = new SingleConnectionFactory($this->connection);
        $this->migrators   = new MigratorFactory(new ConnectionManager(
            'main',
            ['main' => ['driver' => 'mysql', 'host' => 'primary', 'read' => [['host' => 'replica']], 'database' => 'app', 'username' => 'app', 'password' => 'secret']],
            $this->connections,
            new ReplicaSelectorRegistry(['random' => new RandomReplicaSelector()]),
            new InMemoryDeadReplicaCache(),
        ));

        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $this->stream = $stream;
        OpenStream::remember($stream);
        $this->out = new Output($stream, false);
    }

    protected function tearDown(): void
    {
        $this->application->remove();
    }

    protected function written(): string
    {
        return (string) stream_get_contents($this->stream, offset: 0);
    }

    /**
     * @return list<array<mixed>>
     */
    protected function history(string $table = 'migrations'): array
    {
        return $this->connection->query('SELECT name, batch FROM ' . $table . ' ORDER BY id')->asArray();
    }
}
