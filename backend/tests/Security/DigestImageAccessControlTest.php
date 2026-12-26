<?php

declare(strict_types=1);

namespace App\Tests\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\AccessMap;

/** Asks the real access map: the router answers 404 for a path without a route before any rule is read. */
final class DigestImageAccessControlTest extends KernelTestCase
{
    #[DataProvider('paths')]
    public function testOnlyTheImageItselfIsPublic(string $path, string $role): void
    {
        /** @var AccessMap $accessMap */
        $accessMap = self::getContainer()->get('security.access_map');

        [$roles] = $accessMap->getPatterns(Request::create($path));

        self::assertSame([$role], $roles);
    }

    /** @return iterable<string, array{string, string}> */
    public static function paths(): iterable
    {
        yield 'an image' => ['/api/digest-images/AAAAAAAAAAAAAAAAAAAAAA', 'PUBLIC_ACCESS'];
        yield 'a second segment' => ['/api/digest-images/AAAAAAAAAAAAAAAAAAAAAA/more', 'IS_AUTHENTICATED_FULLY'];
        yield 'no name' => ['/api/digest-images/', 'IS_AUTHENTICATED_FULLY'];
    }
}
