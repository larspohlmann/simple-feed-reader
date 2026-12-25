<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Enum\EntryView;
use App\Service\Library\SavedListExport\Model\SavedListScopeModel;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The words are the sidebar's (frontend/public/i18n). */
final readonly class EpubExportName
{
    private const int MAX_LENGTH = 160;

    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function buildName(SavedListScopeModel $scope, string $locale): string
    {
        return mb_substr($this->buildFullName($scope, $locale), 0, self::MAX_LENGTH);
    }

    private function buildFullName(SavedListScopeModel $scope, string $locale): string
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
