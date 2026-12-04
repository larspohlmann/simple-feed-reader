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

    private function buildFor(MutedTermKind $kind, string $needle): MutedEntryTextModel
    {
        $factory = new MutedEntryTextFactory(AuthorHandlesWiring::build());

        return $factory->buildForTerms(
            new MatchableEntryModel(1, 'Big Storm', '<p>Some body</p>', null, null),
            [new MutedTermModel(1, 1, $kind, $needle)],
        );
    }
}
