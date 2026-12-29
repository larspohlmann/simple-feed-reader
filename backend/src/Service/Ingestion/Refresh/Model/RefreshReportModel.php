<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class RefreshReportModel implements VerdictReportInterface
{
    public const string STATUS_ABORTED = 'aborted';

    public const string STATUS_PARTIAL = 'partial';

    public const string STATUS_COMPLETED = 'completed';

    /** The global refresh lock was held, or another pass held every due feed: NO slice ran, every counter is zero. */
    public const string STATUS_BUSY = 'busy';

    private function __construct(
        public string $status,
        public int $total,
        public int $fetched,
        public int $notModified,
        public int $failed,
        /** Feeds the site rationed. Not failures: they are healthy and will be asked again shortly. */
        public int $throttled,
        public int $skippedForBudget,
        public int $remaining,
        public int $pruned,
    ) {
    }

    public static function busy(): self
    {
        return new self(self::STATUS_BUSY, 0, 0, 0, 0, 0, 0, 0, 0);
    }

    public static function finished(
        int $total,
        int $fetched,
        int $notModified,
        int $failed,
        int $throttled,
        int $skippedForBudget,
        int $remaining,
        int $pruned,
    ): self {
        return new self(
            $remaining > 0 ? self::STATUS_PARTIAL : self::STATUS_COMPLETED,
            $total,
            $fetched,
            $notModified,
            $failed,
            $throttled,
            $skippedForBudget,
            $remaining,
            $pruned,
        );
    }

    /**
     * Persistence failed and the EntityManager can no longer be trusted. $remaining is a lower bound from the batch
     * (the failing feed plus the ones never attempted), since querying would need that same EntityManager.
     */
    public static function aborted(
        int $total,
        int $fetched,
        int $notModified,
        int $failed,
        int $throttled,
        int $remaining,
    ): self {
        return new self(self::STATUS_ABORTED, $total, $fetched, $notModified, $failed, $throttled, 0, $remaining, 0);
    }

    /** Feeds whose turn ended. Those the budget deferred are absent on purpose: `remaining` still counts them. */
    public function handled(): int
    {
        return $this->fetched + $this->notModified + $this->failed + $this->throttled;
    }

    /** This report followed by a later pass, which retries what this one deferred; a busy pass ran nothing. */
    #[\NoDiscard]
    public function plus(self $later): self
    {
        if ($later->isBusy()) {
            return $this;
        }

        return new self(
            $later->status,
            $this->total - $this->skippedForBudget + $later->total,
            $this->fetched + $later->fetched,
            $this->notModified + $later->notModified,
            $this->failed + $later->failed,
            $this->throttled + $later->throttled,
            $later->skippedForBudget,
            $later->remaining,
            $this->pruned + $later->pruned,
        );
    }

    /**
     * Whether persistence failed and the shared EntityManager is closed. A caller sharing it with other work in the
     * same request (MaintenanceTick, with the recommendation sweep) checks this before touching it again.
     */
    public function isAborted(): bool
    {
        return self::STATUS_ABORTED === $this->status;
    }

    public function isBusy(): bool
    {
        return self::STATUS_BUSY === $this->status;
    }

    /**
     * @return array{status: string, total: int, fetched: int, notModified: int,
     *     failed: int, throttled: int, skippedForBudget: int, remaining: int, pruned: int}
     */
    public function toLogContext(): array
    {
        return [
            'status' => $this->status,
            'total' => $this->total,
            'fetched' => $this->fetched,
            'notModified' => $this->notModified,
            'failed' => $this->failed,
            'throttled' => $this->throttled,
            'skippedForBudget' => $this->skippedForBudget,
            'remaining' => $this->remaining,
            'pruned' => $this->pruned,
        ];
    }

    public function runVerdict(): RunVerdict
    {
        if ($this->isAborted()) {
            return RunVerdict::Failed;
        }
        if ($this->isBusy()) {
            return RunVerdict::Worked;
        }

        return RunVerdict::fromWorkDone($this->handled());
    }
}
