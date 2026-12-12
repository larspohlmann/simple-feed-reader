<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Share\Model;

use App\Entity\LinkCardContent;
use App\Entity\SharedLink;
use App\Service\Social\Share\Model\ShareFetchPlanModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ShareFetchPlanModelTest extends TestCase
{
    private const string SELF = 'https://s.example/1';

    public function testEveryUrlAndPostedFormIsAFetch(): void
    {
        $plan = new ShareFetchPlanModel(['https://a.example/', 'https://b.example/'], ['https://a.example/' => 'x']);

        self::assertSame(3, $plan->fetches());
    }

    public function testAKnownUrlIsNoFetchAndLosesItsPostedForm(): void
    {
        $plan = new ShareFetchPlanModel(
            ['https://a.example/', 'https://b.example/'],
            ['https://a.example/' => 'https://a.example/?ref=x', 'https://b.example/' => 'https://b.example/?ref=y'],
        );

        $known = $plan->withKnown(['https://a.example/' => self::link()]);

        self::assertSame(2, $known->fetches());
        self::assertSame(['https://b.example/' => 'https://b.example/?ref=y'], $known->postedForms);
        self::assertSame(['https://a.example/', 'https://b.example/'], $known->urls);
        self::assertArrayHasKey('https://a.example/', $known->known);
    }

    public function testAnEntryOfNoPlannedUrlIsNotKnown(): void
    {
        $plan = new ShareFetchPlanModel(['https://a.example/']);

        $known = $plan->withKnown(['https://other.example/' => self::link()]);

        self::assertSame([], $known->known);
        self::assertSame(1, $known->fetches());
    }

    public function testDroppingTheChecksKeepsTheKnownLinks(): void
    {
        $plan = new ShareFetchPlanModel(['https://a.example/', 'https://b.example/'], ['https://b.example/' => 'y'])
            ->withKnown(['https://a.example/' => self::link()]);

        self::assertSame(1, $plan->withoutChecks()->fetches());
        self::assertArrayHasKey('https://a.example/', $plan->withoutChecks()->known);
    }

    #[DataProvider('selfLinkCosts')]
    public function testASelfLinkCostsItsObjectAndItsPageUnlessAFallbackStandsInForThePage(
        bool $withFallback,
        int $fetches,
    ): void {
        $plan = self::selfLinkPlan();

        self::assertSame(
            $fetches,
            ($withFallback ? $plan->withFallbacks([self::SELF => self::link()]) : $plan)->fetches(),
        );
    }

    /** @return iterable<string, array{bool, int}> */
    public static function selfLinkCosts(): iterable
    {
        yield 'no fallback' => [false, 3];
        yield 'with a fallback' => [true, 2];
    }

    public function testWithKnownNeverMakesASelfLinkKnown(): void
    {
        $plan = new ShareFetchPlanModel(['https://s.example/1'], selfLinks: ['https://s.example/1']);

        $known = $plan->withKnown(['https://s.example/1' => self::link()]);

        self::assertSame([], $known->known);
        self::assertSame(['https://s.example/1'], $known->selfLinks);
        self::assertSame(['https://s.example/1'], $plan->withoutChecks()->selfLinks);
    }

    public function testWithFallbacksKeepsOnlyTheSelfLinks(): void
    {
        $plan = self::selfLinkPlan();

        $withFallbacks = $plan->withFallbacks(
            ['https://s.example/1' => self::link(), 'https://b.example/2' => self::link()],
        );

        self::assertSame(['https://s.example/1'], array_keys($withFallbacks->fallbacks));
        self::assertSame([], $withFallbacks->known);
    }

    private static function selfLinkPlan(): ShareFetchPlanModel
    {
        return new ShareFetchPlanModel([self::SELF, 'https://b.example/2'], selfLinks: [self::SELF]);
    }

    private static function link(): SharedLink
    {
        return new SharedLink(
            'hash',
            new LinkCardContent('https://a.example/', 'A', null, null, 'a.example'),
            null,
            new \DateTimeImmutable('2026-11-15 10:00:00'),
        );
    }
}
