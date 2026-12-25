<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\EpubExport;
use App\Entity\User;
use App\Enum\EpubExportStatus;

trait SeedsEpubExports
{
    private function seedEpubExport(string $createdAt, EpubExportStatus $status = EpubExportStatus::Queued): EpubExport
    {
        $owner = new User(
            'epub-' . bin2hex(random_bytes(4)) . '@example.com',
            new \DateTimeImmutable($createdAt),
        );
        $export = new EpubExport($owner, 'Saved', 'saved.epub', 1, new \DateTimeImmutable($createdAt));
        match ($status) {
            EpubExportStatus::Queued => null,
            EpubExportStatus::Preparing => $export->markPreparing(),
            EpubExportStatus::Ready => $export->finish(1, 1),
            EpubExportStatus::Failed => $export->fail(),
        };
        $this->entityManager->persist($owner);
        $this->entityManager->persist($export);
        $this->entityManager->flush();

        return $export;
    }
}
