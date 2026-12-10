<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Http\Problem\MessageProblem;
use App\Service\Sourcing\Discovery\Exception\ScrapingDisabledException;
use App\Service\Sourcing\Discovery\Exception\SiteThrottledException;
use Symfony\Component\HttpFoundation\Response;

final readonly class DiscoveryProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            ScrapingDisabledException::class => new MessageProblem(
                'scraping_disabled',
                'Website scraping is disabled',
                Response::HTTP_FORBIDDEN,
            ),
            SiteThrottledException::class => new ApiProblem(
                'feed_throttled',
                'Site is rationing requests',
                Response::HTTP_SERVICE_UNAVAILABLE,
                'The site asked us to slow down. Try again in a minute.',
            ),
        ];
    }
}
