<?php

declare(strict_types=1);

namespace App\Service\Social\Publishing\Model;

/** What the composer starts from on a network: its length limit, visibility, mentions, Lemmy post fields and media limits. */
final readonly class ComposerDefaultsModel
{
    /**
     * @param string|null               $visibility the Mastodon visibility to start from; null on Bluesky
     * @param list<string>              $mentions   handles with their "@", in the order they open the text
     * @param LemmyPostFieldsModel|null $lemmyPost  what a Lemmy post chooses from; null elsewhere
     * @param MediaLimitsModel|null     $media      what images the post may carry; null where it carries none
     */
    public function __construct(
        public int $maxCharacters,
        public ?string $visibility = null,
        public array $mentions = [],
        public ?LemmyPostFieldsModel $lemmyPost = null,
        public ?MediaLimitsModel $media = null,
    ) {
    }

    #[\NoDiscard]
    public function withMaxCharacters(int $maxCharacters): self
    {
        return clone($this, ['maxCharacters' => $maxCharacters]);
    }

    #[\NoDiscard]
    public function withMedia(?MediaLimitsModel $media): self
    {
        return clone($this, ['media' => $media]);
    }
}
