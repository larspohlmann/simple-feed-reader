<?php

declare(strict_types=1);

namespace App\Service\Curation\YourStream;

use App\Repository\YourStreamEntryRepository;
use App\Repository\YourStreamSettingsRepository;
use App\Repository\YourStreamWordRepository;
use App\Service\Curation\YourStream\Model\YourStreamTallyModel;

final readonly class YourStreamTallyReader
{
    public function __construct(
        private YourStreamSettingsRepository $streamSettings,
        private YourStreamEntryRepository $streamEntries,
        private YourStreamWordRepository $streamWords,
    ) {
    }

    public function readTally(int $userId): YourStreamTallyModel
    {
        if (!$this->streamSettings->findTuningForUser($userId)->isEnabled()) {
            return YourStreamTallyModel::unavailable();
        }

        $tally = $this->streamEntries->countMembersAndUnread($userId);
        if (0 === $tally->entryCount && !$this->streamWords->hasWordsForUser($userId)) {
            return YourStreamTallyModel::unavailable();
        }

        return $tally;
    }
}
