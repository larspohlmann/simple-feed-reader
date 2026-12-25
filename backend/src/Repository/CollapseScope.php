<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\ORM\QueryBuilder;

final readonly class CollapseScope
{
    /**
     * @param \Closure(QueryBuilder, EntryAliases): void $copies
     * @param \Closure(QueryBuilder, EntryAliases): void $crossPosts
     */
    private function __construct(
        public \Closure $copies,
        public \Closure $crossPosts,
        public bool $foldsArticles = false,
    ) {
    }

    /**
     * @param callable(QueryBuilder, EntryAliases): void $applyScope
     */
    public static function fromScope(callable $applyScope): self
    {
        $scope = $applyScope(...);

        return new self($scope, $scope);
    }

    /**
     * @param callable(QueryBuilder, EntryAliases): void $applyCopyScope
     * @param callable(QueryBuilder, EntryAliases): void $applyCrossPostScope
     */
    public static function fromScopes(callable $applyCopyScope, callable $applyCrossPostScope): self
    {
        return new self($applyCopyScope(...), $applyCrossPostScope(...));
    }

    /** @param \Closure(QueryBuilder, EntryAliases): void $applyCondition what a post must also meet to hide another */
    #[\NoDiscard]
    public function withCondition(\Closure $applyCondition): self
    {
        $narrow = static fn (\Closure $applyScope): \Closure => static function (
            QueryBuilder $qb,
            EntryAliases $aliases,
        ) use (
            $applyScope,
            $applyCondition,
        ): void {
            $applyScope($qb, $aliases);
            $applyCondition($qb, $aliases);
        };

        return clone($this, ['copies' => $narrow($this->copies), 'crossPosts' => $narrow($this->crossPosts)]);
    }

    #[\NoDiscard]
    public function withArticleFold(): self
    {
        return clone($this, ['foldsArticles' => true]);
    }
}
