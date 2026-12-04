<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\LinkCard;
use App\Repository\LinkCardRepository;
use App\Repository\RowIds;
use App\Repository\ThreadChainRepository;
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
}
