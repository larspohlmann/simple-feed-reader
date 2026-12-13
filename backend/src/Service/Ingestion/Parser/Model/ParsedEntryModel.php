<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Parser\Model;

use App\Entity\Discussion;
use App\Entity\DiscussionCounts;
use App\Entity\Headline;
use App\Entity\PostCommunity;
use App\Service\Outbound\Image\Model\DeclaredImageModel;

/** @SuppressWarnings("PHPMD.ExcessiveParameterList") a pure data carrier: one parameter per parsed field. */
final readonly class ParsedEntryModel
{
    public Discussion $discussion;
    public DiscussionCounts $discussionCounts;
    public ?PostCommunity $community;
    public ?string $linkedUrl;
    public ?string $parentUrl;

    public function __construct(
        public string $guid,
        public ?string $url,
        public Headline $headline,
        public ?string $author,
        public ?string $summary,
        public ?string $contentHtml,
        public ?\DateTimeImmutable $publishedAt,
        public ParsedEntryMediaModel $media = new ParsedEntryMediaModel(),
        /** @var list<ParsedCategoryModel> */
        public array $categories = [],
        ?Discussion $discussion = null,
        public ?string $authorUrl = null,
        public ?string $authorAvatarUrl = null,
        public ?string $statedLanguage = null,
    ) {
        $this->discussion = $discussion ?? Discussion::none();
        $this->discussionCounts = DiscussionCounts::unknown();
        $this->community = null;
        $this->linkedUrl = null;
        $this->parentUrl = null;
    }

    #[\NoDiscard]
    public function withShowArtwork(?DeclaredImageModel $showArtwork): self
    {
        return $this->withMedia($this->media->withShowArtwork($showArtwork));
    }

    #[\NoDiscard]
    public function asDiscussionThread(Discussion $thread): self
    {
        return clone($this, ['url' => null, 'discussion' => $thread]);
    }

    #[\NoDiscard]
    public function withDiscussion(Discussion $discussion): self
    {
        return clone($this, ['discussion' => $discussion]);
    }

    #[\NoDiscard]
    public function withDiscussionCounts(DiscussionCounts $counts): self
    {
        return clone($this, ['discussionCounts' => $counts]);
    }

    #[\NoDiscard]
    public function inCommunity(?PostCommunity $community): self
    {
        return clone($this, ['community' => $community]);
    }

    #[\NoDiscard]
    public function withParentUrl(?string $parentUrl): self
    {
        return clone($this, ['parentUrl' => $parentUrl]);
    }

    #[\NoDiscard]
    public function withLinkedUrl(?string $linkedUrl): self
    {
        return clone($this, ['linkedUrl' => $linkedUrl]);
    }

    #[\NoDiscard]
    public function withPostText(Headline $headline, ?string $summary, ?string $contentHtml): self
    {
        return clone($this, ['headline' => $headline, 'summary' => $summary, 'contentHtml' => $contentHtml]);
    }

    #[\NoDiscard]
    public function withAuthor(string $author, string $authorUrl): self
    {
        return clone($this, ['author' => $author, 'authorUrl' => $authorUrl]);
    }

    #[\NoDiscard]
    public function withContentHtml(?string $contentHtml): self
    {
        return $this->withPostText($this->headline, $this->summary, $contentHtml);
    }

    #[\NoDiscard]
    private function withMedia(ParsedEntryMediaModel $media): self
    {
        return $media === $this->media ? $this : clone($this, ['media' => $media]);
    }
}
