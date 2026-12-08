<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\User;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Library\ListCache\Model\ListPageSource;
use App\Service\Operations\Settings\DebugInformation;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class ListSourceHeaders
{
    private const string UTC_FORMAT = 'Y-m-d\TH:i:s\Z';

    public function __construct(
        private Security $security,
        private RequestStack $requests,
        private DebugInformation $debugInformation,
        private ListPageStore $pages,
        private ClockInterface $clock,
    ) {
    }

    public function addSourceHeaders(JsonResponse $response, ListPageSource $source, ?string $pageKey): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || !$this->debugInformation->isShownTo($user)) {
            return $response;
        }

        $response->headers->set('X-List-Source', $source->value);
        if ($pageKey !== null) {
            $this->addPageTimes($response, $user->requireId(), $pageKey);
        }
        $response->headers->set('Server-Timing', 'app;dur=' . $this->measureServerMilliseconds());

        return $response;
    }

    public function addUncachedHeaders(JsonResponse $response): JsonResponse
    {
        return $this->addSourceHeaders($response, ListPageSource::DatabaseUncached, null);
    }

    private function addPageTimes(JsonResponse $response, int $userId, string $pageKey): void
    {
        $times = $this->pages->findPageTimes($userId, $pageKey);
        if ($times === null) {
            return;
        }

        if ($times->builtAt !== null) {
            $response->headers->set('X-List-Built-At', $times->builtAt->format(self::UTC_FORMAT));
        }
        $response->headers->set('X-List-Written-At', $times->writtenAt->format(self::UTC_FORMAT));
    }

    private function measureServerMilliseconds(): int
    {
        $started = $this->requests->getMainRequest()?->server->get('REQUEST_TIME_FLOAT');
        if (!\is_float($started)) {
            return 0;
        }

        return max(0, (int) round(((float) $this->clock->now()->format('U.u') - $started) * 1000));
    }
}
