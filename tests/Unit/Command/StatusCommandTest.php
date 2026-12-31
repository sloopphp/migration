<?php

declare(strict_types=1);

namespace Sloop\Migration\Tests\Unit\Command;

use Sloop\Migration\Command\StatusCommand;

final class StatusCommandTest extends CommandTestCase
{
    private string $timezone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);

        parent::tearDown();
    }

    public function testShowsEachMigration(): void
    {
        $this->application->writeMigration('20260501000000_cs_gone', 'CsGone');
        $this->application->writeMigration('20260502000000_cs_applied', 'CsApplied');
        $this->migrators->create($this->project)->run();
        $this->connection->statement('UPDATE migrations SET applied_time = \'2026-12-31 14:17:01\'');
        unlink($this->application->path . '/database/migrations/20260501000000_cs_gone.php');
        $this->application->writeMigration('20260503000000_cs_pending', 'CsPending');

        $result = new StatusCommand($this->migrators)->run($this->out, $this->project);

        $this->assertNull($result->message);
        $this->assertSame(
            ['migrations' => [
                ['name' => '20260501000000_cs_gone', 'batch' => 1, 'applied_time' => '2026-12-31T14:17:01+09:00', 'has_file' => false],
                ['name' => '20260502000000_cs_applied', 'batch' => 1, 'applied_time' => '2026-12-31T14:17:01+09:00', 'has_file' => true],
                ['name' => '20260503000000_cs_pending', 'batch' => null, 'applied_time' => null, 'has_file' => true],
            ]],
            $result->data,
        );
        $this->assertSame(
            "Migration                  Batch  Applied                    File\n"
            . "20260501000000_cs_gone     1      2026-12-31T14:17:01+09:00  missing\n"
            . "20260502000000_cs_applied  1      2026-12-31T14:17:01+09:00\n"
            . "20260503000000_cs_pending         not applied\n",
            $this->written(),
        );
    }

    public function testSaysWhenThereAreNone(): void
    {
        $this->application->write('database/migrations/.gitkeep', '');

        $result = new StatusCommand($this->migrators)->run($this->out, $this->project);

        $this->assertSame(['migrations' => []], $result->data);
        $this->assertSame("There are no migrations.\n", $this->written());
    }
}
