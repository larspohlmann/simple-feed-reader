<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\SavedListExport\Model;

use App\Enum\EntryView;
use App\Enum\ListOrder;
use App\Repository\LabelScope;
use App\Service\Library\SavedListExport\Model\SavedListScopeModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SavedListScopeModelTest extends TestCase
{
    #[DataProvider('provideScopes')]
    public function testTheExportIsNamedAfterItsListAndLabel(
        EntryView $view,
        ?LabelScope $labelScope,
        ?string $labelName,
        string $expectedName,
    ): void {
        $scope = new SavedListScopeModel($view, $labelScope, $labelScope?->labelId, $labelName, ListOrder::NewestFirst);

        self::assertSame($expectedName, $scope->exportName());
    }

    /** @return iterable<string, array{EntryView, ?LabelScope, ?string, string}> */
    public static function provideScopes(): iterable
    {
        yield 'the favorites' => [EntryView::Favorites, null, null, 'Favorites'];
        yield 'every labelled article' => [EntryView::Labeled, null, null, 'Labels'];
        yield 'one label' => [EntryView::Labeled, LabelScope::forLabel(3), 'Work', 'Labels – Work'];
        yield 'one label of the kept articles' => [EntryView::Kept, LabelScope::forLabel(3), 'Work', 'Kept – Work'];
        yield 'the unlabeled kept articles' => [EntryView::Kept, LabelScope::unlabeled(), null, 'Kept – Unlabeled'];
    }
}
