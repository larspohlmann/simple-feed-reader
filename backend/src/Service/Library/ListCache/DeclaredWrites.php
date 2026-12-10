<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Symfony\Contracts\Service\ResetInterface;

final class DeclaredWrites implements ResetInterface
{
    private ListCacheWriteEffect $declaredEffect = ListCacheWriteEffect::Undeclared;

    private bool $hasReaderTableWrite = false;

    private bool $hasStaleViews = false;

    public function recordDeclaredEffect(ListCacheWriteEffect $effect): void
    {
        $this->declaredEffect = $effect;
    }

    public function readDeclaredEffect(): ListCacheWriteEffect
    {
        return $this->declaredEffect;
    }

    /** Once the response has recorded the request's writes, a later write counts as undeclared. */
    public function markDecided(): void
    {
        $this->declaredEffect = ListCacheWriteEffect::Undeclared;
    }

    public function recordReaderTableWrite(): void
    {
        $this->hasReaderTableWrite = true;
    }

    public function hasReaderTableWrite(): bool
    {
        return $this->hasReaderTableWrite;
    }

    public function hasUndecidedReaderTableWrite(): bool
    {
        return $this->hasReaderTableWrite && $this->declaredEffect !== ListCacheWriteEffect::Undeclared;
    }

    public function recordStaleViews(): void
    {
        $this->hasStaleViews = true;
    }

    public function hasStaleViews(): bool
    {
        return $this->hasStaleViews;
    }

    public function reset(): void
    {
        $this->declaredEffect = ListCacheWriteEffect::Undeclared;
        $this->hasReaderTableWrite = false;
        $this->hasStaleViews = false;
    }
}
