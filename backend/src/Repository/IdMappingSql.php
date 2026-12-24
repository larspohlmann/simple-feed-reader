<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\ParameterType;

/** An SQL CASE that turns the id in a column into the id mapped to it, with its named parameters. */
final readonly class IdMappingSql
{
    /** @param array<string, int> $parameters */
    private function __construct(public string $expression, public array $parameters)
    {
    }

    /** @param non-empty-array<int, int> $mappedIdById */
    public static function build(string $column, array $mappedIdById): self
    {
        $arms = [];
        $parameters = [];
        foreach ($mappedIdById as $id => $mappedId) {
            $index = \count($arms);
            $arms[] = sprintf('WHEN :id%1$d THEN :mappedId%1$d', $index);
            $parameters['id' . $index] = $id;
            $parameters['mappedId' . $index] = $mappedId;
        }

        return new self(sprintf('CASE %s %s END', $column, implode(' ', $arms)), $parameters);
    }

    /** @return array<string, ParameterType> bound as text, a mapped id would find no index on MySQL */
    public function buildTypes(): array
    {
        return array_fill_keys(array_keys($this->parameters), ParameterType::INTEGER);
    }
}
