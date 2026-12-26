<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest;

use App\Service\Outbound\Fetch\Exception\RedirectChainException;
use App\Service\Outbound\Fetch\Exception\SsrfBlockedException;
use App\Service\Outbound\Fetch\Exception\UnresolvableHostException;
use App\Service\Outbound\Image\Exception\GuardedImageUnavailableException;
use App\Service\Outbound\Image\GuardedImageDownloader\GuardedImageDownloaderInterface;
use App\Service\Outbound\Mail\Digest\Model\DigestImageAddressVerdict;
use App\Service\Outbound\Mail\Digest\Model\DigestImageModel;

/** Downloads a stored test picture through the address, the way a mail service would. */
final readonly class DigestImageAddressCheck
{
    private const int UNIQUE_SUFFIX_BYTES = 16;

    public function __construct(
        private DigestBrandLogo $brandLogo,
        private DigestImageStore $images,
        private DigestLinkBuilder $links,
        private GuardedImageDownloaderInterface $downloader,
    ) {
    }

    public function checkAddress(?string $imageBaseUrl): DigestImageAddressVerdict
    {
        $name = $this->images->saveImage($this->buildTestImage());

        try {
            $this->downloader->download($this->links->imageUrl($name, $imageBaseUrl));
        } catch (GuardedImageUnavailableException $exception) {
            return $this->readFailure($exception);
        }

        return DigestImageAddressVerdict::Works;
    }

    /** A PNG ignores trailing bytes, so each check asks for a name nothing has cached. */
    private function buildTestImage(): DigestImageModel
    {
        return new DigestImageModel(
            $this->brandLogo->bytes() . random_bytes(self::UNIQUE_SUFFIX_BYTES),
            $this->brandLogo->contentType(),
        );
    }

    private function readFailure(GuardedImageUnavailableException $failure): DigestImageAddressVerdict
    {
        // The redirect follower wraps every failure, so a blocked target has to be found before the wrapper is read.
        for ($cause = $failure->getPrevious(); null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof SsrfBlockedException) {
                return $cause instanceof UnresolvableHostException
                    ? DigestImageAddressVerdict::NoAnswer
                    : DigestImageAddressVerdict::NotPublic;
            }
        }

        $cause = $failure->getPrevious();
        $answeredWrongly = null === $cause
            || ($cause instanceof RedirectChainException && !$cause->causedByTransportFailure());

        return $answeredWrongly ? DigestImageAddressVerdict::WrongAnswer : DigestImageAddressVerdict::NoAnswer;
    }
}
