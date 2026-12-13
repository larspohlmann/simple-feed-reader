<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\SocialAccount;
use App\Service\Social\Social\Model\PostDeletion;
use App\Service\Social\Social\Model\SocialPostModel;
use App\Service\Social\Social\PostDeleter\PostDeleterInterface;
use App\Service\Social\Social\PostResolver\PostResolverInterface;

/** A Lemmy that resolves every address to one post or comment and records the id each delete names. */
final class RecordingLemmyNetwork implements PostResolverInterface, PostDeleterInterface
{
    /** @var list<string> */
    public array $calls = [];

    public function __construct(private readonly SocialPostModel $resolved)
    {
    }

    public function resolve(SocialAccount $account, string $address): SocialPostModel
    {
        $this->calls[] = 'resolve ' . $address;

        return $this->resolved;
    }

    public function delete(SocialAccount $account, string $postId): PostDeletion
    {
        $this->calls[] = 'delete ' . $postId;

        return PostDeletion::Deleted;
    }
}
