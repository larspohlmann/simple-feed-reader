<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Reading;

use App\Entity\Entry;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Enum\UserChangeKind;
use App\Service\Library\Reading\EntryShares;
use App\Tests\DbTestCase;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\StoredUserSettings;

final class EntrySharesTest extends DbTestCase
{
    use MutesEntries;
    use ReadsListCacheServices;
    use SeedsUsers;

    public function testSharingAMutedEntryRecordsReaderWide(): void
    {
        [$user, $entry] = $this->seedMutedEntry('shares-muted@example.com');

        self::assertNotNull($this->shares()->record($user, $entry));

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testSharingWhileSharesAreNotRecordedRecordsNothing(): void
    {
        [$user, $entry] = $this->seedMutedEntry('shares-off@example.com');
        StoredUserSettings::sharing($this->entityManager, $user)->setRememberingShares(false);
        $this->entityManager->flush();

        self::assertNull($this->shares()->record($user, $entry));

        self::assertSame([], $this->collectRecordedKinds($user->requireId()));
    }

    public function testUnsharingAMutedEntryRecordsReaderWide(): void
    {
        [$user, $entry] = $this->seedMutedEntry('shares-remove@example.com');

        $this->shares()->remove($user, $entry);

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testSharingAnUnmutedEntryRecordsNothing(): void
    {
        $user = $this->user('shares-unmuted@example.com');

        $this->shares()->record($user, $this->persistEntry($this->persistFeed(), 'plain'));

        self::assertSame([], $this->collectRecordedKinds($user->requireId()));
    }

    /** @return array{User, Entry} */
    private function seedMutedEntry(string $email): array
    {
        $user = $this->user($email);
        $entry = $this->persistEntry($this->persistFeed(), 'muted');
        $this->muteEntry($user, $entry, $this->persistRule($user, RuleConditionKind::Words, 'muted'));

        return [$user, $entry];
    }

    private function shares(): EntryShares
    {
        $shares = self::getContainer()->get(EntryShares::class);
        self::assertInstanceOf(EntryShares::class, $shares);

        return $shares;
    }
}
