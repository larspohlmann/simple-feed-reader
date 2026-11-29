<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\MutedTermKind;
use App\Repository\MutedTermRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: MutedTermRepository::class)]
#[ORM\Table(name: 'muted_term')]
#[ORM\Index(name: 'idx_muted_term_user', columns: ['user_id'])]
#[ORM\UniqueConstraint(name: 'uniq_muted_term_user_kind_term', columns: ['user_id', 'kind', 'normalized_term'])]
final class MutedTerm
{
    use PersistedId;

    public const int TERM_MAX_LENGTH = 100;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 16, enumType: MutedTermKind::class)]
    private MutedTermKind $kind;

    #[ORM\Column(length: self::TERM_MAX_LENGTH)]
    private string $term;

    /** `utf8mb4_0900_bin`: byte-exact and NO PAD; 255 wide because lower-casing can lengthen a term. */
    #[ORM\Column(name: 'normalized_term', length: 255, options: ['collation' => 'utf8mb4_0900_bin'])]
    private string $normalizedTerm;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'matched_up_to_entry_id', options: ['default' => 0])]
    private int $matchedUpToEntryId = 0;

    #[ORM\Column(name: 'backfill_ceiling_entry_id', options: ['default' => 0])]
    private int $backfillCeilingEntryId = 0;

    public function __construct(
        User $user,
        MutedTermKind $kind,
        string $term,
        string $normalizedTerm,
        \DateTimeImmutable $createdAt,
    ) {
        $this->user = $user;
        $this->kind = $kind;
        $this->term = $term;
        $this->normalizedTerm = $normalizedTerm;
        $this->createdAt = $createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getKind(): MutedTermKind
    {
        return $this->kind;
    }

    public function getTerm(): string
    {
        return $this->term;
    }

    public function getNormalizedTerm(): string
    {
        return $this->normalizedTerm;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getMatchedUpToEntryId(): int
    {
        return $this->matchedUpToEntryId;
    }

    public function getBackfillCeilingEntryId(): int
    {
        return $this->backfillCeilingEntryId;
    }

    public function isBackfilling(): bool
    {
        return $this->matchedUpToEntryId < $this->backfillCeilingEntryId;
    }

    public function startBackfillUpTo(int $ceilingEntryId): void
    {
        $this->backfillCeilingEntryId = $ceilingEntryId;
        $this->matchedUpToEntryId = 0;
    }

    public function advanceMatchedUpTo(int $entryId): void
    {
        $this->matchedUpToEntryId = max($this->matchedUpToEntryId, $entryId);
    }
}
