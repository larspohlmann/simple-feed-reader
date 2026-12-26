<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Rule;

use App\Enum\RuleConditionKind;
use App\Repository\Exception\RecordNotFoundException;
use App\Service\Library\Rule\RuleDigestInclusion;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\ReloadsEntities;
use App\Tests\Support\SeedsUsers;
use PHPUnit\Framework\Attributes\DataProvider;

final class RuleDigestInclusionTest extends DbTestCase
{
    use MutesEntries;
    use ReloadsEntities;
    use SeedsUsers;

    #[DataProvider('switchPositions')]
    public function testChangeStoresTheSwitchEvenWhenItAlreadyStandsThere(bool $includeInDigest): void
    {
        $reader = $this->user('reader@example.com');
        $rule = $this->persistRule($reader, RuleConditionKind::Words, 'election');

        $this->inclusion()->change($reader->requireId(), $rule->requireId(), $includeInDigest);
        $this->inclusion()->change($reader->requireId(), $rule->requireId(), $includeInDigest);

        self::assertSame($includeInDigest, $this->reload($rule)->isIncludeInDigest());
    }

    /** @return iterable<string, array{bool}> */
    public static function switchPositions(): iterable
    {
        yield 'on' => [true];
        yield 'off' => [false];
    }

    public function testChangeTakesARuleOutAgain(): void
    {
        $reader = $this->user('reader@example.com');
        $rule = $this->persistRule($reader, RuleConditionKind::Words, 'election');
        $this->inclusion()->change($reader->requireId(), $rule->requireId(), true);

        $this->inclusion()->change($reader->requireId(), $rule->requireId(), false);

        self::assertFalse($this->reload($rule)->isIncludeInDigest());
    }

    #[DataProvider('switchPositions')]
    public function testAChoiceIsStoredWithTheRule(bool $includeInDigest): void
    {
        $rule = $this->persistRule($this->user('reader@example.com'), RuleConditionKind::Words, 'election');

        $this->inclusion()->applyChoice($rule, $includeInDigest);

        self::assertSame($includeInDigest, $rule->isIncludeInDigest());
        self::assertSame($includeInDigest, $this->reload($rule)->isIncludeInDigest());
    }

    public function testNoChoiceKeepsTheSwitch(): void
    {
        $rule = $this->persistRule($this->user('reader@example.com'), RuleConditionKind::Words, 'election');
        $this->inclusion()->applyChoice($rule, true);

        $this->inclusion()->applyChoice($rule, null);

        self::assertTrue($this->reload($rule)->isIncludeInDigest());
    }

    public function testChangeRefusesAnotherReadersRuleAndLeavesIt(): void
    {
        $rule = $this->persistRule($this->user('owner@example.com'), RuleConditionKind::Words, 'election');
        $intruder = $this->user('intruder@example.com');

        try {
            $this->inclusion()->change($intruder->requireId(), $rule->requireId(), true);
            self::fail('Another reader changed the rule.');
        } catch (RecordNotFoundException) {
            self::assertFalse($this->reload($rule)->isIncludeInDigest());
        }
    }

    private function inclusion(): RuleDigestInclusion
    {
        $inclusion = self::getContainer()->get(RuleDigestInclusion::class);
        self::assertInstanceOf(RuleDigestInclusion::class, $inclusion);

        return $inclusion;
    }
}
