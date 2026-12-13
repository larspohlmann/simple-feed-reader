<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\Model;

use App\Service\Curation\Trending\Model\HeadlineOverlapModel;
use PHPUnit\Framework\TestCase;

final class HeadlineOverlapModelTest extends TestCase
{
    public function testTheLighterShareIsTruncatedToThreeDecimalsSoARejectedShareNeverReadsAsTheLimit(): void
    {
        self::assertSame('0.299', (new HeadlineOverlapModel(1, 2, 2.996, 10.0))->formatLighterShare());
    }
}
