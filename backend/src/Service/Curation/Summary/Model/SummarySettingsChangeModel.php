<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary\Model;

/** What the summary settings ask to store; the connection is still an id the editor resolves for the account. */
final readonly class SummarySettingsChangeModel
{
    public function __construct(
        public ?int $connectionId,
        public bool $enabled,
    ) {
    }
}
