<?php

declare(strict_types=1);

namespace App\Repository;

use App\Enum\EntryView;
use App\Exception\ValidationException;

final readonly class LabelScope
{
    private const string UNLABELED = 'unlabeled';

    private function __construct(public ?int $labelId)
    {
    }

    public static function forLabel(int $labelId): self
    {
        return new self($labelId);
    }

    public static function unlabeled(): self
    {
        return new self(null);
    }

    /**
     * @throws ValidationException for a label on a view that takes none, or a value neither an id nor "unlabeled"
     */
    public static function fromRequestValue(?string $label, EntryView $view): ?self
    {
        if ($label === null) {
            return null;
        }
        if (!\in_array($view, [EntryView::Favorites, EntryView::Kept, EntryView::Labeled], true)) {
            throw new ValidationException([
                'label' => ['A label needs view=favorites, view=kept or view=labeled.'],
            ]);
        }
        if ($label === self::UNLABELED) {
            return self::requireUnlabeled($view);
        }
        $labelId = filter_var($label, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($labelId === false) {
            throw new ValidationException(['label' => ['A label is an id or "unlabeled".']]);
        }

        return self::forLabel($labelId);
    }

    private static function requireUnlabeled(EntryView $view): self
    {
        if ($view === EntryView::Labeled) {
            throw new ValidationException(['label' => ['"unlabeled" needs view=favorites or view=kept.']]);
        }

        return self::unlabeled();
    }
}
