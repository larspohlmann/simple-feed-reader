<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Pass;

use App\Repository\TrendingEntryAnalysisRepository;
use App\Service\Curation\Trending\Model\EntryAnalysisModel;
use App\Service\Curation\Trending\Model\StoredEntryAnalysisModel;
use App\Service\Curation\Trending\Model\WindowRowModel;
use App\Service\Curation\Trending\Support\EntryAnalysisInput;
use Doctrine\DBAL\Exception as DatabaseException;
use Psr\Log\LoggerInterface;

/** One collect's analyses: a stored one is reused while its input is unchanged, any other is made and saved. */
final class StoredAnalyses
{
    private const int SAVE_EVERY = 120;

    /** @var array<int, StoredEntryAnalysisModel> by entry id */
    private array $queued = [];

    public function __construct(
        private readonly HeadlineAnalyser $analyser,
        private readonly SharedArticles $articles,
        private readonly TrendingEntryAnalysisRepository $store,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function resolve(WindowRowModel $row): EntryAnalysisModel
    {
        $inputHash = EntryAnalysisInput::buildHash($row->entry);

        return self::findReusable($row->storedAnalysis, $inputHash) ?? $this->analyse($row, $inputHash);
    }

    /** The store is only a cache: a save that fails costs the next build an analysis, never this build. */
    public function saveQueued(): void
    {
        ksort($this->queued);
        try {
            $this->store->saveAll($this->queued);
        } catch (DatabaseException $exception) {
            $this->logger->warning(
                'Trending analyses not saved: the next build analyses them again.',
                ['entries' => \count($this->queued), 'exception' => $exception],
            );
        }
        $this->queued = [];
    }

    private static function findReusable(?StoredEntryAnalysisModel $stored, string $inputHash): ?EntryAnalysisModel
    {
        if ($stored === null || $stored->inputHash !== $inputHash) {
            return null;
        }
        try {
            return EntryAnalysisModel::fromStoredPayload($stored->payload, $stored->analysedAt);
        } catch (\UnexpectedValueException) {
            return null;
        }
    }

    private function analyse(WindowRowModel $row, string $inputHash): EntryAnalysisModel
    {
        $analysis = $this->analyser->analyse($row->entry, $this->articles->buildArticle($row->entry));
        $this->queued[$row->entry->id] = new StoredEntryAnalysisModel(
            $inputHash,
            $analysis->toStoredPayload(),
            $analysis->analysedAt,
        );
        if (\count($this->queued) >= self::SAVE_EVERY) {
            $this->saveQueued();
        }

        return $analysis;
    }
}
