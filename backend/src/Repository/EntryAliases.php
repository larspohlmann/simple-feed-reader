<?php

declare(strict_types=1);

namespace App\Repository;

/** The DQL aliases a scope rule reads, so one rule serves the list, its duplicate-collapse join and the unread counts. */
final readonly class EntryAliases
{
    public function __construct(
        public string $entry,
        public string $state,
        public string $share,
        public string $subscription,
        public string $networkFeed,
    ) {
    }

    public static function primary(): self
    {
        return new self('e', 'es', 'esh', 's', 'nf');
    }

    /** The query's own entries, not the copies a subquery compares them with. */
    public function isPrimary(): bool
    {
        return $this->entry === self::primary()->entry;
    }

    public static function collapse(): self
    {
        return new self('e2', 'es2', 'esh2', 's2', 'nf2');
    }

    public static function itemCollapse(): self
    {
        return new self('e3', 'es3', 'esh3', 's3', 'nf3');
    }

    public static function crossPostCollapse(): self
    {
        return new self('e4', 'es4', 'esh4', 's4', 'nf4');
    }

    public static function articleCollapse(): self
    {
        return new self('e5', 'es5', 'esh5', 's5', 'nf5');
    }

    #[\NoDiscard]
    public function withPrefix(string $prefix): self
    {
        return new self(
            self::buildPrefixed($prefix, $this->entry),
            self::buildPrefixed($prefix, $this->state),
            self::buildPrefixed($prefix, $this->share),
            self::buildPrefixed($prefix, $this->subscription),
            self::buildPrefixed($prefix, $this->networkFeed),
        );
    }

    public static function buildPrefixed(string $prefix, string $alias): string
    {
        return $prefix === '' ? $alias : $prefix . ucfirst($alias);
    }

    public function subscriptionKey(): string
    {
        return $this->subscription . '.id';
    }

    public function networkKey(): string
    {
        return $this->networkFeed . '.network';
    }
}
