<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\NotificationCountsJson;
use PHPUnit\Framework\TestCase;

final class NotificationCountsJsonTest extends TestCase
{
    public function testListsNetworksInTheirFixedOrder(): void
    {
        self::assertSame(
            ['networks' => [
                ['network' => 'bluesky', 'unseenCount' => 1],
                ['network' => 'mastodon', 'unseenCount' => 2],
            ]],
            NotificationCountsJson::from(['mastodon' => 2, 'bluesky' => 1]),
        );
    }
}
