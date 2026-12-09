<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\BulkInsert;
use App\Entity\UserChange;
use App\Enum\UserChangeKind;
use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Foundation\UserChanges\Model\UserChangeModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<UserChange>
 */
final class UserChangeRepository extends ServiceEntityRepository
{
    private const int INSERT_CHUNK_SIZE = 500;
    private const string STAMP_FORMAT = 'Y-m-d H:i:s';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserChange::class);
    }

    /** @param list<RecordedEntryStateModel> $states */
    public function insertEntryStates(int $userId, array $states, \DateTimeImmutable $createdAt): void
    {
        $stamp = $createdAt->format(self::STAMP_FORMAT);

        $this->insertRows(array_map(
            static fn (RecordedEntryStateModel $state): array => [
                $userId,
                UserChangeKind::EntryState->value,
                $state->entryId,
                json_encode($state->toPayload(), \JSON_THROW_ON_ERROR),
                $stamp,
            ],
            $states,
        ));
    }

    public function insertUnclassified(int $userId, \DateTimeImmutable $createdAt): void
    {
        $this->insertRows([[
            $userId,
            UserChangeKind::Unclassified->value,
            null,
            null,
            $createdAt->format(self::STAMP_FORMAT),
        ]]);
    }

    public function findLatestId(int $userId): int
    {
        $latestId = $this->connection()->fetchOne(
            'SELECT id FROM user_change WHERE user_id = ? ORDER BY id DESC LIMIT 1',
            [$userId],
        );

        return \is_numeric($latestId) ? (int) $latestId : 0;
    }

    /** @return list<UserChangeModel> ordered by id */
    public function findSince(int $userId, int $afterId): array
    {
        /** @var list<array{id: int|string, kind: string, subject_id: int|string|null, payload: string|null}> $rows */
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT id, kind, subject_id, payload FROM user_change WHERE user_id = ? AND id > ? ORDER BY id',
            [$userId, $afterId],
        );

        return array_map($this->buildChange(...), $rows);
    }

    /** @return int the rows deleted */
    public function deleteOlderThan(\DateTimeImmutable $cutoff): int
    {
        $stamp = $cutoff->format(self::STAMP_FORMAT);
        $connection = $this->connection();
        $firstKeptId = $connection->fetchOne(
            'SELECT id FROM user_change WHERE created_at >= ? ORDER BY id LIMIT 1',
            [$stamp],
        );
        if (!\is_numeric($firstKeptId)) {
            return (int) $connection->executeStatement('DELETE FROM user_change WHERE created_at < ?', [$stamp]);
        }

        return (int) $connection->executeStatement('DELETE FROM user_change WHERE id < ?', [(int) $firstKeptId]);
    }

    /** @param list<list<int|string|null>> $rows */
    private function insertRows(array $rows): void
    {
        BulkInsert::into(
            'INSERT INTO user_change (user_id, kind, subject_id, payload, created_at)',
            self::INSERT_CHUNK_SIZE,
        )->rows($this->connection(), $rows);
    }

    /** @param array{id: int|string, kind: string, subject_id: int|string|null, payload: string|null} $row */
    private function buildChange(array $row): UserChangeModel
    {
        $kind = UserChangeKind::from($row['kind']);
        $payload = $row['payload'] !== null ? json_decode($row['payload'], true, 512, \JSON_THROW_ON_ERROR) : null;
        $entryState = $kind === UserChangeKind::EntryState && \is_array($payload)
            ? RecordedEntryStateModel::fromPayload((int) $row['subject_id'], $payload)
            : null;

        return new UserChangeModel((int) $row['id'], $kind, $entryState);
    }

    private function connection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }
}
