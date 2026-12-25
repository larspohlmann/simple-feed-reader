<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EpubExport\Support;

use App\Service\Library\EpubExport\Support\AddressAttribute;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AddressAttributeTest extends TestCase
{
    #[DataProvider('validAddresses')]
    public function testAValidAddressStaysAsItIs(string $address): void
    {
        self::assertSame($address, AddressAttribute::buildUri($address));
    }

    /** @return iterable<string, array{string}> */
    public static function validAddresses(): iterable
    {
        yield 'no path, upper case, port' => ['HTTPS://E.example:443'];
        yield 'dots and encoded characters' => ['https://e.example/a/../%C3%BC%7e?b=%5Bc%5D'];
        yield 'delimiters' => ["https://u:p@e.example/a;b=1,2?c='(d)&e=/?#f/?g"];
        yield 'IPv6' => ['http://[::1]:8080/a'];
        yield 'mail' => ['mailto:a@e.example?subject=b%20c'];
    }

    #[DataProvider('repairedAddresses')]
    public function testACharacterAUriMayNotHoldIsEncoded(string $address, string $expected): void
    {
        self::assertSame($expected, AddressAttribute::buildUri($address));
    }

    /** @return iterable<string, array{string, string}> */
    public static function repairedAddresses(): iterable
    {
        yield 'second # in the fragment' => [
            'https://matrix.to/#/#accessibility:events.ccc.de',
            'https://matrix.to/#/%23accessibility:events.ccc.de',
        ];
        yield 'bracket in the path' => ['https://amzn.to/3bWm6g4]*', 'https://amzn.to/3bWm6g4%5D*'];
        yield 'brackets in the query' => ['https://e.example/?a[]=1|2&b=c', 'https://e.example/?a%5B%5D=1%7C2&b=c'];
        yield 'brackets in the fragment' => ['https://e.example/#a://[b]', 'https://e.example/#a://%5Bb%5D'];
        yield 'brackets of an IPv6 host' => ['http://[::1]/[a]', 'http://[::1]/%5Ba%5D'];
        yield 'letters and spaces' => ['https://e.example/ü b?ä#é', 'https://e.example/%C3%BC%20b?%C3%A4#%C3%A9'];
        yield 'host outside ASCII' => ['https://münchen.example/a', 'https://xn--mnchen-3ya.example/a'];
        yield 'percent sign without a number' => [
            'https://e.example/100%?a=%zz%20',
            'https://e.example/100%25?a=%25zz%20',
        ];
        yield 'mail' => ['mailto:a@e.example?subject=[b] c', 'mailto:a@e.example?subject=%5Bb%5D%20c'];
        yield 'mail with a space in the address' => ['mailto:a b@e.example', 'mailto:a%20b@e.example'];
    }

    #[DataProvider('invalidAddresses')]
    public function testAnAddressThatCannotBeRepairedIsNone(string $address): void
    {
        self::assertNull(AddressAttribute::buildUri($address));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidAddresses(): iterable
    {
        yield 'no valid port' => ['http://tel:116123/'];
        yield 'no host' => ['https://'];
        yield 'space in the host' => ['https://a b/'];
        yield 'relative' => ['/a b'];
    }
}
