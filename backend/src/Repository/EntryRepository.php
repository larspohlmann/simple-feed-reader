<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Service\Operations\Backup\RestoreEntries\RestoreEntriesInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Entry>
 */
final class EntryRepository extends ServiceEntityRepository implements RestoreEntriesInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Entry::class);
    }

    /**
     * @param list<string> $guidHashes
     *
     * @return list<string> the subset of hashes that already exist for this feed
     */
    public function existingGuidHashesForFeed(int $feedId, array $guidHashes): array
    {
        if ($guidHashes === []) {
            return [];
        }

        /** @var list<string> $existing */
        $existing = $this->createQueryBuilder('e')
            ->select('e.guid.hash')
            ->andWhere('e.feed = :feed')
            ->andWhere('e.guid.hash IN (:hashes)')
            ->setParameter('feed', $feedId)
            ->setParameter('hashes', $guidHashes)
            ->getQuery()
            ->getSingleColumnResult();

        return $existing;
    }

    /**
     * @param list<string> $urlHashes
     *
     * @return list<string> the subset of url hashes that already exist for this
     *                      feed — the stable-URL half of the ingest dedup, which
     *                      catches an article whose GUID changed between fetches
     */
    public function findExistingUrlHashes(Feed $feed, array $urlHashes): array
    {
        if ($urlHashes === []) {
            return [];
        }

        /** @var list<string> $existing */
        $existing = $this->createQueryBuilder('e')
            ->select('e.location.urlHash')
            ->andWhere('e.feed = :feed')
            ->andWhere('e.location.urlHash IN (:hashes)')
            ->setParameter('feed', $feed)
            ->setParameter('hashes', $urlHashes)
            ->getQuery()
            ->getSingleColumnResult();

        return $existing;
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<int> the subset of ids that still exist — a caller holding
     *                   ids from an earlier checkpoint uses this to drop the
     *                   ones pruned since
     */
    public function findExistingIds(array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        /** @var list<int> $existing */
        $existing = $this->createQueryBuilder('e')
            ->select('e.id')
            ->andWhere('e.id IN (:ids)')
            ->setParameter('ids', $entryIds)
            ->getQuery()
            ->getSingleColumnResult();

        return $existing;
    }

    /**
     * The whole table in ascending-id slices for app:search:reindex: an id keyset, never OFFSET, which re-scans every
     * earlier row per slice. Feed is fetch-joined so EntryIndexer::toIndexedEntries() costs no query per row.
     *
     * @return list<Entry>
     */
    public function entriesAfterId(int $lastId, int $limit): array
    {
        /** @var list<Entry> $entries */
        $entries = $this->createQueryBuilder('e')
            ->addSelect('f')
            ->join('e.feed', 'f')
            ->andWhere('e.id > :lastId')
            ->setParameter('lastId', $lastId)
            ->orderBy('e.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $entries;
    }

    /**
     * One feed's entries in ascending-id slices — the backup export's keyset
     * walk. No feed join: the caller already knows the feed.
     *
     * @return list<Entry>
     */
    public function findForFeedAfterId(int $feedId, int $afterId, int $limit): array
    {
        /** @var list<Entry> $entries */
        $entries = QuotedLinkJoin::onto($this->createQueryBuilder('e'), 'e')
            ->andWhere('e.feed = :feed')
            ->andWhere('e.id > :afterId')
            ->andWhere(ThreadRootDql::buildRootOnly('e'))
            ->setParameter('feed', $feedId)
            ->setParameter('afterId', $afterId)
            ->orderBy('e.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $entries;
    }

    /**
     * The feed's existing entries for the given guid hashes, indexed by hash —
     * lets a re-parse match items back to their persisted rows.
     *
     * @param list<string> $guidHashes
     *
     * @return array<string, Entry>
     */
    public function findByFeedIndexedByGuidHash(Feed $feed, array $guidHashes): array
    {
        if ($guidHashes === []) {
            return [];
        }

        /** @var list<Entry> $rows */
        $rows = $this->createQueryBuilder('e')
            ->leftJoin('e.canonicalItem', 'ci')->addSelect('ci')
            ->andWhere('e.feed = :feed')
            ->andWhere('e.guid.hash IN (:hashes)')
            ->setParameter('feed', $feed)
            ->setParameter('hashes', $guidHashes)
            ->getQuery()
            ->getResult();

        $byHash = [];
        foreach ($rows as $entry) {
            $byHash[$entry->getGuidHash()] = $entry;
        }

        return $byHash;
    }

    /**
     * The feed's guid hash => entry id map as scalars, the restore's pre-load snapshot. Hydrating entities would put
     * the feed's whole back catalogue in memory for a two-column lookup.
     *
     * @return array<string, int>
     */
    public function guidHashToIdMapForFeed(int $feedId): array
    {
        return $this->idsByHash($this->scalarGuidHashRows($feedId, null));
    }

    /**
     * The ids of the rows a restore batch just inserted, found by the hashes it wrote. Bounded by the batch, never by
     * the feed.
     *
     * @param list<string> $guidHashes
     *
     * @return array<string, int>
     */
    public function entryIdsByGuidHash(int $feedId, array $guidHashes): array
    {
        if ([] === $guidHashes) {
            return [];
        }

        return $this->idsByHash($this->scalarGuidHashRows($feedId, $guidHashes));
    }

    /**
     * @param list<string>|null $guidHashes null asks for the whole feed
     *
     * @return list<array{guidHash: string, id: int}>
     */
    private function scalarGuidHashRows(int $feedId, ?array $guidHashes): array
    {
        $builder = $this->createQueryBuilder('e')
            ->select('e.guid.hash AS guidHash', 'e.id AS id')
            ->andWhere('e.feed = :feed')
            ->setParameter('feed', $feedId);
        if (null !== $guidHashes) {
            $builder->andWhere('e.guid.hash IN (:hashes)')->setParameter('hashes', $guidHashes);
        }

        /** @var list<array{guidHash: string, id: int}> $rows */
        $rows = $builder->getQuery()->getResult();

        return $rows;
    }

    /**
     * @param list<array{guidHash: string, id: int}> $rows
     *
     * @return array<string, int>
     */
    private function idsByHash(array $rows): array
    {
        $idsByHash = [];
        foreach ($rows as $row) {
            $idsByHash[$row['guidHash']] = $row['id'];
        }

        return $idsByHash;
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<Entry>
     */
    public function findAllByIds(array $entryIds): array
    {
        if ([] === $entryIds) {
            return [];
        }
        /** @var list<Entry> $entries */
        $entries = $this->createQueryBuilder('e')
            ->andWhere('e.id IN (:ids)')->setParameter('ids', $entryIds)
            ->orderBy('e.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $entries;
    }
}
