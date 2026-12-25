<?php

declare(strict_types=1);

namespace App\Service\Library\Label\Model;

use App\Entity\LabelPositions;
use App\Entity\LabelStyle;

final readonly class LabelTallyModel
{
    public function __construct(
        public int $id,
        public string $name,
        public LabelStyle $style,
        public int $favoriteCount,
        public int $keptCount,
        public int $articleCount,
        public int $unreadCount,
        public int $ruleCount,
        public LabelPositions $positions,
    ) {
    }
}
