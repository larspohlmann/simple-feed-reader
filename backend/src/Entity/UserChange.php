<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\UserChangeKind;
use App\Repository\UserChangeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: UserChangeRepository::class)]
#[ORM\Table(name: 'user_change')]
#[ORM\Index(name: 'idx_user_change_user', columns: ['user_id', 'id'])]
#[ORM\Index(name: 'idx_user_change_user_kind', columns: ['user_id', 'kind', 'id'])]
final class UserChange
{
    use PersistedId;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 32, enumType: UserChangeKind::class)]
    private UserChangeKind $kind;

    #[ORM\Column(name: 'subject_id', nullable: true)]
    private ?int $subjectId;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $payload;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /**
     * @noinspection AutowireWrongClass An entity, never autowired
     *
     * @param array<string, mixed>|null $payload
     */
    public function __construct(
        User $user,
        UserChangeKind $kind,
        ?int $subjectId,
        ?array $payload,
        \DateTimeImmutable $createdAt,
    ) {
        $this->user = $user;
        $this->kind = $kind;
        $this->subjectId = $subjectId;
        $this->payload = $payload;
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

    public function getKind(): UserChangeKind
    {
        return $this->kind;
    }

    public function getSubjectId(): ?int
    {
        return $this->subjectId;
    }

    /** @return array<string, mixed>|null */
    public function getPayload(): ?array
    {
        return $this->payload;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
