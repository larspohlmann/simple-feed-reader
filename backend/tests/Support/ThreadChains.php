<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Entry;
use App\Entity\LinkCard;
use App\Repository\EntryRepository;
use App\Repository\LinkCardRepository;
use App\Repository\RowIds;
use App\Repository\ThreadChainRepository;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Service\Library\Search\Index\SearchIndexWriter\SearchIndexWriterInterface;
use App\Service\Social\Social\ThreadParents;
use Doctrine\ORM\EntityManagerInterface;

final class ThreadChains
{
    private function __construct()
    {
    }

    public static function repository(EntityManagerInterface $entityManager): ThreadChainRepository
    {
        /** @var LinkCardRepository $linkCards */
        $linkCards = $entityManager->getRepository(LinkCard::class);

        return new ThreadChainRepository($entityManager, new RowIds($entityManager), $linkCards);
    }

    public static function parents(
        EntityManagerInterface $entityManager,
        SearchIndexWriterInterface $indexWriter,
    ): ThreadParents {
        /** @var EntryRepository $entries */
        $entries = $entityManager->getRepository(Entry::class);

        return new ThreadParents(
            self::repository($entityManager),
            new UrlNormalizer(),
            EntryIndexers::with($indexWriter),
            $entries,
        );
    }
}
