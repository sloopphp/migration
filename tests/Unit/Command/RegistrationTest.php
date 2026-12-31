<?php

declare(strict_types=1);

namespace Sloop\Migration\Tests\Unit\Command;

use PHPUnit\Framework\TestCase;
use Sloop\Migration\Tests\Fixtures\Commands;

final class RegistrationTest extends TestCase
{
    public function testComposerRegistersTheCommandsThatTheTestsRun(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../../../composer.json'), true, flags: \JSON_THROW_ON_ERROR);

        $this->assertIsArray($composer);
        $this->assertSame(['sloop' => ['jib' => Commands::REGISTERED]], $composer['extra']);
    }
}
