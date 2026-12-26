<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\EntryTrait;
use App\Enum\Handedness;
use App\Enum\MagazineStyle;
use App\Enum\ReadingWidth;
use App\Enum\SidebarStyle;
use App\Enum\Theme;
use App\Repository\ReadingSettingsRepository;
use Doctrine\ORM\Mapping as ORM;

/** One row per account, created with it by UserSettingsRowsListener. */
#[ORM\Entity(repositoryClass: ReadingSettingsRepository::class)]
#[ORM\Table(name: 'user_reading_settings')]
final class ReadingSettings
{
    use KeyedByUser;

    /** Off by default and presented as experimental: scraped extraction breaks whenever the target page changes. */
    #[ORM\Column(options: ['default' => false])]
    private bool $scrapeFallbackEnabled = false;

    #[ORM\Column(length: 10, enumType: MagazineStyle::class, options: ['default' => 'boxed'])]
    private MagazineStyle $magazineStyle = MagazineStyle::Boxed;

    #[ORM\Column(length: 10, enumType: SidebarStyle::class, options: ['default' => 'airy'])]
    private SidebarStyle $sidebarStyle = SidebarStyle::Airy;

    #[ORM\Column(length: 10, enumType: Theme::class, options: ['default' => 'graphite'])]
    private Theme $theme = Theme::Graphite;

    #[ORM\Column(length: 5, enumType: Handedness::class, options: ['default' => 'right'])]
    private Handedness $handedness = Handedness::Right;

    #[ORM\Column(name: 'reading_width', length: 8, enumType: ReadingWidth::class, options: ['default' => 'standard'])]
    private ReadingWidth $readingWidth = ReadingWidth::Standard;

    #[ORM\Column(options: ['default' => true])]
    private bool $trendingEnabled = true;

    #[ORM\Column(name: 'confirm_mark_read', options: ['default' => true])]
    private bool $confirmingMarkRead = true;

    #[ORM\Column(name: 'article_link_menu', options: ['default' => false])]
    private bool $articleLinkMenuEnabled = false;

    #[ORM\Embedded(class: EntryTraits::class, columnPrefix: 'hidden_')]
    private EntryTraits $hiddenTraits;

    public function __construct(User $user)
    {
        $this->user = $user;
        $this->hiddenTraits = new EntryTraits();
    }

    public function apply(ReadingSettingsChange $change): void
    {
        $this->scrapeFallbackEnabled = $change->scrapeFallbackEnabled ?? $this->scrapeFallbackEnabled;
        $this->magazineStyle = $change->magazineStyle ?? $this->magazineStyle;
        $this->sidebarStyle = $change->sidebarStyle ?? $this->sidebarStyle;
        $this->theme = $change->theme ?? $this->theme;
        $this->handedness = $change->handedness ?? $this->handedness;
        $this->readingWidth = $change->readingWidth ?? $this->readingWidth;
        $this->trendingEnabled = $change->trendingEnabled ?? $this->trendingEnabled;
        $this->confirmingMarkRead = $change->confirmMarkRead ?? $this->confirmingMarkRead;
        $this->articleLinkMenuEnabled = $change->articleLinkMenu ?? $this->articleLinkMenuEnabled;
        $this->setHidingShorts($change->hideShorts ?? $this->isHidingShorts());
    }

    public function isScrapeFallbackEnabled(): bool
    {
        return $this->scrapeFallbackEnabled;
    }

    public function setScrapeFallbackEnabled(bool $scrapeFallbackEnabled): void
    {
        $this->scrapeFallbackEnabled = $scrapeFallbackEnabled;
    }

    public function getMagazineStyle(): MagazineStyle
    {
        return $this->magazineStyle;
    }

    public function setMagazineStyle(MagazineStyle $magazineStyle): void
    {
        $this->magazineStyle = $magazineStyle;
    }

    public function getSidebarStyle(): SidebarStyle
    {
        return $this->sidebarStyle;
    }

    public function setSidebarStyle(SidebarStyle $sidebarStyle): void
    {
        $this->sidebarStyle = $sidebarStyle;
    }

    public function getTheme(): Theme
    {
        return $this->theme;
    }

    public function setTheme(Theme $theme): void
    {
        $this->theme = $theme;
    }

    public function getHandedness(): Handedness
    {
        return $this->handedness;
    }

    public function setHandedness(Handedness $handedness): void
    {
        $this->handedness = $handedness;
    }

    public function getReadingWidth(): ReadingWidth
    {
        return $this->readingWidth;
    }

    public function setReadingWidth(ReadingWidth $readingWidth): void
    {
        $this->readingWidth = $readingWidth;
    }

    public function isTrendingEnabled(): bool
    {
        return $this->trendingEnabled;
    }

    public function setTrendingEnabled(bool $trendingEnabled): void
    {
        $this->trendingEnabled = $trendingEnabled;
    }

    public function isConfirmingMarkRead(): bool
    {
        return $this->confirmingMarkRead;
    }

    public function setConfirmingMarkRead(bool $confirming): void
    {
        $this->confirmingMarkRead = $confirming;
    }

    public function isArticleLinkMenuEnabled(): bool
    {
        return $this->articleLinkMenuEnabled;
    }

    public function setArticleLinkMenuEnabled(bool $enabled): void
    {
        $this->articleLinkMenuEnabled = $enabled;
    }

    public function isHidingShorts(): bool
    {
        return $this->hiddenTraits->has(EntryTrait::YouTubeShort);
    }

    public function setHidingShorts(bool $hiding): void
    {
        $shorts = EntryTraits::fromTraits(EntryTrait::YouTubeShort);
        $this->hiddenTraits = $this->hiddenTraits->changedBy(
            $hiding ? new EntryTraitsChange(added: $shorts) : new EntryTraitsChange(removed: $shorts),
        );
    }

    public function getHiddenTraits(): EntryTraits
    {
        return $this->hiddenTraits;
    }

    public function setHiddenTraits(EntryTraits $traits): void
    {
        $this->hiddenTraits = $traits;
    }
}
