<?php

declare(strict_types=1);

namespace App\DependencyInjection;

final readonly class SourceFiles
{
    /** installed.json, not installed.php: that one records the deployed commit and would move every fingerprint per deploy. */
    public const array WIRING_FILES = ['config/services.yaml', 'vendor/composer/installed.json'];

    /**
     * @param list<string> $files absolute paths under $projectDir
     */
    public static function buildFingerprint(string $projectDir, array $files): string
    {
        sort($files);
        $hash = hash_init('xxh128');
        foreach ($files as $file) {
            hash_update($hash, substr($file, \strlen($projectDir)));
            hash_update_file($hash, $file);
        }

        return hash_final($hash);
    }
}
