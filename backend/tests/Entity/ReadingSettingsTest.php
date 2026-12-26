<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\EntryTraits;
use App\Entity\EntryTraitsChange;
use App\Entity\ReadingSettings;
use App\Entity\ReadingSettingsChange;
use App\Entity\User;
use App\Enum\Handedness;
use App\Enum\MagazineStyle;
use App\Enum\ReadingWidth;
use App\Enum\SidebarStyle;
use App\Enum\Theme;
use App\Tests\Support\UnsavedUserSettings;
use PHPUnit\Framework\TestCase;

final class ReadingSettingsTest extends TestCase
{
    public function testANewRowHasScrapingOffBoxedMagazineAirySidebarAndTrendingAndMarkReadConfirmationOn(): void
    {
        $settings = UnsavedUserSettings::reading();

        self::assertFalse($settings->isScrapeFallbackEnabled());
        self::assertSame(MagazineStyle::Boxed, $settings->getMagazineStyle());
        self::assertSame(SidebarStyle::Airy, $settings->getSidebarStyle());
        self::assertSame(Theme::Graphite, $settings->getTheme());
        self::assertTrue($settings->isTrendingEnabled());
        self::assertTrue($settings->isConfirmingMarkRead());
        self::assertFalse($settings->isArticleLinkMenuEnabled());
        self::assertSame(0, $settings->getHiddenTraits()->toBits());
    }

    public function testApplyingASidebarStyleLeavesTheMagazineStyleAlone(): void
    {
        $settings = UnsavedUserSettings::reading();

        $settings->apply(new ReadingSettingsChange(sidebarStyle: SidebarStyle::Boxed));

        self::assertSame(SidebarStyle::Boxed, $settings->getSidebarStyle());
        self::assertSame(MagazineStyle::Boxed, $settings->getMagazineStyle());
    }

    public function testAChangeNamingOnlyTheSidebarStyleIsNotEmpty(): void
    {
        self::assertFalse((new ReadingSettingsChange(sidebarStyle: SidebarStyle::Airy))->isEmpty());
    }

    public function testApplyingAThemeLeavesTheSidebarStyleAlone(): void
    {
        $settings = UnsavedUserSettings::reading();

        $settings->apply(new ReadingSettingsChange(theme: Theme::Classic));

        self::assertSame(Theme::Classic, $settings->getTheme());
        self::assertSame(SidebarStyle::Airy, $settings->getSidebarStyle());
    }

    public function testAChangeNamingOnlyTheThemeIsNotEmpty(): void
    {
        self::assertFalse((new ReadingSettingsChange(theme: Theme::Classic))->isEmpty());
    }

    public function testScrapeFallbackCanBeEnabled(): void
    {
        $settings = UnsavedUserSettings::reading();

        $settings->setScrapeFallbackEnabled(true);

        self::assertTrue($settings->isScrapeFallbackEnabled());
    }

    public function testTheMagazineStyleKeepsWhatItIsGiven(): void
    {
        $settings = UnsavedUserSettings::reading();

        $settings->setMagazineStyle(MagazineStyle::Airy);

        self::assertSame(MagazineStyle::Airy, $settings->getMagazineStyle());
    }

    public function testANewAccountIsRightHanded(): void
    {
        self::assertSame(Handedness::Right, UnsavedUserSettings::reading()->getHandedness());
    }

    public function testTheHandednessKeepsWhatItIsGiven(): void
    {
        $settings = UnsavedUserSettings::reading();

        $settings->setHandedness(Handedness::Left);

        self::assertSame(Handedness::Left, $settings->getHandedness());
    }

    public function testTheReadingWidthDefaultsToStandard(): void
    {
        self::assertSame(ReadingWidth::Standard, UnsavedUserSettings::reading()->getReadingWidth());
    }

    public function testTheReadingWidthKeepsWhatItIsGiven(): void
    {
        $settings = UnsavedUserSettings::reading();

        $settings->setReadingWidth(ReadingWidth::Full);

        self::assertSame(ReadingWidth::Full, $settings->getReadingWidth());
    }

