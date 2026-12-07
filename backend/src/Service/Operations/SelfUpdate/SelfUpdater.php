<?php

declare(strict_types=1);

namespace App\Service\Operations\SelfUpdate;

use App\Service\Operations\Redis\Model\RedisChoice;
use App\Service\Operations\Redis\RedisInstallation;
use App\Service\Operations\SelfUpdate\Exception\NoUpdateAvailableException;
use App\Service\Operations\SelfUpdate\Exception\RedisAlreadyDecidedException;
use App\Service\Operations\SelfUpdate\Exception\UpdateInProgressException;
use App\Service\Operations\SelfUpdate\Exception\UpdaterUnavailableException;
use App\Service\Operations\SelfUpdate\Model\RedisDecision;
use App\Service\Operations\SelfUpdate\Model\SelfUpdatePhase;
use App\Service\Operations\SelfUpdate\Model\SelfUpdateStatusModel;
use App\Service\Operations\SelfUpdate\Model\UpdateRequestKind;
use App\Service\Operations\SelfUpdate\Model\UpdateRequestModel;
use App\Service\Operations\SelfUpdate\Model\UpdateRunModel;
use App\Service\Operations\SelfUpdate\UpdateStateStore\UpdateStateStoreInterface;
use App\Service\Operations\Version\VersionReporter;
use Psr\Clock\ClockInterface;

final readonly class SelfUpdater
{
    private const int HEARTBEAT_FRESH_SECONDS = 90;

    public function __construct(
        private UpdateStateStoreInterface $state,
        private VersionReporter $versions,
        private ClockInterface $clock,
        private RedisInstallation $redis,
    ) {
    }

    public function status(): SelfUpdateStatusModel
    {
        $pendingRequestId = $this->state->pendingRequestId();
        $currentRun = $this->currentRun($pendingRequestId);

        return new SelfUpdateStatusModel(
            $this->updaterPresent(),
            self::phase($currentRun, $pendingRequestId),
            $currentRun,
            null === $currentRun ? '' : $this->state->logTail(),
            $this->redis->choice(),
        );
    }

    public function request(string $requestedBy, ?RedisDecision $redis): void
    {
        $this->requireIdleUpdater();
        if (!$this->versions->report()->updateAvailable) {
            throw new NoUpdateAvailableException('This install already runs the latest release.');
        }

        $this->saveRequest($requestedBy, UpdateRequestKind::Update, $redis);
    }

    public function requestConfiguration(string $requestedBy, RedisDecision $redis): void
    {
        $this->requireIdleUpdater();
        if (RedisChoice::Undecided !== $this->redis->choice()) {
            throw new RedisAlreadyDecidedException('Redis was already decided for this install.');
        }

        $this->saveRequest($requestedBy, UpdateRequestKind::Configure, $redis);
    }

    private function requireIdleUpdater(): void
    {
        if (!$this->updaterPresent()) {
            throw new UpdaterUnavailableException('No updater container is running.');
        }
        $pendingRequestId = $this->state->pendingRequestId();
        if (self::phase($this->currentRun($pendingRequestId), $pendingRequestId)->isUnderway()) {
            throw new UpdateInProgressException('An update is already under way.');
        }
    }

    private function saveRequest(string $requestedBy, UpdateRequestKind $kind, ?RedisDecision $redis): void
    {
        $this->state->saveRequest(
            new UpdateRequestModel(bin2hex(random_bytes(8)), $requestedBy, $this->clock->now(), $kind, $redis),
        );
    }

    private function updaterPresent(): bool
    {
        $heartbeat = $this->state->findHeartbeat();

        return null !== $heartbeat
            && $this->clock->now()->getTimestamp() - $heartbeat->getTimestamp() <= self::HEARTBEAT_FRESH_SECONDS;
    }

    private function currentRun(?string $pendingRequestId): ?UpdateRunModel
    {
        $lastRun = $this->state->lastRun();

        return null === $pendingRequestId || $pendingRequestId === $lastRun?->requestId ? $lastRun : null;
    }

    private static function phase(?UpdateRunModel $currentRun, ?string $pendingRequestId): SelfUpdatePhase
    {
        return $currentRun->phase ?? (null === $pendingRequestId ? SelfUpdatePhase::Idle : SelfUpdatePhase::Requested);
    }
}
