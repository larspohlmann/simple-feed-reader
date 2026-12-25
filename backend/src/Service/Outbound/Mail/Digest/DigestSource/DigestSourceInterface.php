<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\DigestSource;

use App\Service\Outbound\Mail\Digest\Model\DigestSectionModel;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/** Implemented by the module that owns the data; #[AsTaggedItem] priority sets its place in the mail, highest first. */
#[AutoconfigureTag('app.digest_source')]
interface DigestSourceInterface
{
    /** @return list<DigestSectionModel> only sections with something new, in the order of the mail */
    public function findSections(int $userId, \DateTimeImmutable $since): array;

    /** The reader page for a whole mail, below the base URL; null to leave that to another source. */
    public function overviewPath(): ?string;
}
