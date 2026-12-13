<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\TrendingEntryAnalysisRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** One entry's headline analysis, shared by every reader's Trending build (#2906). Written through DBAL. */
#[ORM\Entity(repositoryClass: TrendingEntryAnalysisRepository::class)]
#[ORM\Table(name: 'trending_entry_analysis')]
final class TrendingEntryAnalysis
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: Entry::class)]
    #[ORM\JoinColumn(name: 'entry_id', nullable: false, onDelete: 'CASCADE')]
    private Entry $entry;

    #[ORM\Column(name: 'input_hash', length: 32)]
    private string $inputHash;

    #[ORM\Column(type: Types::TEXT)]
    private string $payload;

    #[ORM\Column(name: 'analysed_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $analysedAt;

    /** @noinspection AutowireWrongClass Built with new, never autowired */
    public function __construct(Entry $entry, string $inputHash, string $payload, \DateTimeImmutable $analysedAt)
    {
        $this->entry = $entry;
        $this->inputHash = $inputHash;
        $this->payload = $payload;
        $this->analysedAt = $analysedAt;
    }

    public function getEntry(): Entry
    {
        return $this->entry;
    }

    public function getInputHash(): string
    {
        return $this->inputHash;
    }

    public function getPayload(): string
    {
        return $this->payload;
    }

    public function getAnalysedAt(): \DateTimeImmutable
    {
        return $this->analysedAt;
    }
}
