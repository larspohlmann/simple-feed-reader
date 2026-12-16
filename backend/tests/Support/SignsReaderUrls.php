<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\User;
use App\Service\Content\Reader\ReaderUrlSignature;

trait SignsReaderUrls
{
    private function cardTokenFor(string $url): string
    {
        return $this->readerUrlSignature()->computeCardToken($url);
    }

    private function userTokenFor(User $user, string $url): string
    {
        return $this->readerUrlSignature()->computeUserToken($user, $url);
    }

    private function readerUrlSignature(): ReaderUrlSignature
    {
        $signature = self::getContainer()->get(ReaderUrlSignature::class);
        self::assertInstanceOf(ReaderUrlSignature::class, $signature);

        return $signature;
    }
}
