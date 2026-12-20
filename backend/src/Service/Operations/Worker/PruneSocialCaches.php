<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/** A filesystem pool never drops an expired item by itself, so staged images and post keys would pile up. */
#[AsPeriodicTask(frequency: '1 hour', schedule: 'worker')]
final readonly class PruneSocialCaches
{
    /** @var list<CacheItemPoolInterface> */
    private array $pools;

    public function __construct(
        #[Target('social.staged_media.cache')]
        CacheItemPoolInterface $stagedMedia,
        #[Target('social.bluesky_post_keys.cache')]
        CacheItemPoolInterface $blueskyPostKeys,
    ) {
        $this->pools = [$stagedMedia, $blueskyPostKeys];
    }

    public function __invoke(): VerdictReportInterface
    {
        $pruned = 0;
        $failed = false;
        foreach ($this->pools as $pool) {
            if (!$pool instanceof PruneableInterface) {
                continue;
            }
            $pool->prune() ? ++$pruned : $failed = true;
        }

        return $failed ? RunVerdict::Failed : RunVerdict::fromWorkDone($pruned);
    }
}
