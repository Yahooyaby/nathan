<?php

declare(strict_types=1);

require_once __DIR__ . '/Support/Assertions.php';
require_once __DIR__ . '/Support/XlsxFixture.php';

$requiredExtensions = ['dom', 'mbstring', 'zip', 'curl'];

foreach ($requiredExtensions as $extension) {
    if (!extension_loaded($extension)) {
        fwrite(STDERR, "Missing required PHP extension: {$extension}\n");
        exit(2);
    }
}

$tests = [];

function test(string $name, callable $callback): void
{
    global $tests;
    $tests[] = [$name, $callback];
}

foreach (glob(__DIR__ . '/Unit/*Test.php') ?: [] as $file) {
    require $file;
}

$failed = 0;
$started = microtime(true);

foreach ($tests as [$name, $callback]) {
    try {
        $callback();
        echo "[PASS] {$name}\n";
    } catch (Throwable $exception) {
        $failed++;
        echo "[FAIL] {$name}\n";
        echo '       ' . get_class($exception) . ': ' . $exception->getMessage() . "\n";
        echo '       ' . $exception->getFile() . ':' . $exception->getLine() . "\n";
    }
}

$duration = number_format(microtime(true) - $started, 3);
$passed = count($tests) - $failed;
echo "\n{$passed}/" . count($tests) . " tests passed in {$duration}s\n";

exit($failed === 0 ? 0 : 1);
