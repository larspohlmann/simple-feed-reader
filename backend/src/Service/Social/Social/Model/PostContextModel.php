<?php

declare(strict_types=1);

namespace App\Service\Social\Social\Model;

/** What a post carries beyond its id: author, thread root, visibility, permissions, preview. */
final readonly class PostContextModel
{
    /**
     * @param string|null             $authorIdentity the author as a SocialAccount identity: a DID, or user@host
     * @param PostReferenceModel|null $threadRoot     the Bluesky thread's first post; null when the post is it
     * @param string|null             $visibility     the Mastodon status's visibility; null on Bluesky
     * @param string|null             $homeUrl        the post's page on the acting account's own instance; null when
     *                                                unknown
     */
    public function __construct(
        public ?string $authorIdentity = null,
        public ?PostReferenceModel $threadRoot = null,
        public ?string $visibility = null,
        public bool $canReply = true,
        public bool $canQuote = true,
        public PostPreviewModel $preview = new PostPreviewModel(),
        public ?string $homeUrl = null,
    ) {
    }
}
