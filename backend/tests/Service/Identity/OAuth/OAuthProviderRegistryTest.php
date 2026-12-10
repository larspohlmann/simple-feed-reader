<?php

declare(strict_types=1);

namespace App\Tests\Service\Identity\OAuth;

use App\Http\Problem\ExceptionProblems\OAuthProblems;
use App\Service\Identity\OAuth\Exception\UnknownProviderException;
use App\Service\Identity\OAuth\Model\OAuthIdentityModel;
use App\Service\Identity\OAuth\OAuthProvider\OAuthProviderInterface;
use App\Service\Identity\OAuth\OAuthProviderRegistry;
use App\Tests\Http\Problem\ExceptionProblems\SingleMapperCatalog;
use PHPUnit\Framework\TestCase;

final class OAuthProviderRegistryTest extends TestCase
{
    public function testItReturnsAConfiguredProvider(): void
    {
        $registry = new OAuthProviderRegistry([$this->provider('google', true)]);

        self::assertSame('google', $registry->get('google')->getName());
    }

    public function testAnUnconfiguredProviderIsInvisible(): void
    {
        // Not an error state — a deployment that has no Apple credentials
        // simply does not offer Apple, and must not redirect anyone to a
        // consent screen that will fail.
        $registry = new OAuthProviderRegistry([$this->provider('apple', false)]);

        $this->expectException(UnknownProviderException::class);
        $registry->get('apple');
    }

    public function testAnUnregisteredNameThrows(): void
    {
        $registry = new OAuthProviderRegistry([$this->provider('google', true)]);

        $this->expectException(UnknownProviderException::class);
        $registry->get('facebook');
    }

    /**
     * An unconfigured provider must be indistinguishable from an absent one, or a stranger could diff the two
     * responses to learn which integrations this deployment holds keys for.
     */
    public function testAnUnconfiguredProviderIsIndistinguishableFromAnAbsentOne(): void
    {
        $registry = new OAuthProviderRegistry([$this->provider('apple', false)]);

        $unconfigured = null;
        $absent = null;

        try {
            $registry->get('apple');
        } catch (UnknownProviderException $exception) {
            $unconfigured = $exception;
        }

        try {
            $registry->get('facebook');
        } catch (UnknownProviderException $exception) {
            $absent = $exception;
        }

        self::assertInstanceOf(UnknownProviderException::class, $unconfigured);
        self::assertInstanceOf(UnknownProviderException::class, $absent);

        self::assertSame($absent::class, $unconfigured::class);
        self::assertEquals(
            SingleMapperCatalog::resolve(new OAuthProblems(), $absent),
            SingleMapperCatalog::resolve(new OAuthProblems(), $unconfigured),
        );
        self::assertSame($absent->getMessage(), $unconfigured->getMessage());
    }

    public function testItListsOnlyConfiguredProviderNames(): void
    {
        $registry = new OAuthProviderRegistry([
            $this->provider('google', true),
            $this->provider('apple', false),
        ]);

        self::assertSame(['google'], $registry->getConfiguredNames());
    }

    /** Collection order, unsorted: the SPA renders these as buttons, which must not move between builds. */
    public function testTheOrderFollowsCollectionOrderAndIsNotSorted(): void
    {
        $registry = new OAuthProviderRegistry([
            $this->provider('google', true),
            $this->provider('apple', true),
        ]);

        self::assertSame(['google', 'apple'], $registry->getConfiguredNames());
        self::assertSame([0, 1], array_keys($registry->getConfiguredNames()));
    }

    private function provider(string $name, bool $configured): OAuthProviderInterface
    {
        return new class ($name, $configured) implements OAuthProviderInterface {
            public function __construct(private string $name, private bool $configured)
            {
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function isConfigured(): bool
            {
                return $this->configured;
            }

            public function getAuthorizationUrl(string $state, string $nonce, string $codeChallenge): string
            {
                return 'https://provider.test/authorize';
            }

            public function exchangeCode(string $code, string $codeVerifier, string $nonce): OAuthIdentityModel
            {
                return new OAuthIdentityModel($this->name, 'sub', null, false);
            }
        };
    }
}
