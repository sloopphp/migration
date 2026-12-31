<?php

declare(strict_types=1);

namespace Sloop\Migration\Tests\Unit\Command;

use PHPUnit\Framework\TestCase;
use Sloop\Migration\Command\PrintedText;
use Sloop\Terminal\Output;

final class PrintedTextTest extends TestCase
{
    public function testWritesALineAsSoonAsItEnds(): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);

        $written = new PrintedText(new Output($stream, false))->during(static function () use ($stream): array {
            $written = [];
            foreach (['1 of', " 2\n2 of", " 2\n"] as $text) {
                echo $text;
                $written[] = stream_get_contents($stream, offset: 0);
            }

            return $written;
        });

        $this->assertSame(['', "1 of 2\n", "1 of 2\n2 of 2\n"], $written);
    }
}
