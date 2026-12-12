<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SummarySource;
use App\Repository\ArticleSummaryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** One summary per reader and article, or per reader and link-reader link: exactly one of the two references is set. */
#[ORM\Entity(repositoryClass: ArticleSummaryRepository::class)]
#[ORM\Table(name: 'article_summary')]
#[ORM\UniqueConstraint(name: 'uniq_article_summary_user_entry', columns: ['user_id', 'entry_id'])]
#[ORM\UniqueConstraint(name: 'uniq_article_summary_user_link', columns: ['user_id', 'shared_link_id'])]
final class ArticleSummary
{
    use PersistedId;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne(targetEntity: Entry::class)]
    #[ORM\JoinColumn(name: 'entry_id', nullable: true, onDelete: 'CASCADE')]
    private ?Entry $entry;

    #[ORM\ManyToOne(targetEntity: SharedLink::class)]
    #[ORM\JoinColumn(name: 'shared_link_id', nullable: true, onDelete: 'CASCADE')]
    private ?SharedLink $sharedLink;

    #[ORM\Column(type: Types::TEXT)]
    private string $text;

    #[ORM\Column(length: 10, nullable: true, enumType: SummarySource::class)]
    private ?SummarySource $source;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $model;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    private function __construct(
        User $user,
        ?Entry $entry,
        ?SharedLink $sharedLink,
        string $text,
        ?SummarySource $source,
        ?string $model,
        \DateTimeImmutable $createdAt,
    ) {
        $this->user = $user;
        $this->entry = $entry;
        $this->sharedLink = $sharedLink;
        $this->text = $text;
        $this->source = $source;
        $this->model = $model;
        $this->createdAt = $createdAt;
    }

    public static function forEntry(
        User $user,
        Entry $entry,
        string $text,
        SummarySource $source,
        ?string $model,
        \DateTimeImmutable $createdAt,
    ): self {
        return new self($user, $entry, null, $text, $source, $model, $createdAt);
    }

    public static function forLink(
        User $user,
        SharedLink $link,
        string $text,
        ?string $model,
        \DateTimeImmutable $createdAt,
    ): self {
        return new self($user, null, $link, $text, null, $model, $createdAt);
    }

    public function rewrite(string $text, ?SummarySource $source, ?string $model, \DateTimeImmutable $at): void
    {
        $this->text = $text;
        $this->source = $source;
        $this->model = $model;
        $this->createdAt = $at;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getText(): string
    {
        return $this->text;
    }

    public function getSource(): ?SummarySource
    {
        return $this->source;
    }

    public function getModel(): ?string
    {
        return $this->model;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
