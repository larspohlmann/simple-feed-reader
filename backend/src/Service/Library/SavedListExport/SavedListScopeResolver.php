<?php

declare(strict_types=1);

namespace App\Service\Library\SavedListExport;

use App\Enum\EntryView;
use App\Enum\ListOrder;
use App\Exception\ValidationException;
use App\Repository\LabelRepository;
use App\Repository\LabelScope;
use App\Service\Library\SavedListExport\Model\SavedListScopeModel;

final readonly class SavedListScopeResolver
{
    public function __construct(private LabelRepository $labels)
    {
    }

    public function requireScope(int $userId, ?string $view, ?string $label, ?string $order): SavedListScopeModel
    {
        $entryView = $this->requireExportableView($view);
        $labelScope = LabelScope::fromRequestValue($label, $entryView);
        $listOrder = ListOrder::fromRequestValue($order);
        $labelId = $labelScope?->labelId;

        return new SavedListScopeModel(
            $entryView,
            $labelScope,
            $labelId,
            $labelId === null ? null : $this->labels->requireOneForUser($userId, $labelId)->getName(),
            $listOrder,
        );
    }

    private function requireExportableView(?string $view): EntryView
    {
        $entryView = $view === null ? null : EntryView::fromRequestValue($view);

        return match ($entryView) {
            EntryView::Favorites, EntryView::Kept, EntryView::Labeled => $entryView,
            default => throw new ValidationException([
                'view' => ['An export needs view=favorites, view=kept or view=labeled.'],
            ]),
        };
    }
}
