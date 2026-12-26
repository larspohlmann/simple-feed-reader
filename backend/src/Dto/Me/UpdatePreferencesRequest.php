<?php

declare(strict_types=1);

namespace App\Dto\Me;

use App\Entity\EntryTraits;
use App\Entity\EntryTraitsChange;
use App\Entity\ReadingSettingsChange;
use App\Enum\EntryTrait;
use App\Enum\Handedness;
use App\Enum\MagazineStyle;
use App\Enum\ReadingWidth;
use App\Enum\SidebarStyle;
use App\Enum\Theme;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdatePreferencesRequest
{
    /** @param array<string, bool>|null $hiddenTraits */
    public function __construct(
        public ?bool $scrapeFallbackEnabled = null,
        public ?MagazineStyle $magazineStyle = null,
        public ?SidebarStyle $sidebarStyle = null,
        public ?Theme $theme = null,
        public ?Handedness $handedness = null,
        public ?ReadingWidth $readingWidth = null,
        public ?bool $trendingEnabled = null,
        public ?bool $confirmMarkRead = null,
        public ?bool $articleLinkMenu = null,
        #[Assert\All([new Assert\Type('bool')])]
        public ?array $hiddenTraits = null,
    ) {
    }

    #[Assert\IsTrue(message: 'Name at least one setting to change.')]
    public function hasSettingToChange(): bool
    {
        return !$this->toChange()->isEmpty();
    }

    #[Assert\IsTrue(message: 'Name only traits that can be hidden.')]
    public function hasOnlyKnownTraits(): bool
    {
        return [] === array_diff(array_keys($this->hiddenTraits ?? []), array_column(EntryTrait::cases(), 'value'));
    }

    public function toChange(): ReadingSettingsChange
    {
        return new ReadingSettingsChange(
            scrapeFallbackEnabled: $this->scrapeFallbackEnabled,
            magazineStyle: $this->magazineStyle,
            sidebarStyle: $this->sidebarStyle,
            theme: $this->theme,
            handedness: $this->handedness,
            readingWidth: $this->readingWidth,
            trendingEnabled: $this->trendingEnabled,
            confirmMarkRead: $this->confirmMarkRead,
            articleLinkMenu: $this->articleLinkMenu,
            hiddenTraits: new EntryTraitsChange(
                added: $this->collectTraitsSetTo(true),
                removed: $this->collectTraitsSetTo(false),
            ),
        );
    }

    private function collectTraitsSetTo(bool $hidden): EntryTraits
    {
        return EntryTraits::fromTraits(...array_filter(
            EntryTrait::cases(),
            fn (EntryTrait $trait): bool => $hidden === ($this->hiddenTraits[$trait->value] ?? null),
        ));
    }
}
