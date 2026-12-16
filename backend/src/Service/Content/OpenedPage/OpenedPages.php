<?php

declare(strict_types=1);

namespace App\Service\Content\OpenedPage;

use App\Entity\OpenedPage;
use App\Entity\User;
use App\Repository\OpenedPageRepository;
use App\Service\Content\Reader\Model\PagePreviewModel;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Ingestion\Language\PreviewLanguage;

/** The pages a user opened by address, each stored for that user alone. */
final readonly class OpenedPages
{
    public function __construct(
        private OpenedPageRepository $openedPages,
        private PreviewLanguage $previewLanguage,
        private NaiveUtcClock $clock,
    ) {
    }

    public function hasPage(User $user, string $url): bool
    {
        return $this->openedPages->hasForUser($user, $url);
    }

    /** Stores the page as opened now, or updates the user's row of the same address. */
    public function recordOpening(User $user, string $url, PagePreviewModel $preview): void
    {
        $this->openedPages->upsert(new OpenedPage(
            $user,
            $url,
            trim($preview->title) === '' ? $preview->siteName : $preview->title,
            $this->previewLanguage->resolveLanguage($preview->card(), $preview->language)?->language,
            $this->clock->now(),
        ));
    }
}
