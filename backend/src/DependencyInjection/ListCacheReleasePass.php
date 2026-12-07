<?php

declare(strict_types=1);

namespace App\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** Fingerprints the code, so a release never reads a list page an older one cached; it reads no generated file. */
final readonly class ListCacheReleasePass implements CompilerPassInterface
{
    public const string PARAMETER = 'app.list_cache_release';

    public function process(ContainerBuilder $container): void
    {
        $container->setParameter(
            self::PARAMETER,
            self::buildFingerprint($container->getParameter('kernel.project_dir')),
        );
    }

    public static function buildFingerprint(string $projectDir): string
    {
        return SourceFiles::buildFingerprint($projectDir, self::collectSourceFiles($projectDir));
    }

    /**
     * @return list<string>
     */
    private static function collectSourceFiles(string $projectDir): array
    {
        $files = array_map(static fn (string $path): string => $projectDir . '/' . $path, SourceFiles::WIRING_FILES);
        $sources = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($projectDir . '/src', \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($sources as $source) {
            if ($source instanceof \SplFileInfo && $source->getExtension() === 'php') {
                $files[] = $source->getPathname();
            }
        }

        return array_values(array_filter($files, is_file(...)));
    }
}