    public function testTrendingKeepsWhatItIsGiven(): void
    {
        $settings = UnsavedUserSettings::reading();

        $settings->setTrendingEnabled(false);

        self::assertFalse($settings->isTrendingEnabled());
    }

    public function testMarkReadConfirmationKeepsWhatItIsGiven(): void
    {
        $settings = UnsavedUserSettings::reading();

        $settings->setConfirmingMarkRead(false);

        self::assertFalse($settings->isConfirmingMarkRead());
    }

    public function testApplyTurnsTheMarkReadConfirmationOff(): void
    {
        $settings = UnsavedUserSettings::reading();

        $settings->apply(new ReadingSettingsChange(confirmMarkRead: false));

        self::assertFalse($settings->isConfirmingMarkRead());
        self::assertTrue($settings->isTrendingEnabled());
    }

    public function testApplyTurnsTheArticleLinkMenuOn(): void
    {
        $settings = UnsavedUserSettings::reading();

        $settings->apply(new ReadingSettingsChange(articleLinkMenu: true));

        self::assertTrue($settings->isArticleLinkMenuEnabled());
        self::assertTrue($settings->isConfirmingMarkRead());
    }

    public function testApplyChangesEveryNamedTraitAndNoOther(): void
    {
        $settings = UnsavedUserSettings::reading();
        $settings->setHiddenTraits(new EntryTraits(9));

        $settings->apply(new ReadingSettingsChange(
            hiddenTraits: new EntryTraitsChange(added: new EntryTraits(6), removed: new EntryTraits(1)),
        ));

        self::assertSame(14, $settings->getHiddenTraits()->toBits());
        self::assertFalse($settings->isArticleLinkMenuEnabled());
    }

    public function testAChangeNamingOnlyATraitIsNotEmpty(): void
    {
        $change = new EntryTraitsChange(removed: new EntryTraits(1));

        self::assertFalse((new ReadingSettingsChange(hiddenTraits: $change))->isEmpty());
    }

    public function testApplyChangesOnlyTheGivenSettings(): void
    {
        $settings = UnsavedUserSettings::reading();

        $settings->apply(new ReadingSettingsChange(
            magazineStyle: MagazineStyle::Airy,
            handedness: Handedness::Left,
            readingWidth: ReadingWidth::Wide,
        ));

        self::assertSame(MagazineStyle::Airy, $settings->getMagazineStyle());
        self::assertSame(Handedness::Left, $settings->getHandedness());
        self::assertSame(ReadingWidth::Wide, $settings->getReadingWidth());
        self::assertFalse($settings->isScrapeFallbackEnabled());
        self::assertTrue($settings->isTrendingEnabled());
    }

    public function testApplyWithNothingGivenKeepsEverything(): void
    {
        $settings = UnsavedUserSettings::reading();

        $settings->apply(new ReadingSettingsChange());

        self::assertFalse($settings->isScrapeFallbackEnabled());
        self::assertSame(MagazineStyle::Boxed, $settings->getMagazineStyle());
        self::assertSame(Handedness::Right, $settings->getHandedness());
        self::assertTrue($settings->isTrendingEnabled());
        self::assertTrue($settings->isConfirmingMarkRead());
        self::assertFalse($settings->isArticleLinkMenuEnabled());
        self::assertSame(0, $settings->getHiddenTraits()->toBits());
    }

    public function testItBelongsToTheUserItWasBuiltWith(): void
    {
        $user = new User('reader@example.com', new \DateTimeImmutable('2026-11-04 09:00:00'));

        self::assertSame($user, new ReadingSettings($user)->getUser());
    }

    public function testAChangeNamingNothingIsEmpty(): void
    {
        self::assertTrue((new ReadingSettingsChange())->isEmpty());
    }

    public function testAChangeNamingASettingIsNotEmpty(): void
    {
        self::assertFalse((new ReadingSettingsChange(handedness: Handedness::Left))->isEmpty());
    }

    public function testAChangeNamingOnlyTheReadingWidthIsNotEmpty(): void
    {
        self::assertFalse((new ReadingSettingsChange(readingWidth: ReadingWidth::Wide))->isEmpty());
    }
}
