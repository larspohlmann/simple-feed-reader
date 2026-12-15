<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Search;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\SavedSearch;
use App\Entity\Subscription;
use App\Entity\User;
use App\Service\Library\Search\Model\SavedSearchDefinitionModel;
use App\Service\Library\Search\SavedSearchEditor;
use App\Tests\DbTestCase;
use App\Tests\Support\ReloadsEntities;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\TranscriptSearchFixtures;

final class SavedSearchEditorTest extends DbTestCase
{
    use ReloadsEntities;
    use SeedsUsers;

    public function testSavingANewTermCreatesItWithItsSlug(): void
    {
        $user = $this->user('search-saver@example.com');

        $outcome = $this->editor()->save($user, new SavedSearchDefinitionModel('climate change'));

        self::assertTrue($outcome->isNew);
        $id = $outcome->savedSearch->requireId();
        self::assertSame($id . '-climate-change', $this->reload($outcome->savedSearch)->getSlug());
    }

    public function testSavingAnAlreadySavedTermReturnsTheExistingRow(): void
    {
        $user = $this->user('search-resaver@example.com');
        $first = $this->editor()->save($user, new SavedSearchDefinitionModel('punk', true));

        $again = $this->editor()->save($user, new SavedSearchDefinitionModel('punk', true));

        self::assertFalse($again->isNew);
        self::assertSame($first->savedSearch->requireId(), $again->savedSearch->requireId());
    }

    public function testChangeDigestInclusionPersists(): void
    {
        $savedSearch = $this->editor()
            ->save($this->user('search-digest@example.com'), new SavedSearchDefinitionModel('opera'))
            ->savedSearch;
        $wanted = !$savedSearch->isIncludeInDigest();

        $this->editor()->changeDigestInclusion($savedSearch, $wanted);

        self::assertSame($wanted, $this->reload($savedSearch)->isIncludeInDigest());
    }

    public function testDeleteRemovesTheRow(): void
    {
        $savedSearch = $this->editor()
            ->save($this->user('search-deleter@example.com'), new SavedSearchDefinitionModel('jazz'))
            ->savedSearch;
        $id = $savedSearch->requireId();

        $this->editor()->delete($savedSearch);

        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(SavedSearch::class, $id));
    }

    public function testANewSavedSearchHoldsAMatchTooYoungForTheSweep(): void
    {
        $user = $this->user('search-filler@example.com');
        $entry = $this->entryArrivedNow($this->subscribedFeed($user), 'Opera tonight');

        $savedSearch = $this->editor()->save($user, new SavedSearchDefinitionModel('opera'))->savedSearch;

        self::assertSame([$entry->requireId()], $this->memberEntryIds($savedSearch));
    }

    public function testSavingAnExistingTermDoesNotFillAgain(): void
    {
        $user = $this->user('search-refiller@example.com');
        $feed = $this->subscribedFeed($user);
        $this->editor()->save($user, new SavedSearchDefinitionModel('opera'));
        $this->entryArrivedNow($feed, 'Opera tonight');

        $savedSearch = $this->editor()->save($user, new SavedSearchDefinitionModel('opera'))->savedSearch;

        self::assertSame([], $this->memberEntryIds($savedSearch));
    }

    private function subscribedFeed(User $user): Feed
    {
        $feed = new Feed('https://example.com/opera.xml');
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')));
        $this->entityManager->flush();

        return $feed;
    }

    private function entryArrivedNow(Feed $feed, string $title): Entry
    {
        $now = new \DateTimeImmutable();
        $entry = new Entry($feed, 'young', 'https://example.com/young', $title, $now, $now);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    /** @return list<int> */
    private function memberEntryIds(SavedSearch $savedSearch): array
    {
        return new TranscriptSearchFixtures($this->entityManager)->memberEntryIds($savedSearch);
    }

    private function editor(): SavedSearchEditor
    {
        $editor = self::getContainer()->get(SavedSearchEditor::class);
        self::assertInstanceOf(SavedSearchEditor::class, $editor);

        return $editor;
    }
}
