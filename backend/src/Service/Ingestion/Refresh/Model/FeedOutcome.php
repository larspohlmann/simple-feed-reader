<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh\Model;

enum FeedOutcome
{
    case Fetched;
    case NotModified;
    case Failed;
    /** The site is rationing requests; the feed is healthy and will be asked again shortly. */
    case Throttled;
    /** Persistence failed and the feed was postponed; the pass's other feeds are detached, so the run must stop. */
    case Aborted;

    /**
     * Whether the feed answered with something to show. Only those earn a favicon lookup: for any other, a homepage
     * round trip goes to a feed that may never recover, or to a host that just asked for fewer requests.
     */
    public function broughtContent(): bool
    {
        return self::Fetched === $this || self::NotModified === $this;
    }
}
