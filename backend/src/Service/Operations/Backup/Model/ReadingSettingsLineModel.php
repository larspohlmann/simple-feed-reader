<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Model;

use App\Entity\EntryTraits;
use App\Entity\ReadingSettings;
use App\Enum\Handedness;
use App\Enum\MagazineStyle;
use App\Enum\ReadingWidth;
use App\Enum\SidebarStyle;
use App\Enum\Theme;

final readonly class ReadingSettingsLineModel
{
    public function __construct(
        public bool $scrapeFallbackEnabled,
        public MagazineStyle $magazineStyle,
        public SidebarStyle $sidebarStyle,
        public Theme $theme,
        public Handedness $handedness,
        public ReadingWidth $readingWidth,
        public bool $trendingEnabled,
        public bool $confirmMarkRead,
        public bool $articleLinkMenu,
        public EntryTraits $hiddenTraits,
    ) {
    }

    public static function fromSettings(ReadingSettings $settings): self
    {
        return new self(
            scrapeFallbackEnabled: $settings->isScrapeFallbackEnabled(),
            magazineStyle: $settings->getMagazineStyle(),
            sidebarStyle: $settings->getSidebarStyle(),
            theme: $settings->getTheme(),
            handedness: $settings->getHandedness(),
            readingWidth: $settings->getReadingWidth(),
            trendingEnabled: $settings->isTrendingEnabled(),
            confirmMarkRead: $settings->isConfirmingMarkRead(),
            articleLinkMenu: $settings->isArticleLinkMenuEnabled(),
            hiddenTraits: $settings->getHiddenTraits(),
        );
    }
}
