<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Summary\Model;

use App\Entity\LinkCardContent;
use App\Entity\LinkLanguage;
use App\Entity\OpenedPage;
use App\Entity\SharedLink;
use App\Entity\SummaryTarget;
use App\Entity\User;
use App\Enum\FeedLanguage;
use App\Service\Curation\Summary\Model\SummaryRequestModel;
use PHPUnit\Framework\TestCase;

final class SummaryRequestModelTest extends TestCase
{
    public function testALinkSummaryAnswersInTheLinksLanguage(): void
    {
        $now = new \DateTimeImmutable('2026-12-12 10:00:00');
        $link = new SharedLink(
            'url-hash',
            new LinkCardContent('https://example.com/article', 'Titel', null, null, 'example.com'),
            LinkLanguage::stated(FeedLanguage::German),
            $now,
        );

        $request = SummaryRequestModel::forTarget(
            new User('reader@example.test', $now),
            SummaryTarget::forLink($link),
            'Der Text.',
        );

        self::assertSame(FeedLanguage::German, $request->language);
        self::assertSame('Titel', $request->title);
    }

    public function testAnOpenedPageIsSummarisedUnderItsTitleAndInItsLanguage(): void
    {
        $now = new \DateTimeImmutable('2026-12-12 10:00:00');
        $reader = new User('reader@example.test', $now);
        $page = new OpenedPage($reader, 'https://example.com/opened', 'Titre', FeedLanguage::French, $now);

        $request = SummaryRequestModel::forTarget($reader, SummaryTarget::forOpenedPage($page), 'Le texte.');

        self::assertSame(FeedLanguage::French, $request->language);
        self::assertSame('Titre', $request->title);
        self::assertSame($page, $request->target->openedPage());
        self::assertNull($request->target->sharedLink());
        self::assertNull($request->target->source);
    }
}
