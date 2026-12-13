<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\Comments\Model;

use App\Service\Content\Comments\Model\LemmyPostModel;
use App\Service\Foundation\Url\Model\LemmyPostPageModel;
use PHPUnit\Framework\TestCase;

final class LemmyPostModelTest extends TestCase
{
    public function testAPostPageIsThePostOnItsHostOverHttps(): void
    {
        $post = LemmyPostModel::fromPage(new LemmyPostPageModel('lemmy.example', 12));

        self::assertSame('https://lemmy.example', $post->instanceUrl);
        self::assertSame(12, $post->postId);
    }
}
