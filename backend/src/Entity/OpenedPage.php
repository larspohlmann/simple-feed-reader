<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\FeedLanguage;
use App\Repository\OpenedPageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** A web page one user opened by its address. The address may carry a private token, so no shared row holds any of it. */
#[ORM\Entity(repositoryClass: OpenedPageRepository::class)]
#[ORM\Table(name: 'opened_page')]
#[ORM\UniqueConstraint(name: 'uniq_opened_page_user_url_hash', columns: ['user_id', 'url_hash'])]
#[ORM\Index(name: 'idx_opened_page_opened_at', columns: ['opened_at'])]
final class OpenedPage
{
    use PersistedId;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: LinkCardContent::URL_MAX)]
    private string $url;

    /** Of the exact address, unlike the normalised hash of an entry or a shared link. */
    #[ORM\Column(name: 'url_hash', length: 64)]
    private string $urlHash;

    #[ORM\Column(length: LinkCardContent::TITLE_MAX)]
    private string $title;

    #[ORM\Column(length: 2, nullable: true, enumType: FeedLanguage::class)]
    private ?FeedLanguage $language;

    #[ORM\Column(name: 'opened_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $openedAt;

    /** @noinspection AutowireWrongClass Built with new, never autowired */
    public function __construct(
        User $user,
        string $url,
        string $title,
        ?FeedLanguage $language,
        \DateTimeImmutable $openedAt,
    ) {
        $this->user = $user;
        $this->url = $url;
        $this->urlHash = self::hashUrl($url);
        $this->title = mb_substr($title, 0, LinkCardContent::TITLE_MAX);
        $this->language = $language;
        $this->openedAt = $openedAt;
    }

    public static function hashUrl(string $url): string
    {
        return hash('sha256', $url);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function getUrlHash(): string
    {
        return $this->urlHash;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getLanguage(): ?FeedLanguage
    {
        return $this->language;
    }

    public function getOpenedAt(): \DateTimeImmutable
    {
        return $this->openedAt;
    }
}
