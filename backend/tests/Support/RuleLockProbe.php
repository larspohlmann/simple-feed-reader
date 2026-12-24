<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Rule;
use App\Service\Library\Rule\RuleLock;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Symfony\Component\Lock\LockFactory;

/** A Doctrine listener that tries the rule's lock, as another process would, at each read of the rule and each flush. */
final class RuleLockProbe
{
    /** @var list<bool> */
    private array $freeAtReads = [];

    /** @var list<bool> */
    private array $freeAtFlushes = [];

    public function __construct(private readonly LockFactory $locks, private readonly int $ruleId)
    {
    }

    public function postLoad(PostLoadEventArgs $event): void
    {
        $loaded = $event->getObject();
        if ($loaded instanceof Rule && $loaded->requireId() === $this->ruleId) {
            $this->freeAtReads[] = $this->isFree();
        }
    }

    public function onFlush(): void
    {
        $this->freeAtFlushes[] = $this->isFree();
    }

    public function isFree(): bool
    {
        $lock = $this->locks->createLock(RuleLock::buildName($this->ruleId));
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
