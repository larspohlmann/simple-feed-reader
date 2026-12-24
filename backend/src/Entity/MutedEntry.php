<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\MutedEntryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: MutedEntryRepository::class)]
#[ORM\Table(name: 'muted_entry')]
#[ORM\Index(name: 'idx_muted_entry_entry', columns: ['entry_id'])]
#[ORM\Index(name: 'idx_muted_entry_term', columns: ['muted_term_id'])]
final class MutedEntry
{
    // No `nullable: false` on these identifier join columns: Doctrine forces them NOT NULL and deprecates saying so.
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Entry::class)]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private Entry $entry;

    #[ORM\ManyToOne(targetEntity: Rule::class)]
    #[ORM\JoinColumn(name: 'muted_term_id', nullable: false, onDelete: 'CASCADE')]
    private Rule $rule;

    #[ORM\Column(name: 'muted_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $mutedAt;

    /** @noinspection AutowireWrongClass Built with new, never autowired */
    public function __construct(User $user, Entry $entry, Rule $rule, \DateTimeImmutable $mutedAt)
    {
        $this->user = $user;
        $this->entry = $entry;
        $this->rule = $rule;
        $this->mutedAt = $mutedAt;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getEntry(): Entry
    {
        return $this->entry;
    }

    public function getRule(): Rule
    {
        return $this->rule;
    }

    public function getMutedAt(): \DateTimeImmutable
    {
        return $this->mutedAt;
    }
}
