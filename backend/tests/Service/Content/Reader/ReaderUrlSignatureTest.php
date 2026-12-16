<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\Reader;

use App\Entity\User;
use App\Service\Content\Reader\Exception\ReaderUrlTokenMismatchException;
use App\Service\Content\Reader\ReaderUrlSignature;
use App\Tests\Support\AssignsEntityIds;
use ParagonIE\ConstantTime\Base64UrlSafe;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ReaderUrlSignatureTest extends TestCase
{
    use AssignsEntityIds;

    private const string URL = 'https://news.example/story?id=1';

    private ReaderUrlSignature $signature;
    private User $reader;
    private User $stranger;

    protected function setUp(): void
    {
        $this->signature = new ReaderUrlSignature('secret');
        $createdAt = new \DateTimeImmutable('2026-12-16T10:00:00Z');
        $this->reader = self::withId(new User('reader@example.com', $createdAt), 1);
        $this->stranger = self::withId(new User('stranger@example.com', $createdAt), 12);
    }

    public function testATokenIsUnpaddedBase64UrlOfAFullMac(): void
    {
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $this->signature->computeCardToken(self::URL));
        self::assertMatchesRegularExpression(
            '/^[A-Za-z0-9_-]{43}$/',
            $this->signature->computeUserToken($this->reader, self::URL),
        );
    }

    public function testACardsTokenKeepsTheValueOfLinksAlreadyHandedOut(): void
    {
        self::assertSame(
            'C1nu0csnCoeIkdOsDU0ZQpYN2JREZPec3VlCs6NeVpw',
            $this->signature->computeCardToken(self::URL),
        );
    }

    #[TestWith([''])]
    #[TestWith([' '])]
    #[TestWith([':'])]
    #[TestWith(["\n"])]
    #[TestWith(["\0"])]
    #[TestWith(["\xFF"])]
    public function testAUsersTokenIsNoCardTokenOfItsIdAndUrlJoined(string $separator): void
    {
        $token = $this->signature->computeUserToken($this->reader, self::URL);

        $this->expectException(ReaderUrlTokenMismatchException::class);
        $this->signature->verify($this->stranger, $this->reader->requireId() . $separator . self::URL, $token);
    }

    public function testACardsTokenVerifiesForEveryUser(): void
    {
        $token = $this->signature->computeCardToken(self::URL);

        $this->signature->verify($this->reader, self::URL, $token);
        $this->signature->verify($this->stranger, self::URL, $token);

        $this->expectNotToPerformAssertions();
    }

    public function testAUsersTokenVerifiesForThatUser(): void
    {
        $this->signature->verify(
            $this->reader,
            self::URL,
            $this->signature->computeUserToken($this->reader, self::URL),
        );

        $this->expectNotToPerformAssertions();
    }

    public function testAUsersTokenDoesNotVerifyForAnotherUser(): void
    {
        $this->expectException(ReaderUrlTokenMismatchException::class);
        $this->signature->verify(
            $this->stranger,
            self::URL,
            $this->signature->computeUserToken($this->reader, self::URL),
        );
    }

    public function testACardsTokenDoesNotVerifyAnotherUrl(): void
    {
        $this->expectException(ReaderUrlTokenMismatchException::class);
        $this->signature->verify(
            $this->reader,
            'https://news.example/story?id=2',
            $this->signature->computeCardToken(self::URL),
        );
    }

    public function testAUsersTokenDoesNotVerifyAnotherUrl(): void
    {
        $this->expectException(ReaderUrlTokenMismatchException::class);
        $this->signature->verify(
            $this->reader,
            'https://news.example/story?id=2',
            $this->signature->computeUserToken($this->reader, self::URL),
        );
    }

    public function testTheUsersIdAndTheUrlDoNotRunTogether(): void
    {
        self::assertNotSame(
            $this->signature->computeUserToken($this->reader, '2' . self::URL),
            $this->signature->computeUserToken($this->stranger, self::URL),
        );
    }

    public function testAnotherSecretsTokenDoesNotVerify(): void
    {
        $this->expectException(ReaderUrlTokenMismatchException::class);
        $this->signature->verify(
            $this->reader,
            self::URL,
            (new ReaderUrlSignature('other'))->computeCardToken(self::URL),
        );
    }

    public function testATokenIsNotTheBareMacOfTheSecret(): void
    {
        $bare = Base64UrlSafe::encodeUnpadded(hash_hmac('sha256', self::URL, 'secret', true));

        self::assertNotSame($bare, $this->signature->computeCardToken(self::URL));
    }
}
