<?php

declare(strict_types=1);

namespace App\DependencyInjection;

/**
 * The files whose change can change what the reader endpoint returns: the Reader module, every service module it
 * reaches through imports, the other classes those import directly, the response mapper, the wiring and the
 * installed packages. Over-inclusion only costs a cache refill; a missing source serves stale articles (#1561).
 */
final readonly class ReaderOutputSources
{
    private const string ROOT_MODULE = 'Content\Reader';

    private const string RESPONSE_MAPPER = 'src/Http/ReaderJson.php';

    private const array FIXED_FILES = [self::RESPONSE_MAPPER, ...SourceFiles::WIRING_FILES];

    /**
     * @param list<string> $moduleDirectories
     * @param list<string> $files
     * @param list<string> $moduleFiles
     */
    private function __construct(
        private string $projectDir,
        public array $moduleDirectories,
        public array $files,
        private array $moduleFiles,
    ) {
    }

    public static function under(string $projectDir): self
    {
        $closure = new ImportClosure($projectDir . '/src');
        $closure->followFile($projectDir . '/' . self::RESPONSE_MAPPER);
        $closure->followModule(self::ROOT_MODULE);

        $fixedFiles = array_map(static fn (string $path): string => $projectDir . '/' . $path, self::FIXED_FILES);

        return new self(
            $projectDir,
            $closure->moduleDirectories(),
            [...$fixedFiles, ...$closure->importedFiles()],
            $closure->moduleFiles(),
        );
    }

    public function fingerprint(): string
    {
        return SourceFiles::buildFingerprint($this->projectDir, [...$this->files, ...$this->moduleFiles]);
    }
}
