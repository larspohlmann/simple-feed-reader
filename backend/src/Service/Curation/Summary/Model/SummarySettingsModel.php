<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary\Model;

use App\Entity\AiProviderSettings;

/** Everything the summary settings show: the switch, the stored pick, the resolved writer and who could write. */
final readonly class SummarySettingsModel
{
    /** @param list<AiProviderSettings> $candidates */
    public function __construct(
        public bool $enabled,
        public ?AiProviderSettings $storedConnection,
        public ?AiProviderSettings $connection,
        public array $candidates,
    ) {
    }

    /** The connection that writes summaries; null while they are off or none can write. */
    public function writingConnection(): ?AiProviderSettings
    {
        return $this->enabled ? $this->connection : null;
    }
}
