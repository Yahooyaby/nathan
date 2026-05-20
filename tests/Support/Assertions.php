<?php

declare(strict_types=1);

function assert_true(bool $condition, string $message = 'Expected condition to be true.'): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assert_false(bool $condition, string $message = 'Expected condition to be false.'): void
{
    if ($condition) {
        throw new RuntimeException($message);
    }
}

function assert_same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        $details = 'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . '.';
        throw new RuntimeException($message === '' ? $details : "{$message} {$details}");
    }
}

function assert_contains(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        $details = "Expected string to contain {$needle}.";
        throw new RuntimeException($message === '' ? $details : "{$message} {$details}");
    }
}

function assert_file_exists_at(string $path): void
{
    if (!is_file($path)) {
        throw new RuntimeException("Expected file to exist: {$path}");
    }
}

function assert_throws(callable $callback, string $class, ?string $messageContains = null): Throwable
{
    try {
        $callback();
    } catch (Throwable $exception) {
        if (!$exception instanceof $class) {
            throw new RuntimeException(
                'Expected exception ' . $class . ', got ' . get_class($exception) . '.'
            );
        }

        if ($messageContains !== null && !str_contains($exception->getMessage(), $messageContains)) {
            throw new RuntimeException(
                'Expected exception message to contain ' . $messageContains . ', got ' . $exception->getMessage()
            );
        }

        return $exception;
    }

    throw new RuntimeException('Expected exception ' . $class . ' was not thrown.');
}

function test_temp_dir(): string
{
    $path = sys_get_temp_dir() . '/nathan-tests-' . bin2hex(random_bytes(6));

    if (!mkdir($path, 0775, true) && !is_dir($path)) {
        throw new RuntimeException("Cannot create temp directory: {$path}");
    }

    return $path;
}

function remove_tree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        $item->isDir() ? rmdir((string) $item) : unlink((string) $item);
    }

    rmdir($path);
}
