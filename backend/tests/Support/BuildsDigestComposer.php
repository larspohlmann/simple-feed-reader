<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Operations\Settings\PublicBaseUrl\PublicBaseUrlInterface;
use App\Service\Outbound\Mail\Digest\DigestComposer;

/**
 * The app's own DigestComposer with its real sources, linking to https://reader.example; for KernelTestCase tests.
 * Ask once per test: the container takes the base URL only before the composer is built.
 */
trait BuildsDigestComposer
{
    private function digestComposer(): DigestComposer
    {
        self::getContainer()->set(PublicBaseUrlInterface::class, new FixedPublicBaseUrl('https://reader.example'));

        return self::getContainer()->get(DigestComposer::class);
    }
}
