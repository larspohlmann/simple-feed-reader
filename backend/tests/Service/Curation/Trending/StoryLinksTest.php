<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending;

use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\StoryLinkModel;
use App\Tests\Support\TrendingRuns;
use App\Tests\Support\TrendingWiring;
use PHPUnit\Framework\TestCase;

final class StoryLinksTest extends TestCase
{
    public function testAPairBothSourcesLinkIsKeptOnceAtTheUrlStrength(): void
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        $entry = TrendingRuns::entry(1, 10, TrendingRuns::VOLCANO_HEADLINE, '2031-05-14 08:00:00');
        $run->add($entry, ['hash-a'], TrendingRuns::analyse($entry));
        $entry = TrendingRuns::entry(2, 20, TrendingRuns::VOLCANO_REPLY_HEADLINE, '2031-05-14 09:00:00');
        $run->add($entry, ['hash-a'], TrendingRuns::analyse($entry));
        $entry = TrendingRuns::entry(3, 30, 'Island Vulkan Ausbruch live', '2031-05-14 09:30:00');
        $run->add($entry, [], TrendingRuns::analyse($entry));

        $links = TrendingWiring::storyLinks()->between($run);
        $strengthByPair = [];
        foreach ($links as $link) {
            $strengthByPair[$link->pairKey()] = $link->strength;
        }
        ksort($strengthByPair);

        self::assertSame(['1:2', '1:3', '2:3'], array_keys($strengthByPair));
        $urlStrength = StoryLinkModel::sameUrl(1, 2)->strength;
        self::assertSame($urlStrength, $strengthByPair['1:2']);
        self::assertLessThan($urlStrength, $strengthByPair['1:3']);
    }

    public function testTouchingKeepsEachPairOnceAtItsStrongest(): void
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        $entry = TrendingRuns::entry(1, 10, TrendingRuns::VOLCANO_HEADLINE, '2031-05-14 08:00:00');
        $run->add($entry, ['hash-a'], TrendingRuns::analyse($entry));
        $entry = TrendingRuns::entry(2, 20, TrendingRuns::VOLCANO_REPLY_HEADLINE, '2031-05-14 09:00:00');
        $run->add($entry, ['hash-a'], TrendingRuns::analyse($entry));

        $links = TrendingWiring::storyLinks()->touching($run, [2]);

        self::assertCount(1, $links);
        self::assertSame('1:2', $links[0]->pairKey());
        self::assertSame(StoryLinkModel::sameUrl(1, 2)->strength, $links[0]->strength);
    }

    public function testTouchingTheNewestEntriesAdmitsExactlyThePairsBetweenAdmitsWithThem(): void
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        $fixture = [
            [1, 10, TrendingRuns::VOLCANO_HEADLINE, '2031-05-13 00:00:00', ['hash-a']],
            [2, 20, TrendingRuns::VOLCANO_REPLY_HEADLINE, '2031-05-14 09:00:00', ['hash-b']],
            [3, 10, 'Island Vulkan Ausbruch live', '2031-05-14 09:30:00', ['hash-a']],
            [4, 30, 'Vulkan Ausbruch Island: Flughafen zu', '2031-05-14 10:00:00', ['hash-b']],
            [5, 20, 'Island Vulkan Ausbruch heute', '2031-05-14 10:30:00', ['hash-a']],
            [6, 40, 'Vulkan Ausbruch Island', '2031-05-14 13:00:00', ['hash-a']],
            [7, 50, 'Wahl in Berlin', '2031-05-14 11:00:00', ['hash-c']],
        ];
        foreach ($fixture as [$entryId, $feedId, $headline, $effectiveDate, $urlHashes]) {
            $entry = TrendingRuns::entry($entryId, $feedId, $headline, $effectiveDate);
            $run->add($entry, $urlHashes, TrendingRuns::analyse($entry));
        }
        $storyLinks = TrendingWiring::storyLinks();
        $newest = [5, 6, 7];
        $expected = array_filter(
            $storyLinks->between($run),
            static fn (StoryLinkModel $link): bool => \in_array($link->firstEntryId, $newest, true)
                || \in_array($link->secondEntryId, $newest, true),
        );

        self::assertNotSame([], $expected);
        self::assertEqualsCanonicalizing(
            self::describeLinks($expected),
            self::describeLinks($storyLinks->touching($run, $newest)),
        );
    }

    /**
     * @param array<StoryLinkModel> $links
     *
     * @return list<string>
     */
    private static function describeLinks(array $links): array
    {
        return array_values(array_map(
            static fn (StoryLinkModel $link): string => $link->pairKey() . '@' . $link->strength,
            $links,
        ));
    }
}
