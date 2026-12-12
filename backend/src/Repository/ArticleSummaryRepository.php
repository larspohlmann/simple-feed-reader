<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ArticleSummary;
use App\Entity\Entry;
use App\Entity\SharedLink;
use App\Entity\SummaryTarget;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ArticleSummary> */
final class ArticleSummaryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ArticleSummary::class);
    }

    public function findForEntry(User $user, Entry $entry): ?ArticleSummary
    {
        return $this->findOneBy(['user' => $user, 'entry' => $entry]);
    }

    public function findForLink(User $user, SharedLink $link): ?ArticleSummary
    {
        return $this->findOneBy(['user' => $user, 'sharedLink' => $link]);
    }

    /** The reference a target leaves unset is matched as IS NULL, so an entry's summary never answers for a link. */
    public function findForTarget(User $user, SummaryTarget $target): ?ArticleSummary
    {
        return $this->findOneBy(['user' => $user, 'entry' => $target->entry(), 'sharedLink' => $target->sharedLink()]);
    }
}
