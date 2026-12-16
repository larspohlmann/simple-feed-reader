<?php

declare(strict_types=1);

namespace App\Service\Content\Reader;

use App\Entity\User;
use App\Service\Content\Reader\Exception\ReaderUrlTokenMismatchException;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Proves the server handed a URL to the client: a link card to anyone, an address a user entered to that user alone. */
final readonly class ReaderUrlSignature
{
    private const string KEY_PURPOSE = 'reader-url';
    /** Never part of UTF-8, so no URL a client can send as JSON equals the message of a user's token. */
    private const string USER_SEPARATOR = "\xFF";

    private string $key;

    public function __construct(#[Autowire('%kernel.secret%')] string $secret)
    {
        $this->key = hash_hkdf('sha256', $secret, 0, self::KEY_PURPOSE);
    }

    /** Link cards sit in list pages that users share, so their token names no user. */
    public function computeCardToken(string $url): string
    {
        return $this->sign($url);
    }

    public function computeUserToken(User $user, string $url): string
    {
        return $this->sign($user->requireId() . self::USER_SEPARATOR . $url);
    }

    /** @throws ReaderUrlTokenMismatchException when the token is neither the URL's card token nor this user's own */
    public function verify(User $user, string $url, string $token): void
    {
        if (
            !hash_equals($this->computeCardToken($url), $token)
            && !hash_equals($this->computeUserToken($user, $url), $token)
        ) {
            throw new ReaderUrlTokenMismatchException('The reader token does not match its URL.');
        }
    }

    private function sign(string $message): string
    {
        return Base64UrlSafe::encodeUnpadded(hash_hmac('sha256', $message, $this->key, true));
    }
}
