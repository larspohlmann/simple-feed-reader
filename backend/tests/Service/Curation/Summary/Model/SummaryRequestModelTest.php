<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Summary\Model;

use App\Entity\LinkCardContent;
use App\Entity\LinkLanguage;
use App\Entity\SharedLink;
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

        $request = SummaryRequestModel::forLink(new User('reader@example.test', $now), $link, 'Der Text.');

        self::assertSame(FeedLanguage::German, $request->language);
    }
}
