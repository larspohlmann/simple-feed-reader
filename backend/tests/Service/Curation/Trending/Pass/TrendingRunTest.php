<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\Pass;

use App\Enum\FeedLanguage;
use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\EntryLinksModel;
use App\Service\Curation\Trending\Model\WindowEntryModel;
use App\Service\Curation\Trending\Model\WindowRowModel;
use App\Tests\Support\TrendingRuns;
use PHPUnit\Framework\TestCase;

final class TrendingRunTest extends TestCase
{
    private const float TWICE = 6.2159;
    private const string CLIPPED_TITLE = 'Storm surge hits Hamb…';
    private const string SUMMARY = '<p>Storm surge hits Hamburg harbour</p>';

    public function testADerivedTitleRepeatedAtTheStartOfTheBodyAddsNothingFromTheRepeat(): void
    {
        self::assertEqualsWithDelta(1.5 * self::TWICE, $this->weightSharedWith(
            new WindowEntryModel(
                2,
                20,
                null,
                self::CLIPPED_TITLE,
                true,
                self::SUMMARY,
                self::later(),
                new EntryLinksModel(null, null, null),
            ),
        ), 0.0001);
    }

    public function testAnArticleWhoseSummaryStartsWithItsTitleKeepsThoseBodyStems(): void
    {
        self::assertEqualsWithDelta(2.0 * self::TWICE, $this->weightSharedWith(
            new WindowEntryModel(
                2,
                20,
                null,
                self::CLIPPED_TITLE,
                false,
                self::SUMMARY,
                self::later(),
                new EntryLinksModel(null, null, null),
            ),
        ), 0.0001);
    }

    public function testAMemberKnowsItsLanguageAndWhetherAnOutletPublishedIt(): void
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        $moment = new \DateTimeImmutable('2031-05-14 09:00:00', new \DateTimeZone('UTC'));
        $entry = new WindowEntryModel(
            1,
            10,
            FeedLanguage::German,
            'Hafenstreik in Hamburg',
            false,
            null,
            $moment,
            new EntryLinksModel('article-hash', 'https://outlet.example/hafenstreik', null),
        );
        $run->add($entry, ['article-hash'], TrendingRuns::analyse($entry));
        $entry = new WindowEntryModel(
            2,
            20,
            null,
            'Hafenstreik',
            false,
            null,
            $moment,
            new EntryLinksModel('post-hash', null, null),
        );
        $run->add($entry, ['post-hash'], TrendingRuns::analyse($entry));

        $article = $run->readMember(1);
        $post = $run->readMember(2);

        self::assertSame(FeedLanguage::German, $article->language);
        self::assertTrue($article->fromAnOutlet);
        self::assertSame('article-hash', $article->urlHash);
        self::assertNull($post->language);
        self::assertFalse($post->fromAnOutlet);
        self::assertSame('post-hash', $post->urlHash);
    }

    public function testCopiesGroupIntoOneStory(): void
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        foreach ([[1, 10, 7], [2, 20, 7], [3, 30, null]] as [$entryId, $feedId, $canonicalItemId]) {
            $entry = new WindowEntryModel(
                $entryId,
                $feedId,
                null,
                'Hafenstreik',
                false,
                null,
                self::later(),
                new EntryLinksModel(null, null, null),
                $canonicalItemId,
            );
            $run->add($entry, [], TrendingRuns::analyse($entry));
        }

        self::assertSame([[1, 2]], $run->collectEntriesSharingAKey());
    }

    public function testCrossPostsInTwoFeedsShareAStoryLink(): void
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        foreach ([[1, 10, 7], [2, 20, 8]] as [$entryId, $feedId, $canonicalItemId]) {
            $entry = new WindowEntryModel(
                $entryId,
                $feedId,
                null,
                'Before Rainbow Six',
                false,
                null,
                self::later(),
                new EntryLinksModel(null, null, null),
                $canonicalItemId,
                'cross-post-hash',
            );
            $run->add($entry, [], TrendingRuns::analyse($entry));
        }

        self::assertContains([1, 2], $run->collectEntriesSharingAKey());
    }

    public function testAnEntryAddedWithoutACreationTimeArrivesWhenItWasAnalysed(): void
    {
        $run = TrendingRuns::buildHeadlineRun(TrendingWindow::Day, ['One'], '2031-05-14 09:00:00');

        self::assertSame([1], $run->timeline->collectArrivedAfter(self::analysedAt()->modify('-1 second')));
        self::assertSame([], $run->timeline->collectArrivedAfter(self::analysedAt()));
    }

    public function testAnEntryCreatedAfterItsAnalysisArrivesWhenItWasCreated(): void
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        $created = self::analysedAt()->modify('+1 minute');
        foreach ([[2, $created], [1, self::analysedAt()->modify('-1 minute')]] as [$entryId, $createdAt]) {
            $entry = TrendingRuns::entry($entryId, $entryId, 'Hafenstreik', '2031-05-14 09:00:00');
            $run->addRow(new WindowRowModel($entry, $createdAt, null), TrendingRuns::analyse($entry));
        }

        self::assertSame([2], $run->timeline->collectArrivedAfter(self::analysedAt()));
        self::assertSame([], $run->timeline->collectArrivedAfter($created));
        self::assertSame([1, 2], $run->timeline->collectArrivedAfter(self::analysedAt()->modify('-1 second')));
    }

    private function weightSharedWith(WindowEntryModel $later): float
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        $entry = TrendingRuns::entry(1, 10, 'Storm Hamburg harbour', '2031-05-14 09:00:00');
        $run->add($entry, [], TrendingRuns::analyse($entry));
        $run->add($later, [], TrendingRuns::analyse($later));

        return $run->headlines->sharedWeightsWithEarlier($later->id)[1];
    }

    private static function analysedAt(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(TrendingRuns::ANALYSED_AT, new \DateTimeZone('UTC'));
    }

    private static function later(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2031-05-14 10:00:00', new \DateTimeZone('UTC'));
    }
}
