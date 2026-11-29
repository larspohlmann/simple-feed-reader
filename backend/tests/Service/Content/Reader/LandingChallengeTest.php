<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\Reader;

use App\Service\Content\Reader\LandingChallenge;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LandingChallengeTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function challengeBodies(): iterable
    {
        yield 'cloudflare verification' => ['<html><body class="cf-browser-verification">Just a moment…</body></html>'];
        yield 'cloudflare challenge platform' => [
            '<script src="/cdn-cgi/challenge-platform/h/b/orchestrate"></script>',
        ];
        yield 'cloudflare challenge form' => ['<form id="challenge-form" action="/cdn-cgi/l/chk_jschl">'];
        yield 'anubis' => ['<script id="anubis_challenge" type="application/json">{}</script>'];
        yield 'siteground captcha' => ['<meta http-equiv="refresh" content="0;url=/.well-known/sgcaptcha/">'];
        yield 'labrador proof of work' => [
            '<title>Are we human?</title><script defer type="text/javascript" src="/_labrador/pow/slow.js"></script>',
        ];
    }

    #[DataProvider('challengeBodies')]
    public function testRecognisesAChallengeBody(string $body): void
    {
        self::assertTrue((new LandingChallenge())->matches($body));
    }

    public function testDoesNotRejectAnArticleThatMerelyMentionsAChallengeInProse(): void
    {
        $body = '<html><body><h1>Are you a robot?</h1><p>Solving a captcha proves you are human.</p></body></html>';

        self::assertFalse((new LandingChallenge())->matches($body));
    }

    public function testDoesNotMatchAnEmptyBody(): void
    {
        self::assertFalse((new LandingChallenge())->matches(''));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function returnToLandings(): iterable
    {
        yield 'consent page carrying the article' => [
            'https://news.example/article-2611-215791.html',
            'https://news.example/consent/choice.html?from=https%3A%2F%2Fnews.example%2Farticle-2611-215791.html',
        ];
        yield 'login gate on another host, among other params' => [
            'https://news.example/a/7',
            'https://login.example/?lang=de&next=https%3A%2F%2Fnews.example%2Fa%2F7',
        ];
    }

    #[DataProvider('returnToLandings')]
    public function testRecognisesAReturnToInterstitial(string $requested, string $landed): void
    {
        self::assertTrue((new LandingChallenge())->isReturnToInterstitial($requested, $landed));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function ordinaryLandings(): iterable
    {
        yield 'no redirect' => [
            'https://news.example/a?self=https%3A%2F%2Fnews.example%2Fa',
            'https://news.example/a?self=https%3A%2F%2Fnews.example%2Fa',
        ];
        yield 'canonical redirect without query' => ['http://news.example/a/7', 'https://news.example/a/7'];
        yield 'query carries a different url' => [
            'https://news.example/a/7',
            'https://news.example/a/8?ref=https%3A%2F%2Fnews.example%2Fa%2F77',
        ];
        yield 'requested url only a prefix of the value' => [
            'https://news.example/a',
            'https://news.example/b?from=https%3A%2F%2Fnews.example%2Fa-other',
        ];
        yield 'array-valued parameter' => [
            'https://news.example/a/7',
            'https://news.example/b?from%5B%5D=https%3A%2F%2Fnews.example%2Fa%2F7',
        ];
    }

    #[DataProvider('ordinaryLandings')]
    public function testLetsAnOrdinaryLandingPass(string $requested, string $landed): void
    {
        self::assertFalse((new LandingChallenge())->isReturnToInterstitial($requested, $landed));
    }
}
