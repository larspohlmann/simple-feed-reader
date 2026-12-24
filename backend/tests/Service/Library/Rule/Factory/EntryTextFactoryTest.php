<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Rule\Factory;

use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Service\Library\Rule\Factory\EntryTextFactory;
use App\Service\Library\Rule\Model\EntryTextModel;
use App\Service\Library\Rule\Model\MatchableEntryModel;
use App\Service\Library\Rule\Model\RuleModel;
use App\Tests\Support\AuthorHandlesWiring;
use PHPUnit\Framework\TestCase;

final class EntryTextFactoryTest extends TestCase
{
    public function testAccountRulesReadNeitherTitleNorSummary(): void
    {
        $text = $this->buildFor(RuleConditionKind::Account, 'someone');

        self::assertSame('', $text->title);
        self::assertSame('', $text->summary);
    }

    public function testTitleRulesReadTheTitleButNotTheSummary(): void
    {
        $text = $this->buildFor(RuleConditionKind::Title, 'storm');

        self::assertSame('big storm', $text->title);
        self::assertSame('', $text->summary);
    }

    public function testWordsRulesReadTitleAndSummary(): void
    {
        $text = $this->buildFor(RuleConditionKind::Words, 'storm');

        self::assertSame('big storm', $text->title);
        self::assertSame('some body', $text->summary);
    }

    public function testCategoryLabelsAreNormalisedForACategoryRule(): void
    {
        $text = $this->buildFor(RuleConditionKind::Category, 'sponsored', ['  Sponsored   Content ', 'Café']);

        self::assertSame(['sponsored content', 'café'], $text->categories);
    }

    public function testCategoryLabelsAreLeftOutWithoutACategoryRule(): void
    {
        $text = $this->buildFor(RuleConditionKind::Title, 'storm', ['  Sponsored   Content ', 'Café']);

        self::assertSame([], $text->categories);
    }

    /** @param list<string> $categoryLabels */
    private function buildFor(RuleConditionKind $kind, string $needle, array $categoryLabels = []): EntryTextModel
    {
        return new EntryTextFactory(AuthorHandlesWiring::build())->buildForRules(
            new MatchableEntryModel(1, 1, 'Big Storm', '<p>Some body</p>', null, null),
            [new RuleModel(1, 1, RuleAction::Mute, $kind, $needle, null)],
            $categoryLabels,
        );
    }
}
