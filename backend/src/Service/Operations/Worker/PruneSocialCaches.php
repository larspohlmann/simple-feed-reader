<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Social\Media\StagedVideoStore;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/** Neither a filesystem pool nor the video directory drops what has expired by itself. */
#[AsPeriodicTask(frequency: '1 hour', schedule: 'worker')]
final readonly class PruneSocialCaches
{
    /** @var array<string, CacheItemPoolInterface> */
    private array $pools;

    public function __construct(
        #[Target('social.staged_media.cache')]
        CacheItemPoolInterface $stagedMedia,
        #[Target('social.bluesky_post_keys.cache')]
        CacheItemPoolInterface $blueskyPostKeys,
        #[Target('social.mastodon_instance.cache')]
        CacheItemPoolInterface $mastodonInstances,
        #[Target('social.media_uploads.cache')]
        CacheItemPoolInterface $mediaUploads,
        private StagedVideoStore $stagedVideos,
        private LoggerInterface $logger,
    ) {
        $this->pools = [
            'social.staged_media.cache' => $stagedMedia,
            'social.bluesky_post_keys.cache' => $blueskyPostKeys,
            'social.mastodon_instance.cache' => $mastodonInstances,
            'social.media_uploads.cache' => $mediaUploads,
        ];
    }

    public function __invoke(): VerdictReportInterface
    {
        $pruned = 0;
        $failed = false;
        foreach ($this->pools as $name => $pool) {
            if (!$pool instanceof PruneableInterface) {
                continue;
            }
            if (!$pool->prune()) {
                $this->logger->warning('Social cache pool not pruned', ['pool' => $name]);
                $failed = true;
                continue;
            }
            ++$pruned;
        }
        try {
            $pruned += $this->stagedVideos->pruneExpired();
        } catch (IOExceptionInterface $exception) {
            $this->logger->warning('Social videos not pruned', ['exception' => $exception]);
            $failed = true;
        }

        return $failed ? RunVerdict::Failed : RunVerdict::fromWorkDone($pruned);
    }
}
