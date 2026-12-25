<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Entity\Entry;
use App\Entity\EpubExport;
use App\Entity\EpubExportArticle;
use App\Entity\User;
use App\Enum\EpubExportStatus;
use App\Repository\EntryQuery;
use App\Repository\EpubExportArticleRepository;
use App\Repository\EpubExportRepository;
use App\Repository\EpubSelectionRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\EpubExport\Exception\EmptyEpubExportException;
use App\Service\Library\EpubExport\Exception\EpubExportNotFailedException;
use App\Service\Library\EpubExport\Exception\TooManyWaitingEpubExportsException;
use App\Service\Library\EpubExport\Model\EpubExportLimitsModel;
use App\Service\Library\SavedListExport\Model\SavedListFilenameModel;
use App\Service\Library\SavedListExport\Model\SavedListScopeModel;
use Doctrine\ORM\EntityManagerInterface;

final readonly class EpubExportQueue
{
    public const int MAX_EXPORTS_PER_USER = 25;

    public function __construct(
        private EpubExportRepository $exports,
        private EpubExportArticleRepository $articles,
        private EpubSelectionRepository $selection,
        private EpubExportName $names,
        private EpubExportFiles $files,
        private NaiveUtcClock $clock,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function queue(User $user, SavedListScopeModel $scope, EpubExportLimitsModel $limits): EpubExport
    {
        $userId = $user->requireId();
        $this->ensureRoomForAnotherWaiting($userId);
        $now = $this->clock->now();
        $entryIds = $this->selection->findNewestIds(
            $this->buildQuery($userId, $scope),
            $limits->findOldestDate($now),
            $limits->maxArticles,
        );
        if ($entryIds === []) {
            throw new EmptyEpubExportException();
        }

        $export = new EpubExport(
            $user,
            $this->names->buildName($scope, $user->getLocale()),
            (new SavedListFilenameModel($scope, $now))->withExtension('.epub'),
            \count($entryIds),
            $now,
        );
        $this->store($export, $entryIds);
        $this->removeSurplus($userId);

        return $export;
    }

    public function retry(EpubExport $export): void
    {
        if ($export->getStatus() !== EpubExportStatus::Failed) {
            throw new EpubExportNotFailedException();
        }
        foreach ($this->articles->findAllForExport($export) as $article) {
            $article->resetStarts();
        }
        $export->requeue();
        $this->entityManager->flush();
    }

    public function delete(EpubExport $export): void
    {
        $userId = $export->getUser()->requireId();
        $exportId = $export->requireId();
        $this->entityManager->remove($export);
        $this->entityManager->flush();
        $this->files->removeExport($userId, $exportId);
    }

    private function ensureRoomForAnotherWaiting(int $userId): void
    {
        if ($this->exports->countUnfinishedForUser($userId) >= self::MAX_EXPORTS_PER_USER) {
            throw new TooManyWaitingEpubExportsException();
        }
    }

    private function buildQuery(int $userId, SavedListScopeModel $scope): EntryQuery
    {
        $query = new EntryQuery(userId: $userId, view: $scope->view);

        return $scope->labelScope === null ? $query : $query->withLabelScope($scope->labelScope);
    }

    /** @param list<int> $entryIds */
    private function store(EpubExport $export, array $entryIds): void
    {
        $this->entityManager->persist($export);
        foreach ($entryIds as $position => $entryId) {
            $entry = $this->entityManager->getReference(Entry::class, $entryId)
                ?? throw new \LogicException('An entry just selected for an export has no reference.');
            $this->entityManager->persist(new EpubExportArticle($export, $entry, $position));
        }
        $this->entityManager->flush();
    }

    private function removeSurplus(int $userId): void
    {
        foreach ($this->exports->findSurplusForUser($userId, self::MAX_EXPORTS_PER_USER) as $export) {
            $this->delete($export);
        }
    }
}
