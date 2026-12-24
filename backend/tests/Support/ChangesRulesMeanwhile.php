<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Entry;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Service\Library\Rule\Model\RuleDefinitionModel;
use App\Service\Library\Rule\Model\RuleFeedsModel;
use App\Service\Library\Rule\RuleBackfill;
use App\Service\Library\Rule\RuleEditor;
use App\Service\Library\Rule\RuleMatcher;

/** A post arrives while a reader changes the rule that matches it. For a kernel test case. */
trait ChangesRulesMeanwhile
{
    /** The change commits between the matching and the statement that contains $insert. */
    private function matchWhileTheRuleChanges(
        Entry $entry,
        Rule $rule,
        RuleDefinitionModel $definition,
        string $insert,
    ): void {
        $this->matchWhile(
            $entry,
            $insert,
            static fn (RuleEditor $editor) => $editor->change($rule, $definition, new RuleFeedsModel(true, [])),
        );
    }

    private function matchWhileTheRuleIsRestricted(
        Entry $entry,
        Rule $rule,
        Subscription $onlyFeed,
        string $insert,
    ): void {
        $this->matchWhile($entry, $insert, static fn (RuleEditor $editor) => $editor->change(
            $rule,
            RuleDefinitionModel::fromRule($rule),
            new RuleFeedsModel(false, [$onlyFeed->requireId()]),
        ));
    }

    /** @param \Closure(RuleEditor): void $change */
    private function matchWhile(Entry $entry, string $insert, \Closure $change): void
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $editor = self::getContainer()->get(RuleEditor::class);
        self::assertInstanceOf(RuleEditor::class, $editor);
        $matcher = self::getContainer()->get(RuleMatcher::class);
        self::assertInstanceOf(RuleMatcher::class, $matcher);
        $recorder->interruptBefore($insert, static fn () => $change($editor));

        self::assertCount(1, $matcher->matchArrived([$entry]));
    }

    private function finishBackfills(): void
    {
        $backfill = self::getContainer()->get(RuleBackfill::class);
        self::assertInstanceOf(RuleBackfill::class, $backfill);

        self::assertTrue($backfill->sweep(new \DateTimeImmutable('+1 minute'))->caughtUp);
    }
}
