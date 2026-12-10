<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\Entry;

/** One article the account shared and when, matched to a restored entry by (feed, guidHash) like a state line. */
final readonly class EntryShareLine implements BackupLineInterface
{
    public function __construct(
        public string $feedUrl,
        public string $guidHash,
        public \DateTimeImmutable $sharedAt,
    ) {
    }

    public static function fromEntry(Entry $entry, \DateTimeImmutable $sharedAt, string $feedUrl): self
    {
        return new self(feedUrl: $feedUrl, guidHash: $entry->getGuidHash(), sharedAt: $sharedAt);
    }
}
