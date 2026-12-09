<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;

// preRemove, not postRemove: Doctrine nulls the id once the row is deleted.
#[AsEntityListener(event: Events::preRemove, method: 'preRemove', entity: User::class)]
final readonly class ListCacheAccountRemovalListener
{
    public function __construct(private ListOpens $opens)
    {
    }

    public function preRemove(User $user): void
    {
        $this->opens->forgetUser($user->requireId());
    }
}
