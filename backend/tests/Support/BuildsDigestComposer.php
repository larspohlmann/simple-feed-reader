<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Repository\EntryListRepository;
use App\Repository\SavedSearchEntryRepository;
use App\Repository\TrendingStoryEntryListRepository;
use App\Repository\TrendingStoryFollowRepository;
use App\Service\Outbound\Mail\Digest\DigestComposer;
use App\Service\Outbound\Mail\Digest\DigestEntryFinder;
use App\Service\Outbound\Mail\Digest\DigestLinkBuilder;
use App\Service\Outbound\Mail\Digest\DigestSavedSearches\DigestSavedSearchesInterface;
use App\Service\Outbound\Mail\Digest\DigestStoryEntryFinder;

/** The real DigestComposer on the test database, linking to https://reader.example; for KernelTestCase tests. */
trait BuildsDigestComposer
{
    private function digestComposer(DigestSavedSearchesInterface $savedSearches): DigestComposer
    {
        $entries = self::getContainer()->get(EntryListRepository::class);

        return new DigestComposer(
            $savedSearches,
            new DigestEntryFinder(self::getContainer()->get(SavedSearchEntryRepository::class), $entries),
            self::getContainer()->get(TrendingStoryFollowRepository::class),
            new DigestStoryEntryFinder(
                self::getContainer()->get(TrendingStoryEntryListRepository::class),
                $entries,
            ),
            new DigestLinkBuilder(new FixedPublicBaseUrl('https://reader.example')),
        );
    }
}
