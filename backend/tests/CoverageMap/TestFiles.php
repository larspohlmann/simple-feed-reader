<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

/** The PSR-4 mapping of `App\Tests\` to `tests/`, in both directions. */
final readonly class TestFiles
{
    public static function toPath(string $testClass): string
    {
        return 'tests/' . str_replace('\\', '/', substr($testClass, strlen('App\\Tests\\'))) . '.php';
    }

    public static function toClass(string $testFile): string
    {
        return 'App\\Tests\\' . str_replace('/', '\\', substr($testFile, strlen('tests/'), -strlen('.php')));
    }
}
