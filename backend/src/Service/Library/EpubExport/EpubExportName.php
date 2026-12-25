<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Enum\EntryView;
use App\Service\Library\SavedListExport\Model\SavedListScopeModel;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The words are the sidebar's (frontend/public/i18n). */
final readonly class EpubExportName
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function buildName(SavedListScopeModel $scope, string $locale): string
    {
        if ($scope->view === EntryView::Labeled && $scope->labelName !== null) {
            return $scope->labelName;
        }

        $listName = $this->translator->trans('list.' . $scope->view->value, domain: 'epub', locale: $locale);
        $folderName = $scope->isUnlabeled()
            ? $this->translator->trans('list.unlabeled', domain: 'epub', locale: $locale)
            : $scope->labelName;

        return $folderName === null ? $listName : $listName . ' – ' . $folderName;
    }
}
