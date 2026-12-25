<?php

declare(strict_types=1);

namespace App\Service\Library\SavedListExport\Model;

use App\Enum\EntryView;
use App\Enum\ListOrder;
use App\Pagination\EntryCursor;
use App\Repository\EntryQuery;
use App\Repository\LabelScope;

final readonly class SavedListScopeModel
{
    public function __construct(
        public EntryView $view,
        public ?LabelScope $labelScope,
        public ?int $labelId,
        public ?string $labelName,
        public ListOrder $order,
    ) {
    }

    public function toQuery(int $userId, ?EntryCursor $cursor = null): EntryQuery
    {
        $query = new EntryQuery(
            userId: $userId,
            view: $this->view,
            cursor: $cursor,
            limit: EntryQuery::MAX_LIMIT,
            order: $this->order,
        );

        return $this->labelScope === null ? $query : $query->withLabelScope($this->labelScope);
    }

    public function exportName(): string
    {
        $listName = $this->listName();
        if ($this->isUnlabeled()) {
            return $listName . ' – Unlabeled';
        }

        return $this->labelName === null ? $listName : $listName . ' – ' . $this->labelName;
    }

    public function isUnlabeled(): bool
    {
        return $this->labelScope !== null && $this->labelScope->labelId === null;
    }

    public function listName(): string
    {
        return match ($this->view) {
            EntryView::Favorites => 'Favorites',
            EntryView::Kept => 'Kept',
            EntryView::Labeled => 'Labels',
            default => throw new \LogicException('No export covers the view "' . $this->view->value . '".'),
        };
    }
}
