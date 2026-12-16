<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Summary\GenerateLinkSummaryRequest;
use App\Entity\User;
use App\Http\SummaryEventStream;
use App\Service\Content\Reader\ReaderUrlSignature;
use App\Service\Curation\Summary\Model\SummaryRequestModel;
use App\Service\Curation\Summary\SavedSummaries;
use App\Service\Curation\Summary\SummaryWriter;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/reader')]
final readonly class LinkSummaryController
{
    public function __construct(
        private ReaderUrlSignature $signature,
        private SavedSummaries $savedSummaries,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $summaryLimiter,
        private SummaryWriter $writer,
        private SummaryEventStream $eventStream,
    ) {
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/summary', name: 'api_reader_summary', methods: ['POST'])]
    public function summary(
        #[CurrentUser] User $user,
        #[MapRequestPayload(acceptFormat: 'json')] GenerateLinkSummaryRequest $payload,
        Request $request,
    ): EventStreamResponse {
        $this->signature->verify($user, $payload->url, $payload->token);
        $target = $this->savedSummaries->requireLinkTarget($user, $payload->url);
        $this->rateLimitGuard->enforceForUser($this->summaryLimiter, $user);
        $write = $this->writer->begin(SummaryRequestModel::forTarget($user, $target, $payload->text));

        return $this->eventStream->respond($request->getPathInfo(), $write);
    }
}
