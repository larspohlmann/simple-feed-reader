<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Content\ReaderAudit\Model\AuditFindingsModel;
use App\Service\Content\ReaderAudit\Model\CleanupMarkerModel;
use App\Service\Content\ReaderAudit\Pass\AuditReportHtml;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Ranks the sweep's JSONL files into the clickable report; separate, so re-scoring never re-fetches the pages. */
#[AsCommand(
    name: 'app:reader:audit:report',
    description: 'Rank the reader-audit findings and write the clickable HTML report',
)]
final readonly class ReaderAuditReportCommand
{
    private const int TERMINAL_ROWS = 20;
    private const string DEFAULT_IN = 'var/reader-audit/findings*.jsonl';
    private const string DEFAULT_OUT = 'var/reader-audit/report.html';

    public function __construct(private ClockInterface $clock)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Glob of the sweep JSONL files')]
        string $in = self::DEFAULT_IN,
        #[Option('HTML report to write')]
        string $out = self::DEFAULT_OUT,
        #[Option('Candidates to list in the report')]
        int $top = 300,
    ): int {
        $paths = glob($in) ?: [];
        if ($paths === []) {
            $io->error(\sprintf('No sweep files match %s — run app:reader:audit first.', $in));

            return Command::FAILURE;
        }

        $findings = AuditFindingsModel::fromJsonlFiles($paths);
        $report = new AuditReportHtml($top);
        file_put_contents($out, $report->render($findings, $this->clock->now()->format('Y-m-d H:i')));

        $this->printSummary($io, $findings);
        $io->success(\sprintf('%s — open it in a browser, every title links into the reader.', $out));

        return Command::SUCCESS;
    }

    private function printSummary(SymfonyStyle $io, AuditFindingsModel $findings): void
    {
        $io->section(\sprintf(
            '%d articles over %d feeds, %d flagged',
            $findings->audited(),
            $findings->feedCount(),
            \count($findings->ranked()),
        ));

        $bySuspect = $findings->tally(static fn (CleanupMarkerModel $marker): string => $marker->suspect);
        $byCode = $findings->tally(static fn (CleanupMarkerModel $marker): string => $marker->code);
        $io->table(['stage to look at', 'articles'], $this->toRows($bySuspect));
        $io->table(['marker', 'articles'], $this->toRows($byCode));

        $worst = [];
        foreach (\array_slice($findings->ranked(), 0, self::TERMINAL_ROWS) as $finding) {
            $worst[] = [
                $finding->score(),
                $finding->feedTitle,
                mb_substr($finding->title, 0, 50),
                $finding->readerLink,
            ];
        }
        $io->table(['score', 'feed', 'article', 'open in the reader'], $worst);
    }

    /**
     * @param array<string, int> $counts
     *
     * @return list<array{string, int}>
     */
    private function toRows(array $counts): array
    {
        $rows = [];
        foreach ($counts as $key => $count) {
            $rows[] = [$key, $count];
        }

        return $rows;
    }
}
