<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending;

use App\Repository\EntryListPage;
use App\Service\Curation\Trending\RelatedStoryEntries;
use App\Tests\Support\TrendingFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RelatedStoryEntriesTest extends KernelTestCase
{
    private RelatedStoryEntries $related;
    private TrendingFixtures $fixtures;

    protected function setUp(): void
    {
        self::bootKernel();
        $related = self::getContainer()->get(RelatedStoryEntries::class);
        self::assertInstanceOf(RelatedStoryEntries::class, $related);
        $this->related = $related;
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->fixtures = new TrendingFixtures($entityManager);
    }

    public function testAnEntryInNoStoryGivesNone(): void
    {
        $reader = $this->fixtures->reader('related-service-none@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $entry = $fixtures->entry($fixtures->feed('alpha'), 'Alone', '2031-05-14 08:00:00');
        $fixtures->flush();

        $result = $this->related->listForEntry($reader, $entry->requireId(), new EntryListPage());

        self::assertSame([], $result->rows);
        self::assertSame(0, $result->memberCount);
        self::assertNull($result->story);
    }

    public function testAnUnparsableLinkGivesNone(): void
    {
        $reader = $this->fixtures->reader('related-service-link@example.com');

        $result = $this->related->listForLink($reader, 'not-a-url', new EntryListPage());

        self::assertSame([], $result->rows);
        self::assertSame(0, $result->memberCount);
        self::assertNull($result->story);
    }
}
