<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\EpubExportStatus;
use App\Repository\EpubExportRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: EpubExportRepository::class)]
#[ORM\Table(name: 'epub_export')]
#[ORM\Index(name: 'idx_epub_export_status', columns: ['status', 'id'])]
final class EpubExport
{
    use PersistedId;

    public const int MAX_STARTS = 3;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 160)]
    private string $name;

    #[ORM\Column(length: 190)]
    private string $filename;

    #[ORM\Column(length: 10, enumType: EpubExportStatus::class)]
    private EpubExportStatus $status = EpubExportStatus::Queued;

    #[ORM\Column(name: 'article_count')]
    private int $articleCount;

    #[ORM\Column(name: 'size_bytes', type: Types::BIGINT, nullable: true)]
    private ?int $sizeBytes = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $starts = 0;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        User $user,
        string $name,
        string $filename,
        int $articleCount,
        \DateTimeImmutable $createdAt,
    ) {
        $this->user = $user;
        $this->name = $name;
        $this->filename = $filename;
        $this->articleCount = $articleCount;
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

    public function getName(): string
    {
        return $this->name;
    }

    public function getFilename(): string
    {
        return $this->filename;
    }

    public function getStatus(): EpubExportStatus
    {
        return $this->status;
    }

    public function getArticleCount(): int
    {
        return $this->articleCount;
    }

    public function getSizeBytes(): ?int
    {
        return $this->sizeBytes;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getStarts(): int
    {
        return $this->starts;
    }

    public function hasReachedMaxStarts(): bool
    {
        return $this->starts >= self::MAX_STARTS;
    }

    public function isUnfinished(): bool
    {
        return \in_array($this->status, EpubExportStatus::unfinished(), true);
    }

    public function markPreparing(): void
    {
        $this->status = EpubExportStatus::Preparing;
    }

    /** Counts the starts of writing the book; each article counts its own. */
    public function recordStart(): void
    {
        $this->markPreparing();
        $this->starts++;
    }

    public function finish(int $articleCount, int $sizeBytes): void
    {
        $this->status = EpubExportStatus::Ready;
        $this->articleCount = $articleCount;
        $this->sizeBytes = $sizeBytes;
    }

    public function fail(): void
    {
        $this->status = EpubExportStatus::Failed;
    }

    public function requeue(): void
    {
        $this->status = EpubExportStatus::Queued;
        $this->starts = 0;
    }
}
