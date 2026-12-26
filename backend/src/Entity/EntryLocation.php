<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Embeddable]
final class EntryLocation
{
    #[ORM\Column(name: 'url', length: 2048, nullable: true)]
    private ?string $url = null;

    /** Null for a URL-less entry or a row older than this column; the ingest dedup treats both as "no URL match". */
    #[ORM\Column(name: 'url_hash', length: 64, nullable: true)]
    private ?string $urlHash = null;

    #[ORM\Column(name: 'article_hash', length: 64, nullable: true)]
    private ?string $articleHash = null;

    #[ORM\Embedded(class: EntryTraits::class, columnPrefix: false)]
    private EntryTraits $traits;

    public function __construct()
    {
        $this->traits = new EntryTraits();
    }

    public function store(?string $url, ?string $urlHash): void
    {
        $this->url = $url;
        $this->urlHash = $urlHash;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function getUrlHash(): ?string
    {
        return $this->urlHash;
    }

    public function getArticleHash(): ?string
    {
        return $this->articleHash;
    }

    public function setArticleHash(string $hash): void
    {
        $this->articleHash = $hash;
    }

    public function storeOutletArticle(): void
    {
        $this->articleHash = $this->urlHash;
    }

    public function getTraits(): EntryTraits
    {
        return $this->traits;
    }

    public function recordTraits(EntryTraits $traits): void
    {
        $this->traits = $traits;
    }
}
