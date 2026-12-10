<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup;

use App\Entity\User;
use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Operations\Backup\Dto\BackupLine\EntryLine;
use App\Service\Operations\Backup\Dto\BackupLine\EntryShareLine;
use App\Service\Operations\Backup\Dto\BackupLine\EntryStateLine;
use App\Service\Operations\Backup\Factory\RestoreEntryLoaderFactory;
use App\Service\Operations\Backup\Model\RestoreResultModel;

/**
 * The entries endpoint's restore: additive and idempotent, with no confirmation phrase and no wipe. EntryPartInspector
 * validates while writing nothing, then a fresh RestoreEntryLoader, built for this call alone, loads, and
 * RestoredEntryFinisher links and indexes what it created.
 */
final readonly class EntryPartRestorer
{
    public function __construct(
        private EntryPartInspector $inspector,
        private BackupReader $reader,
        private RestoreEntryLoaderFactory $loaderFactory,
        private RestoredEntryFinisher $finisher,
        private EntrySanitizer $sanitizer,
    ) {
    }

    public function load(User $user, string $gzipBytes): RestoreResultModel
    {
        $loader = $this->loaderFactory->create($user, $this->inspector->inspect($user, $gzipBytes));
        foreach ($this->reader->read($gzipBytes, $user->requireId()) as $line) {
            match (true) {
                $line instanceof EntryLine => $loader->bufferEntry($this->sanitize($line)),
                $line instanceof EntryStateLine => $loader->loadState($line),
                $line instanceof EntryShareLine => $loader->loadShare($line),
                default => null,
            };
        }
        $loader->finish();
        $this->finisher->finishCreated($loader->createdEntryIds());

        return RestoreResultModel::fromEntryCounts($loader->entriesCreated(), $loader->entryStatesCreated());
    }

    /** A backup file is user input: its body crosses the same barrier as a feed's. */
    private function sanitize(EntryLine $line): EntryLine
    {
        return $line->withContentHtml($this->sanitizer->sanitize($line->contentHtml));
    }
}
