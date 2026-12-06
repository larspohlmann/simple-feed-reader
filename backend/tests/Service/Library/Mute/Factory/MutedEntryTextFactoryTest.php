<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute\Factory;

use App\Enum\MutedTermKind;
use App\Service\Library\Mute\Factory\MutedEntryTextFactory;
use App\Service\Library\Mute\Model\MatchableEntryModel;
use App\Service\Library\Mute\Model\MutedEntryTextModel;
use App\Service\Library\Mute\Model\MutedTermModel;
use App\Tests\Support\AuthorHandlesWiring;
use PHPUnit\Framework\TestCase;

final class MutedEntryTextFactoryTest extends TestCase
{
    public function testAccountTermsReadNeitherTitleNorSummary(): void
    {
        $text = $this->buildFor(MutedTermKind::Account, 'someone');

        self::assertSame('', $text->title);
        self::assertSame('', $text->summary);
    }

    public function testTitleTermsReadTheTitleButNotTheSummary(): void
    {
        $text = $this->buildFor(MutedTermKind::Title, 'storm');

        self::assertSame('big storm', $text->title);
        self::assertSame('', $text->summary);
    }

    public function testWordsTermsReadTitleAndSummary(): void
    {
        $text = $this->buildFor(MutedTermKind::Words, 'storm');

        self::assertSame('big storm', $text->title);
        self::assertSame('some body', $text->summary);
    }

    public function testCategoryLabelsAreNormalisedForACategoryTerm(): void
    {
        $text = $this->buildFor(MutedTermKind::Category, 'sponsored', ['  Sponsored   Content ', 'Café']);

        self::assertSame(['sponsored content', 'café'], $text->categories);
    }

    public function testCategoryLabelsAreLeftOutWithoutACategoryTerm(): void
    {
        $text = $this->buildFor(MutedTermKind::Title, 'storm', ['  Sponsored   Content ', 'Café']);

        self::assertSame([], $text->categories);
    }

    /** @param list<string> $categoryLabels */
    private function buildFor(MutedTermKind $kind, string $needle, array $categoryLabels = []): MutedEntryTextModel
    {
        $factory = new MutedEntryTextFactory(AuthorHandlesWiring::build());

        return $factory->buildForTerms(
            new MatchableEntryModel(1, 'Big Storm', '<p>Some body</p>', null, null),
            [new MutedTermModel(1, 1, $kind, $needle)],
            $categoryLabels,
        );
    }
}
