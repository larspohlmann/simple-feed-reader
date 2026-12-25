<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup;

use App\Entity\Label;
use App\Entity\User;
use App\Enum\LabelCollection;
use App\Repository\LabelRepository;
use App\Service\Operations\Backup\AccountRestorer;
use App\Service\Operations\Backup\EntryPartRestorer;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Tests\DbTestCase;
use App\Tests\Support\PersistsLabels;
use App\Tests\Support\ReloadsEntities;
use App\Tests\Support\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Standing rule: an additive field adds NOTHING to this corpus.
 * `oldest-supported/` is frozen forever the moment it is created; only
 * `current/` moves when the format changes.
 */
final class GoldenBackupRestoreTest extends DbTestCase
{
    use PersistsLabels;
    use ReloadsEntities;

    private const string CONFIRMATION = 'REPLACE';

    private function makeUser(string $email): User
    {
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertInstanceOf(UserPasswordHasherInterface::class, $hasher);

        return (new UserFactory($this->entityManager, $hasher))->create($email, locale: 'de');
    }

    private function restorer(): AccountRestorer
    {
        $restorer = self::getContainer()->get(AccountRestorer::class);
        self::assertInstanceOf(AccountRestorer::class, $restorer);

        return $restorer;
    }

    private function entryPartRestorer(): EntryPartRestorer
    {
        $restorer = self::getContainer()->get(EntryPartRestorer::class);
        self::assertInstanceOf(EntryPartRestorer::class, $restorer);

        return $restorer;
    }

    private function gzipOfFixture(string $directory, string $file): string
    {
        $path = __DIR__ . '/../../../Fixtures/backup/' . $directory . '/' . $file;
        $gzip = gzencode((string) file_get_contents($path));
        self::assertIsString($gzip);

        return $gzip;
    }

    /** @return iterable<string, array{string}> */
    public static function supportedCorpus(): iterable
    {
        yield 'the current contract' => ['current'];
        yield 'the oldest supported contract' => ['oldest-supported'];
    }

    #[DataProvider('supportedCorpus')]
    public function testRestoresACommittedBackupDirectory(string $directory): void
    {
        $user = $this->makeUser('golden-' . $directory . '@example.com');

        $started = $this->restorer()->start(
            $user,
            $this->gzipOfFixture($directory, '000-foundation.ndjson'),
            self::CONFIRMATION,
        );

        self::assertSame(1, $started->tags);
        self::assertSame(1, $started->subscriptions);

        $entriesResult = $this->entryPartRestorer()->load(
            $this->reload($user),
            $this->gzipOfFixture($directory, '001-entries.ndjson'),
        );

        self::assertSame(1, $entriesResult->entries);
        self::assertSame(1, $entriesResult->entryStates);
    }

    public function testTheCurrentContractRestoresTheLabelOrderOfTheFile(): void
    {
        $user = $this->makeUser('golden-label-order@example.com');

        $this->restorer()->start($user, $this->gzipOfFixture('current', '000-foundation.ndjson'), self::CONFIRMATION);
        $this->entryPartRestorer()->load(
            $this->reload($user),
            $this->gzipOfFixture('current', '001-entries.ndjson'),
        );

        self::assertSame(['Zeitung', 'Archiv', 'Später lesen'], $this->labelNames($user));
        self::assertSame(
            ['Archiv', 'Zeitung', 'Später lesen'],
            $this->labelNamesIn($user, LabelCollection::Favorites),
        );
        self::assertSame(['Zeitung', 'Archiv', 'Später lesen'], $this->labelNamesIn($user, LabelCollection::Kept));
    }

    public function testTheOldestContractListsTheLabelsTheAccountAlreadyHadAlphabetically(): void
    {
        $user = $this->makeUser('golden-label-alphabetical@example.com');
        $this->persistLabel($user, 'b', 0);
        $this->persistLabel($user, 'A', 1);

        $this->restorer()->start(
            $user,
            $this->gzipOfFixture('oldest-supported', '000-foundation.ndjson'),
            self::CONFIRMATION,
        );

        self::assertSame(['A', 'b', 'Später lesen'], $this->labelNames($user));
    }

    /** @return list<string> */
    private function labelNames(User $user): array
    {
        return $this->labelNamesIn($user, LabelCollection::Labeled);
    }

    /** @return list<string> */
    private function labelNamesIn(User $user, LabelCollection $collection): array
    {
        $labels = self::getContainer()->get(LabelRepository::class);
        self::assertInstanceOf(LabelRepository::class, $labels);
        $this->entityManager->clear();
        $stored = $labels->findForUser($user->requireId());
        usort($stored, static fn (Label $left, Label $right): int => $left->getPositions()->getPositionIn($collection)
            <=> $right->getPositions()->getPositionIn($collection));

        return array_map(static fn (Label $label): string => $label->getName(), $stored);
    }

    public function testAVersionTwoHeaderIsRejected(): void
    {
        $user = $this->makeUser('golden-rejected-version-2@example.com');
        $line = json_encode([
            'kind' => 'header',
            'schemaVersion' => 2,
            'createdAt' => '2026-08-20T11:03:57+00:00',
            'sourceUrl' => 'https://old.example',
            'sourceEmail' => 'old@example.com',
            'backupId' => 'golden-version-2',
            'part' => 0,
            'parts' => 1,
            'totals' => ['entries' => 0, 'entryStates' => 0],
        ], \JSON_THROW_ON_ERROR);
        $gzip = gzencode($line . "\n");
        self::assertIsString($gzip);

        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Unsupported schema version 2');

        $this->restorer()->start($user, $gzip, self::CONFIRMATION);
    }
}
