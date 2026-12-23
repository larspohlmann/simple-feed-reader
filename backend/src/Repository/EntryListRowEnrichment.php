<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EntryOrigin;
use App\Entity\LinkCardContent;
use App\Service\Social\Social\Model\ThreadPostModel;

final readonly class EntryListRowEnrichment
{
    public function __construct(
        /** @var list<string> the feed-declared category labels, in declared order */
        public array $categories = [],
        /** the reader's own groupings the pill strip renders: saved searches, labels and the Trending story */
        public EntryListRowGroupings $groupings = new EntryListRowGroupings(),
        /** @var list<LinkCardContent> the root post's links, in post order */
        public array $linkCards = [],
        /** a post whose embed or link cards are still to come, which a client may ask to complete */
        public bool $pending = false,
        /** null for an article, or for a post on a network the reader has no account on */
        public ?EntryListRowSocial $social = null,
        /** a post's replies stand in for its stored discussion; null keeps the stored one */
        public ?EntryListRowDiscussion $discussion = null,
        /** where a saved article came from; null for every other entry */
        public ?EntryOrigin $origin = null,
        /** @var list<ThreadPostModel> the author's own replies folded into this entry, in thread order */
        public array $threadPosts = [],
        /** null unless the post has a row and the reader has a Lemmy account */
        public ?EntryListRowLemmy $lemmy = null,
    ) {
    }
}
