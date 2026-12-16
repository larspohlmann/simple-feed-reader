<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\OpenedPage;
use App\Entity\User;
use App\Repository\OpenedPageRepository;
use Doctrine\ORM\EntityManagerInterface;

final class OpenedPages
{
    private function __construct()
    {
    }

    public static function repository(EntityManagerInterface $entityManager): OpenedPageRepository
    {
        /** @var OpenedPageRepository $openedPages */
        $openedPages = $entityManager->getRepository(OpenedPage::class);

        return $openedPages;
    }

    public static function store(
        EntityManagerInterface $entityManager,
        User $user,
        string $url,
        \DateTimeImmutable $openedAt,
    ): OpenedPage {
        $page = new OpenedPage($user, $url, 'Title', null, $openedAt);
        $entityManager->persist($page);
        $entityManager->flush();

        return $page;
    }
}
