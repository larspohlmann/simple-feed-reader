<?php

declare(strict_types=1);

namespace App\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** Fingerprints the code, so a release never reads a list page an older one cached; it reads no generated file. */
final readonly class ListCacheReleasePass implements CompilerPassInterface
{
    public const string PARAMETER = 'app.list_cache_release';

    private const array FIXED_FILES = ['config/services.yaml', 'vendor/composer/installed.php'];

    public function process(ContainerBuilder $container): void
    {
        $container->setParameter(self::PARAMETER, self::fingerprint($container->getParameter('kernel.project_dir')));
    }

    public static function fingerprint(string $projectDir): string
    {
        $hash = hash_init('xxh64');
        foreach (self::findSourceFiles($projectDir) as $file) {
            hash_update($hash, substr($file, \strlen($projectDir)));
            hash_update_file($hash, $file);
        }

        return hash_final($hash);
    }

    /**
     * @return list<string>
     */
    private static function findSourceFiles(string $projectDir): array
    {
        $files = array_map(static fn (string $path): string => $projectDir . '/' . $path, self::FIXED_FILES);
        $sources = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($projectDir . '/src', \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($sources as $source) {
            if ($source instanceof \SplFileInfo && $source->getExtension() === 'php') {
                $files[] = $source->getPathname();
            }
        }
        $files = array_values(array_filter($files, is_file(...)));
        sort($files);

        return $files;
    }
}
