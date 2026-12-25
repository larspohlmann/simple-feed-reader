<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

/** The src and test files a branch changed, uncommitted edits included, as Infection's own git diff sees them. */
final readonly class BranchChanges
{
    /**
     * @param list<string> $sources        added and modified src files
     * @param list<string> $deletedSources deleted ones, a moved file's old path among them
     * @param list<string> $tests          added and modified test files
     */
    public function __construct(
        public array $sources,
        public array $deletedSources,
        public array $tests,
        public string $branch = 'detached',
    ) {
    }

    public static function fromGit(string $diffBase): self
    {
        $mergeBase = self::runGit('merge-base', $diffBase, 'HEAD')[0] ?? '';

        return new self(
            self::listFiles('AM', $mergeBase, 'src/*.php'),
            self::listFiles('D', $mergeBase, 'src/*.php'),
            self::listFiles('AM', $mergeBase, 'tests/*Test.php', ':!tests/E2e', ':!tests/Performance/Scenario'),
            self::runGit('branch', '--show-current')[0] ?? 'detached',
        );
    }

    /** @return list<string> */
    public static function listBranchesOnOrigin(): array
    {
        return self::runGit('branch', '--remotes', '--format=%(refname:lstrip=3)');
    }

    /** @return list<string> */
    private static function listFiles(string $diffFilter, string $mergeBase, string ...$paths): array
    {
        $filter = '--diff-filter=' . $diffFilter;

        return self::runGit('diff', '--no-renames', '--name-only', '--relative', $filter, $mergeBase, '--', ...$paths);
    }

    /** @return list<string> */
    private static function runGit(string ...$arguments): array
    {
        exec('git ' . implode(' ', array_map(escapeshellarg(...), $arguments)), $output, $exitCode);
        if ($exitCode !== 0) {
            throw new \RuntimeException('git ' . $arguments[0] . ' failed; is the diff base fetched?');
        }

        return $output;
    }
}
