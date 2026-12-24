<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Rule;
use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Calls /api/me/rules as one user. For an ApiTestCase. */
trait RequestsRules
{
    private const string RULES = '/api/me/rules';

    /**
     * A mute rule on all feeds, unless $overrides says otherwise.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function buildBody(string $kind, string $term, array $overrides = []): array
    {
        return $overrides + [
            'kind' => $kind,
            'term' => $term,
            'allFeeds' => true,
            'subscriptionIds' => [],
            'action' => ['type' => 'mute'],
        ];
    }

    private static function buildRuleUri(int $ruleId): string
    {
        return self::RULES . '/' . $ruleId;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     */
    private function changeRule(KernelBrowser $client, User $user, Rule $rule, array $body): array
    {
        return $this->send(
            $client,
            'PUT',
            self::buildRuleUri($rule->requireId()),
            $this->jsonBearerFor($user),
            $body,
        );
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $body
     *
     * @return array<mixed>
     */
    private function send(
        KernelBrowser $client,
        string $method,
        string $uri,
        array $headers,
        ?array $body = null,
    ): array {
        $client->request(
            $method,
            $uri,
            server: $headers,
            content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR),
        );
        $content = (string) $client->getResponse()->getContent();

        return '' === $content ? [] : $this->payload($client);
    }
}
