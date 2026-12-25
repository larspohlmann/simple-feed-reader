<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EpubExport;

use App\Enum\EntryView;
use App\Enum\ListOrder;
use App\Repository\LabelScope;
use App\Service\Library\EpubExport\EpubExportName;
use App\Service\Library\SavedListExport\Model\SavedListScopeModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EpubExportNameTest extends KernelTestCase
{
    #[DataProvider('englishNames')]
    public function testTheNameSaysWhatWasExported(SavedListScopeModel $scope, string $expected): void
    {
        self::assertSame($expected, $this->names()->buildName($scope, 'en'));
    }

    /** @return iterable<string, array{SavedListScopeModel, string}> */
    public static function englishNames(): iterable
    {
        yield 'one label' => [self::scope(EntryView::Labeled, LabelScope::forLabel(1), 'Reading list'), 'Reading list'];
        yield 'kept as a whole' => [self::scope(EntryView::Kept), 'Kept'];
        yield 'favorites as a whole' => [self::scope(EntryView::Favorites), 'Favorites'];
        yield 'all labelled articles' => [self::scope(EntryView::Labeled), 'Labels'];
        yield 'a folder in Kept' => [
            self::scope(EntryView::Kept, LabelScope::forLabel(1), 'Reading list'),
            'Kept – Reading list',
        ];
        yield 'unlabeled in Kept' => [self::scope(EntryView::Kept, LabelScope::unlabeled()), 'Kept – Unlabeled'];
    }

    #[DataProvider('translatedNames')]
    public function testTheNameIsInTheAccountLanguage(string $locale, string $kept, string $unlabeled): void
    {
        self::assertSame($kept, $this->names()->buildName(self::scope(EntryView::Kept), $locale));
        self::assertSame(
            $unlabeled,
            $this->names()->buildName(self::scope(EntryView::Kept, LabelScope::unlabeled()), $locale),
        );
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function translatedNames(): iterable
    {
        yield 'German' => ['de', 'Gemerkt', 'Gemerkt – Ohne Label'];
        yield 'French' => ['fr', 'Mis de côté', 'Mis de côté – Sans libellé'];
        yield 'Spanish' => ['es', 'Conservados', 'Conservados – Sin rótulo'];
    }

    public function testALongNameIsCutToTheColumn(): void
    {
        $scope = self::scope(EntryView::Kept, LabelScope::forLabel(1), str_repeat('é', 200));

        self::assertSame('Kept – ' . str_repeat('é', 153), $this->names()->buildName($scope, 'en'));
    }

    private function names(): EpubExportName
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorInterface::class, $translator);

        return new EpubExportName($translator);
    }

    private static function scope(
        EntryView $view,
        ?LabelScope $labelScope = null,
        ?string $labelName = null,
    ): SavedListScopeModel {
        return new SavedListScopeModel($view, $labelScope, $labelScope?->labelId, $labelName, ListOrder::NewestFirst);
    }
}
