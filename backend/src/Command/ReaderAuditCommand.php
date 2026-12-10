<?php

declare(strict_types=1);

namespace App\Command;

use App\Command\Input\ReaderAuditInput;
use App\Service\Content\ReaderAudit\AuditSampler;
use App\Service\Content\ReaderAudit\AuditUserResolver;
use App\Service\Content\ReaderAudit\Model\AuditSampleModel;
use App\Service\Content\ReaderAudit\Model\AuditShardModel;
use App\Service\Content\ReaderAudit\Model\ReaderLinkModel;
use App\Service\Content\ReaderAudit\Model\SampledEntryModel;
use App\Service\Content\ReaderAudit\Pass\AuditFindingsFile;
use App\Service\Content\ReaderAudit\ReaderAuditRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Writes one JSON line of suspicion markers per article in a stratified sample of a user's articles, for
 * app:reader:audit:report. Every shard draws the same sample from the seed, so `--shards=8 --shard=0..7` cover it
 * once. A survey, never a CI gate.
 */
#[AsCommand(
    name: 'app:reader:audit',
    description: 'Sweep subscribed articles through the reader pipeline and record bad-cleanup markers',
)]
final readonly class ReaderAuditCommand
{
    public function __construct(
        private AuditUserResolver $users,
        private AuditSampler $sampler,
        private ReaderAuditRunner $runner,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[MapInput] ReaderAuditInput $input): int
    {
        $userId = $this->users->resolve(ConsoleOption::parseText($input->user));
        $sample = $this->articlesToAudit($input, $userId);
        $shard = new AuditShardModel($input->shard, $input->shards);
        $shardEntries = $shard->pick($sample);

        $io->text(\sprintf(
            'user %d — %d articles sampled over %d feeds, %d in this shard',
            $userId,
            \count($sample),
            \count(array_unique(array_map(
                static fn (SampledEntryModel $sampledEntry): int => $sampledEntry->feedId,
                $sample,
            ))),
            \count($shardEntries),
        ));

        $file = AuditFindingsFile::create((string) ConsoleOption::parseText($input->out));
        $link = new ReaderLinkModel((string) ConsoleOption::parseText($input->baseUrl));

        $io->progressStart(\count($shardEntries));
        $flagged = 0;
        foreach ($this->runner->run($shardEntries, $link) as $finding) {
            $file->append($finding);
            $flagged += $finding->markers === [] ? 0 : 1;
            $io->progressAdvance();
        }
        $io->progressFinish();
        $file->close();

        $io->success(\sprintf('%d of %d audited articles carry at least one marker.', $flagged, \count($shardEntries)));

        return Command::SUCCESS;
    }

    /** @return list<SampledEntryModel> */
    private function articlesToAudit(ReaderAuditInput $input, int $userId): array
    {
        $named = ConsoleOption::parseText($input->entries);
        if ($named !== null) {
            return $this->sampler->pick(array_map(intval(...), explode(',', $named)), $userId);
        }

        return $this->sampler->sample(new AuditSampleModel(
            $userId,
            $input->limit,
            $input->perFeed,
            $input->seed,
            new \DateTimeImmutable(ConsoleOption::parseText($input->before) ?? 'now'),
        ));
    }
}
