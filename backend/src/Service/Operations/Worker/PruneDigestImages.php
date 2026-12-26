<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/** A filesystem pool does not drop what has expired by itself. */
#[AsPeriodicTask(frequency: '1 day', schedule: 'worker')]
final readonly class PruneDigestImages
{
    public function __construct(
        #[Target('digest.image.cache')]
        private CacheItemPoolInterface $digestImages,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): RunVerdict
    {
        if (!$this->digestImages instanceof PruneableInterface) {
            return RunVerdict::NothingDue;
        }
        if (!$this->digestImages->prune()) {
            $this->logger->warning('Digest images not pruned', ['pool' => 'digest.image.cache']);

            return RunVerdict::Failed;
        }

        return RunVerdict::Worked;
    }
}
