<?php

declare(strict_types=1);

namespace App\Tests\Dto\MutedTerm;

use App\Dto\MutedTerm\MutedTermFeedsRequest;
use App\Dto\MutedTerm\MutedTermRequest;
use App\Service\Library\Subscription\SubscriptionService;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class MutedTermFeedsRequestTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testAsManyFeedsAsAnyBulkRequestAreValid(): void
    {
        $atTheCeiling = new MutedTermFeedsRequest(false, range(1, SubscriptionService::MAX_BULK_REQUEST_IDS));
        $overTheCeiling = new MutedTermFeedsRequest(false, range(1, SubscriptionService::MAX_BULK_REQUEST_IDS + 1));

        self::assertCount(0, $this->validator()->validate($atTheCeiling));
        $this->assertOneViolationOnTheIds($this->validator()->validate($overTheCeiling));
    }

    public function testANewRuleTakesNoMoreFeedsThanAChange(): void
    {
        $overTheCeiling = range(1, SubscriptionService::MAX_BULK_REQUEST_IDS + 1);
        $request = new MutedTermRequest('words', 'Bayern', false, $overTheCeiling);

        $this->assertOneViolationOnTheIds($this->validator()->validate($request));
    }

    /** @param class-string $requestClass */
    #[DataProvider('requestsNamingFeeds')]
    public function testAnIdMustBeAPositiveInteger(string $requestClass): void
    {
        self::assertCount(1, $this->validator()->validatePropertyValue($requestClass, 'subscriptionIds', ['7']));
        self::assertCount(1, $this->validator()->validatePropertyValue($requestClass, 'subscriptionIds', [0]));
    }

    /** @return iterable<string, array{class-string}> */
    public static function requestsNamingFeeds(): iterable
    {
        yield 'change' => [MutedTermFeedsRequest::class];
        yield 'create' => [MutedTermRequest::class];
    }

    private function assertOneViolationOnTheIds(ConstraintViolationListInterface $violations): void
    {
        self::assertCount(1, $violations);
        self::assertSame('subscriptionIds', $violations->get(0)->getPropertyPath());
    }

    private function validator(): ValidatorInterface
    {
        $validator = self::getContainer()->get(ValidatorInterface::class);
        self::assertInstanceOf(ValidatorInterface::class, $validator);

        return $validator;
    }
}
