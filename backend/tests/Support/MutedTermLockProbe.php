<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\MutedTerm;
use App\Service\Library\Mute\MutedTermLock;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Symfony\Component\Lock\LockFactory;

/** A Doctrine listener that tries the term's lock, as another process would, at each read of the term and each flush. */
final class MutedTermLockProbe
{
    /** @var list<bool> */
    private array $freeAtReads = [];

    /** @var list<bool> */
    private array $freeAtFlushes = [];

    public function __construct(private readonly LockFactory $locks, private readonly int $termId)
    {
    }

    public function postLoad(PostLoadEventArgs $event): void
    {
        $loaded = $event->getObject();
        if ($loaded instanceof MutedTerm && $loaded->requireId() === $this->termId) {
            $this->freeAtReads[] = $this->isFree();
        }
    }

    public function onFlush(): void
    {
        $this->freeAtFlushes[] = $this->isFree();
    }

    public function isFree(): bool
    {
        $lock = $this->locks->createLock(MutedTermLock::buildName($this->termId));
        if (!$lock->acquire()) {
            return false;
        }
        $lock->release();

        return true;
    }

    /** @return list<bool> */
    public function freeAtReads(): array
    {
        return $this->freeAtReads;
    }

    /** @return list<bool> */
    public function freeAtFlushes(): array
    {
        return $this->freeAtFlushes;
    }
}
