<?php

declare(strict_types=1);

namespace App\Service\Social\Publishing;

use App\Entity\Entry;
use App\Entity\SocialAccount;
use App\Entity\User;
use App\Service\Content\Comments\CommentsLoader;
use App\Service\Library\Reading\EntryShareRecorder;
use App\Service\Social\Publishing\Exception\SocialPostTooLongException;
use App\Service\Social\Publishing\Model\ComposerContextModel;
use App\Service\Social\Publishing\Model\ComposerKind;
use App\Service\Social\Publishing\Model\EntryThreadModel;
use App\Service\Social\Publishing\Model\PostEmbed\QuotedPostEmbedModel;
use App\Service\Social\Publishing\Model\PublicationModel;
use App\Service\Social\Publishing\Model\PublishedPostModel;
use App\Service\Social\Publishing\Model\ResponseTargetModel;
use App\Service\Social\Social\Exception\NoSocialAccountForNetworkException;
use App\Service\Social\Social\Exception\NotASocialPostException;
use App\Service\Social\Social\Exception\SocialAccountNeedsReconnectException;
use App\Service\Social\Social\Exception\SocialAccountNotFoundException;
use App\Service\Social\Social\Exception\SocialCredentialsRejectedException;
use App\Service\Social\Social\Exception\SocialNetworkThrottledException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Exception\SocialPostNotFoundException;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use App\Service\Social\Social\Exception\SocialTokenScopeMissingException;
use App\Service\Social\Social\Model\SocialPostModel;
use App\Service\Social\Social\SocialCountsCache;
use App\Service\Social\Social\SocialPostAddresses;
use App\Service\Social\Social\Support\OwnReplies;

/** Opens the composer for the user's replies and quotes, and publishes them. */
final readonly class SocialResponses
{
    public function __construct(
        private ResponseTargetFinder $targets,
        private ComposerContexts $contexts,
        private PostWriting $writing,
        private SocialCountsCache $countsCache,
        private CommentsLoader $comments,
        private EntryShareRecorder $shares,
        private SocialPostAddresses $postAddresses,
    ) {
    }

    /**
     * @throws NotASocialPostException
     * @throws NoSocialAccountForNetworkException
     * @throws SocialAccountNotFoundException
     * @throws SocialAccountNeedsReconnectException
     * @throws SocialPostNotFoundException
     * @throws SocialPostRefusedException when the kind answers no post
     * @throws SocialCredentialsRejectedException
     * @throws SocialNetworkUnreachableException
     */
    public function prepareContext(User $user, ResponseTargetModel $target, ComposerKind $kind): ComposerContextModel
    {
        self::guardResponseKind($kind);
        $post = $this->targets->find($user, $target);

        return ComposerKind::Quote === $kind
            ? $this->contexts->buildQuoteContext($post, '')
            : $this->contexts->buildReplyContext($post, $target);
    }

    /**
     * @throws NotASocialPostException
     * @throws NoSocialAccountForNetworkException
     * @throws SocialAccountNotFoundException
     * @throws SocialAccountNeedsReconnectException
     * @throws SocialPostNotFoundException
     * @throws SocialPostRefusedException
     * @throws SocialPostTooLongException
     * @throws SocialTokenScopeMissingException
     * @throws SocialCredentialsRejectedException
     * @throws SocialNetworkThrottledException
     * @throws SocialNetworkUnreachableException
     */
    public function respond(
        User $user,
        ResponseTargetModel $target,
        ComposerKind $kind,
        PublicationModel $publication,
    ): PublishedPostModel {
        self::guardResponseKind($kind);
        $post = $this->allowedTarget($user, $target, $kind);
        $response = self::buildResponse($publication, $kind, $post);
        if (ComposerKind::Reply === $kind) {
            $response = $response->withThread($this->buildThread($target->entry));
        }
        $published = $this->writing->publish($post->account, $response);
        $this->forgetWhatChanged($user, $target->entry);
        if (ComposerKind::Quote === $kind && null === $target->address) {
            $this->shares->record($user, $target->entry);
        }

        return self::withOwnComment($published, $post->account);
    }

    /** @throws SocialPostRefusedException */
    private static function guardResponseKind(ComposerKind $kind): void
    {
        if (!$kind->isResponse()) {
            throw new SocialPostRefusedException('Only a reply or a quote answers a post.');
        }
    }

    private static function buildResponse(
        PublicationModel $publication,
        ComposerKind $kind,
        SocialPostModel $post,
    ): PublicationModel {
        return ComposerKind::Quote === $kind
            ? $publication->withEmbed(new QuotedPostEmbedModel($post))
            : $publication->withReplyTo($post);
    }

    private function buildThread(Entry $entry): EntryThreadModel
    {
        return new EntryThreadModel(
            $this->postAddresses->findPost($entry)?->address,
            $entry->getAuthor()->getProfileUrl(),
        );
    }

    private static function withOwnComment(PublishedPostModel $published, SocialAccount $account): PublishedPostModel
    {
        if (null === $published->comment) {
            return $published;
        }

        return $published->withComment(OwnReplies::marked([$published->comment], [$account])[0]);
    }

    /** @throws SocialPostRefusedException when the author does not allow this kind of response to the post */
    private function allowedTarget(User $user, ResponseTargetModel $target, ComposerKind $kind): SocialPostModel
    {
        $post = $this->targets->find($user, $target);
        if (!$kind->isAllowedBy($post->postContext)) {
            throw new SocialPostRefusedException(sprintf('The author does not allow a %s of this post.', $kind->value));
        }

        return $post;
    }

    private function forgetWhatChanged(User $user, Entry $entry): void
    {
        $this->countsCache->forget($entry);
        $this->comments->forget($user, $entry);
    }
}
