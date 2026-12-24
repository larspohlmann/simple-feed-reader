<?php

declare(strict_types=1);

namespace App\Tests\Dto\Rule;

use App\Dto\Rule\RuleActionRequest;
use App\Dto\Rule\RuleRequest;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Service\Library\Subscription\SubscriptionService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class RuleRequestTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testAsManyFeedsAsAnyBulkRequestAreValid(): void
    {
        $ceiling = SubscriptionService::MAX_BULK_REQUEST_IDS;

        self::assertCount(0, $this->validator()->validate($this->buildRequest(range(1, $ceiling))));
        $violations = $this->validator()->validate($this->buildRequest(range(1, $ceiling + 1)));
        self::assertCount(1, $violations);
        self::assertSame('subscriptionIds', $violations->get(0)->getPropertyPath());
    }

    public function testAnIdMustBeAPositiveInteger(): void
    {
        foreach (['7', 0] as $id) {
            $violations = $this->validator()->validatePropertyValue(RuleRequest::class, 'subscriptionIds', [$id]);

            self::assertCount(1, $violations);
        }
    }

    public function testItNamesTheRuleAndItsFeeds(): void
    {
        $request = new RuleRequest(
            RuleConditionKind::Title,
            ' climate* ',
            false,
            new RuleActionRequest(RuleAction::Label, 2),
            [7, 9],
        );

        $definition = $request->toDefinition();
        self::assertSame(RuleConditionKind::Title, $definition->condition->kind);
        self::assertSame('climate*', $definition->condition->term);
        self::assertSame(RuleAction::Label, $definition->action);
        self::assertSame(2, $definition->labelId);
        self::assertFalse($request->toFeeds()->allFeeds);
        self::assertSame([7, 9], $request->toFeeds()->subscriptionIds);
    }

    /** @param list<int> $subscriptionIds */
    private function buildRequest(array $subscriptionIds): RuleRequest
    {
        return new RuleRequest(
            RuleConditionKind::Words,
            'Bayern',
            false,
            new RuleActionRequest(RuleAction::Mute),
            $subscriptionIds,
        );
    }

    private function validator(): ValidatorInterface
    {
        $validator = self::getContainer()->get(ValidatorInterface::class);
        self::assertInstanceOf(ValidatorInterface::class, $validator);

        return $validator;
    }
}
