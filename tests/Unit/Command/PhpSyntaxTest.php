<?php

declare(strict_types=1);

namespace Sloop\Migration\Tests\Unit\Command;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sloop\Migration\Command\PhpSyntax;
use Sloop\Migration\Tests\Support\ThrowsAssertions;

final class PhpSyntaxTest extends TestCase
{
    use ThrowsAssertions;

    public function testSaysNothingAboutASourceThatPhpAccepts(): void
    {
        $this->assertNull(new PhpSyntax(\PHP_BINARY)->error('<?php final class Fine {}'));
    }

    public function testDoesNotRunTheSource(): void
    {
        $this->assertNull(new PhpSyntax(\PHP_BINARY)->error('<?php exit(1);'));
    }

    public function testGivesTheFirstLineOfWhatPhpSays(): void
    {
        $error = new PhpSyntax(\PHP_BINARY)->error("<?php\nfinal class List {}");

        $this->assertNotNull($error);
        $this->assertMatchesRegularExpression('/\A[A-Z][a-z ]+ error: [^\r\n]+ on line 2\z/', $error);
    }

    public function testSaysWhichPhpCouldNotBeStarted(): void
    {
        $missing = __DIR__ . '/missing-php';
        set_error_handler(static fn (): bool => true);

        try {
            $thrown = $this->assertThrows(RuntimeException::class, static fn () => new PhpSyntax($missing)->error('<?php'));
        } finally {
            restore_error_handler();
        }

        $this->assertSame('PHP could not be started to check the source: ' . $missing, $thrown->getMessage());
    }
}
