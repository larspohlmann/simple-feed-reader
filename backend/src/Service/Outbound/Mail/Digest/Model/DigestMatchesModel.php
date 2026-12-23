<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Model;

use App\Repository\EntryListRow;

/**
 * One section's contribution to a digest: the rows to render, capped by its finder, plus the un-capped match count
 * so the digest can say "+N more" and total the subject line correctly.
 *
 * @psalm-immutable
 */
final readonly class DigestMatchesModel
{
    /** @param list<EntryListRow> $entries */
    public function __construct(
        public array $entries,
        public int $totalCount,
    ) {
    }
}
