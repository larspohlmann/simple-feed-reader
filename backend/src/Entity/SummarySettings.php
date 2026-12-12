<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SummarySettingsRepository;
use Doctrine\ORM\Mapping as ORM;

/** No row = the defaults; the row exists once the account saves its summary settings. */
#[ORM\Entity(repositoryClass: SummarySettingsRepository::class)]
#[ORM\Table(name: 'user_summary_settings')]
final class SummarySettings
{
    use KeyedByUser;

    public const bool DEFAULT_ENABLED = true;

    /** The connection that writes summaries; null means the active one. */
    #[ORM\ManyToOne(targetEntity: AiProviderSettings::class)]
    #[ORM\JoinColumn(name: 'connection_id', nullable: true, onDelete: 'SET NULL')]
    private ?AiProviderSettings $connection = null;

    #[ORM\Column(options: ['default' => self::DEFAULT_ENABLED])]
    private bool $enabled = self::DEFAULT_ENABLED;

    public function update(?AiProviderSettings $connection, bool $enabled): void
    {
        $this->connection = $connection;
        $this->enabled = $enabled;
    }

    public function getSummaryConnection(): ?AiProviderSettings
    {
        return $this->connection;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function forgetConnection(AiProviderSettings $connection): void
    {
        if ($this->connection === $connection) {
            $this->connection = null;
        }
    }
}
