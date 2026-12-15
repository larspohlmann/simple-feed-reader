<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh;

use App\Repository\FeedRepository;
use App\Service\Foundation\Persistence\ManagerReopener;
use App\Service\Ingestion\Feed\FeedScheduler;
use Doctrine\ORM\EntityManagerInterface;

/** Backs off a feed whose outcome the database refused; left due, it would stop every later run at the same place. */
final readonly class UnstorableFeedPostponer
{
    private const string MESSAGE = 'The content of this feed could not be stored.';

    public function __construct(
        private ManagerReopener $managerReopener,
        private EntityManagerInterface $entityManager,
        private FeedRepository $feeds,
        private FeedScheduler $scheduler,
    ) {
    }

    /** @throws \DateMalformedStringException */
    public function postponeFeed(int $feedId): void
    {
        $this->managerReopener->ensureManagerOpen();
        // A manager that stayed open still holds the refused changes, which the flush below would write again.
        $this->entityManager->clear();
        $feed = $this->feeds->find($feedId);
        if (null === $feed) {
            return;
        }

        $this->scheduler->recordFailure($feed, self::MESSAGE);
        $this->entityManager->flush();
    }
}
