<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\OpenedPage;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<OpenedPage> */
final class OpenedPageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OpenedPage::class);
    }

    public function findForUser(User $user, string $url): ?OpenedPage
    {
        return $this->findOneBy(['user' => $user, 'urlHash' => OpenedPage::hashUrl($url)]);
    }

    public function hasForUser(User $user, string $url): bool
    {
        return $this->count(['user' => $user, 'urlHash' => OpenedPage::hashUrl($url)]) > 0;
    }

    /** One statement inserts or updates, so two opens at once never raise a unique violation. */
    public function upsert(OpenedPage $page): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement(
            'INSERT INTO opened_page (user_id, url, url_hash, title, language, opened_at) VALUES (?, ?, ?, ?, ?, ?) '
            . DatabasePlatform::buildUpsertClause(
                $connection,
                ['user_id', 'url_hash'],
                ['title', 'language', 'opened_at'],
            ),
            [
                $page->getUser()->requireId(),
                $page->getUrl(),
                $page->getUrlHash(),
                $page->getTitle(),
                $page->getLanguage()?->value,
                $page->getOpenedAt()->format('Y-m-d H:i:s'),
            ],
        );
    }

    /** The pages' summaries go with them through opened_page_id's ON DELETE CASCADE. */
    public function deleteOpenedBefore(\DateTimeImmutable $cutoff): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM opened_page WHERE opened_at < ?',
            [$cutoff->format('Y-m-d H:i:s')],
        );
    }
}
