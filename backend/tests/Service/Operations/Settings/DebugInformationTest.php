<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Settings;

use App\Entity\InstanceSettingsUpdate;
use App\Entity\User;
use App\Enum\DebugAudience;
use App\Service\Operations\Settings\DebugInformation;
use App\Service\Operations\Settings\InstanceSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DebugInformationTest extends KernelTestCase
{
    /** @return iterable<string, array{DebugAudience, bool, bool}> */
    public static function audiences(): iterable
    {
        yield 'off hides it from an admin' => [DebugAudience::Off, true, false];
        yield 'off hides it from a reader' => [DebugAudience::Off, false, false];
        yield 'admins shows it to an admin' => [DebugAudience::Admins, true, true];
        yield 'admins hides it from a reader' => [DebugAudience::Admins, false, false];
        yield 'everyone shows it to an admin' => [DebugAudience::Everyone, true, true];
        yield 'everyone shows it to a reader' => [DebugAudience::Everyone, false, true];
    }

    #[DataProvider('audiences')]
    public function testIsShownToFollowsTheAudience(DebugAudience $audience, bool $isAdmin, bool $expected): void
    {
        self::bootKernel();
        $settings = self::getContainer()->get(InstanceSettings::class);
        self::assertInstanceOf(InstanceSettings::class, $settings);
        $settings->update(new InstanceSettingsUpdate(true, true, null, null, null, debugAudience: $audience));
        $user = new User('someone@example.com', new \DateTimeImmutable('2026-07-01 10:00:00'));
        $user->setRoles($isAdmin ? ['ROLE_ADMIN'] : []);

        self::assertSame($expected, (new DebugInformation($settings))->isShownTo($user));
    }
}
