<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SummaryRunRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** One summary generation's calls and what they cost, banked by RecordedCall; it outlives the article it summarised. */
#[ORM\Entity(repositoryClass: SummaryRunRepository::class)]
#[ORM\Table(name: 'summary_run')]
#[ORM\Index(name: 'idx_summary_run_user', columns: ['user_id'])]
final class SummaryRun
{
    use PersistedId;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne(targetEntity: Entry::class)]
    #[ORM\JoinColumn(name: 'entry_id', nullable: true, onDelete: 'SET NULL')]
    private ?Entry $entry;

    #[ORM\ManyToOne(targetEntity: SharedLink::class)]
    #[ORM\JoinColumn(name: 'shared_link_id', nullable: true, onDelete: 'SET NULL')]
    private ?SharedLink $sharedLink;

    #[ORM\ManyToOne(targetEntity: OpenedPage::class)]
    #[ORM\JoinColumn(name: 'opened_page_id', nullable: true, onDelete: 'SET NULL')]
    private ?OpenedPage $openedPage;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** Written by RecordedCall straight to the database; this entity only reads it. */
    #[ORM\Column(options: ['default' => 0])]
    private int $streamedChars = 0;

    #[ORM\Embedded(class: ProviderUsage::class, columnPrefix: false)]
    private ProviderUsage $providerUsage;

    /** @noinspection AutowireWrongClass Built with new, never autowired */
    public function __construct(User $user, ?SummaryTarget $target, \DateTimeImmutable $createdAt)
    {
        $this->user = $user;
        $this->entry = $target?->entry();
        $this->sharedLink = $target?->sharedLink();
        $this->openedPage = $target?->openedPage();
        $this->createdAt = $createdAt;
        $this->providerUsage = new ProviderUsage();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getEntry(): ?Entry
    {
        return $this->entry;
    }

    public function getSharedLink(): ?SharedLink
    {
        return $this->sharedLink;
    }

    public function getOpenedPage(): ?OpenedPage
    {
        return $this->openedPage;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function stampProvider(?string $providerHost, ?string $model): void
    {
        $this->providerUsage->stamp($providerHost, $model);
    }
}
