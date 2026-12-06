<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

/** Every distinct plan a statement showed, each with the largest rows estimates seen for it. */
final readonly class BaselineEntry
{
    private const int SQL_HEAD_LENGTH = 200;

    /** @param list<StatementPlan> $variants sorted by identity, one per identity */
    public function __construct(
        public string $origin,
        public string $sqlHead,
        public array $variants,
    ) {
    }

    public static function fromStatement(string $origin, string $fingerprint, StatementPlan $plan): self
    {
        $sqlHead = mb_strlen($fingerprint) > self::SQL_HEAD_LENGTH
            ? mb_substr($fingerprint, 0, self::SQL_HEAD_LENGTH - 1) . '…'
            : $fingerprint;

        return new self($origin, $sqlHead, [$plan]);
    }

    #[\NoDiscard]
    public function withVariant(StatementPlan $plan): self
    {
        $variants = [];
        foreach ($this->variants as $variant) {
            $variants[$variant->identity()] = $variant;
        }
        $known = $variants[$plan->identity()] ?? null;
        $variants[$plan->identity()] = $known === null ? $plan : $known->withLargerRows($plan);
        ksort($variants);

        return clone($this, ['variants' => array_values($variants)]);
    }

    #[\NoDiscard]
    public function withEntry(self $other): self
    {
        $merged = $this;
        foreach ($other->variants as $variant) {
            $merged = $merged->withVariant($variant);
        }

        return $merged;
    }

    public function findVariant(StatementPlan $plan): ?StatementPlan
    {
        foreach ($this->variants as $variant) {
            if ($variant->identity() === $plan->identity()) {
                return $variant;
            }
        }

        return null;
    }

    /** @return array{origin: string, sql: string, variants: list<array{tables: list<string>, usingFilesort: bool, usingTemporaryTable: bool}>} */
    public function toArray(): array
    {
        return [
            'origin' => $this->origin,
            'sql' => $this->sqlHead,
            'variants' => array_map(self::variantToArray(...), $this->variants),
        ];
    }

    /** @param array{origin: string, sql: string, variants: list<array{tables: list<string>, usingFilesort: bool, usingTemporaryTable: bool}>} $entry */
    public static function fromArray(array $entry): self
    {
        return new self($entry['origin'], $entry['sql'], array_map(self::variantFromArray(...), $entry['variants']));
    }

    /** @return array{tables: list<string>, usingFilesort: bool, usingTemporaryTable: bool} */
    private static function variantToArray(StatementPlan $plan): array
    {
        $tables = array_map(static fn (TablePlan $table): string => $table->toBaselineLine(), $plan->tables);

        return [
            'tables' => $tables,
            'usingFilesort' => $plan->usingFilesort,
            'usingTemporaryTable' => $plan->usingTemporaryTable,
        ];
    }

    /** @param array{tables: list<string>, usingFilesort: bool, usingTemporaryTable: bool} $variant */
    private static function variantFromArray(array $variant): StatementPlan
    {
        $tables = array_map(TablePlan::fromBaselineLine(...), $variant['tables']);

        return new StatementPlan($tables, $variant['usingFilesort'], $variant['usingTemporaryTable']);
    }
}
