<?php

declare(strict_types=1);

// The tool of an application. The commands are given, because Composer lists what is
// installed in a project, and this package is not installed in itself.

use Sloop\Console\Console;
use Sloop\Foundation\Application;
use Sloop\Migration\Tests\Fixtures\Commands;

require __DIR__ . '/../../vendor/autoload.php';

$path = (string) getenv('SLOOP_TEST_APPLICATION');

exit(new Console(
    'jib',
    $path,
    static fn () => new Application($path)->container,
    Commands::REGISTERED,
)->run($argv ?? []));
